<?php

namespace App\Services;

use App\Exceptions\DuplicateReviewConflict;
use App\Exceptions\ImportOperationAlreadyCompleted;
use App\Exceptions\InvalidMemberImportPreview;
use App\Imports\MembersWorkbookImport;
use App\Imports\MemberWorkbookScanner;
use App\Models\AttendanceRecord;
use App\Models\AttendanceSession;
use App\Models\Member;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Exceptions\SheetNotFoundException;
use Maatwebsite\Excel\Facades\Excel;
use RuntimeException;

class MemberImportService
{
    public const HEADERS = ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'];

    private const INSERT_CHUNK_SIZE = 250;

    private const REPLACE_DEFAULT_BATCH_SIZE = 500;

    private const MAX_COMMIT_BATCH_SIZE = 500;

    private const MAX_PREVIEW_COLUMN = 256;

    public function __construct(
        private MemberWorkbookScanner $scanner,
        private MemberImportPreviewStore $previewStore,
        private MemberImportOperationStore $operationStore,
        private MemberRegisterStateStore $registerState,
    ) {}

    /**
     * @return array{candidates: array<int, array<string, mixed>>, worksheets: array<int, array<string, mixed>>}
     */
    public function discoverWorksheets(UploadedFile|string $file): array
    {
        $path = $file instanceof UploadedFile ? $file->getRealPath() : $file;
        if (! is_string($path)) {
            throw ValidationException::withMessages([
                'file' => 'The uploaded workbook could not be read.',
            ]);
        }

        return $this->scanner->scan($path);
    }

    /**
     * @param  array<string, mixed>  $candidate
     * @return array<string, mixed>
     */
    public function previewWorksheet(
        UploadedFile|string $file,
        array $candidate,
        string $mode,
        ?int $chunkSize = null,
        bool $measurePerformance = false,
        ?string $timingCorrelationId = null,
    ): array {
        $path = $file instanceof UploadedFile ? $file->getRealPath() : $file;
        if (! is_string($path)) {
            throw ValidationException::withMessages([
                'file' => 'The uploaded workbook could not be read.',
            ]);
        }

        $worksheetName = $candidate['worksheet_name'] ?? null;
        $headerRow = $candidate['header_row'] ?? null;
        $columnIndexes = $candidate['column_indexes'] ?? null;

        if (! is_string($worksheetName)
            || ! is_int($headerRow)
            || $headerRow < 1
            || ! is_array($columnIndexes)
            || count($columnIndexes) !== count(self::HEADERS)
            || ! in_array($mode, ['append', 'replace'], true)) {
            throw ValidationException::withMessages([
                'file' => 'The selected worksheet details are invalid. Please inspect the workbook again.',
            ]);
        }

        foreach (self::HEADERS as $header) {
            if (! isset($columnIndexes[$header])
                || ! is_int($columnIndexes[$header])
                || $columnIndexes[$header] < 1
                || $columnIndexes[$header] > self::MAX_PREVIEW_COLUMN) {
                throw ValidationException::withMessages([
                    'file' => 'The selected worksheet columns exceed the safe preview range (A through IV).',
                ]);
            }
        }

        if (count(array_unique(array_values($columnIndexes))) !== count(self::HEADERS)) {
            throw ValidationException::withMessages([
                'file' => 'The selected worksheet columns are invalid. Please inspect the workbook again.',
            ]);
        }

        $token = (string) Str::uuid();
        if ($measurePerformance && $timingCorrelationId === null) {
            $timingCorrelationId = (string) Str::uuid();
        }
        $timingContext = $measurePerformance
            ? ['correlation_id' => $timingCorrelationId, 'mode' => $mode]
            : [];
        $previewWriter = $measurePerformance
            ? $this->previewStore->begin($token, true, $timingContext)
            : $this->previewStore->begin($token);
        $import = new MembersWorkbookImport(
            $worksheetName,
            $columnIndexes,
            $headerRow,
            $mode,
            $previewWriter,
            max(1, $chunkSize ?? (int) config('member_import.chunk_size', 2500)),
        );
        $previousTransactionHandler = config('excel.transactions.handler');
        $completed = false;

        try {
            config(['excel.transactions.handler' => 'null']);
            if ($measurePerformance) {
                Log::info('member_import.worksheet_select_timing', array_merge($timingContext, [
                    'stage' => 'excel_parse_and_row_validation',
                    'event' => 'start',
                ]));
            }

            $excelImportStartedAt = $measurePerformance ? hrtime(true) : null;
            try {
                Excel::import($import, $path, null, \Maatwebsite\Excel\Excel::XLSX);
            } finally {
                if ($measurePerformance && $excelImportStartedAt !== null) {
                    $excelImportElapsedMs = (hrtime(true) - $excelImportStartedAt) / 1_000_000;
                    $writerMetrics = $previewWriter->performanceMetrics();

                    Log::info('member_import.worksheet_select_timing', array_merge($timingContext, [
                        'stage' => 'excel_parse_and_row_validation',
                        'event' => 'complete',
                        'elapsed_ms' => round(max(
                            0,
                            $excelImportElapsedMs - $writerMetrics['append_rows_wall_ms'],
                        ), 3),
                        'excel_import_wall_ms' => round($excelImportElapsedMs, 3),
                        'rows_processed' => $writerMetrics['rows_written'],
                        'excel_chunks' => $import->sheetImport()->processedChunks(),
                    ]));
                }
            }

            $sheetImport = $import->sheetImport();
            if ($measurePerformance) {
                Log::info('member_import.worksheet_select_timing', array_merge($timingContext, [
                    'stage' => 'preview_finalization_and_file_rewriting',
                    'event' => 'start',
                ]));
            }
            $finalizationStartedAt = $measurePerformance ? hrtime(true) : null;
            $finalizationCompleted = false;
            try {
                $preview = $previewWriter->finalize([
                    'worksheet_name' => $worksheetName,
                    'header_row' => $headerRow,
                    'mode' => $mode,
                    'chunk_size' => $import->chunkSize(),
                    'chunk_count' => $sheetImport->processedChunks(),
                ], []);
                $finalizationCompleted = true;
            } finally {
                if ($measurePerformance && $finalizationStartedAt !== null) {
                    $writerMetrics = $previewWriter->performanceMetrics();
                    Log::info('member_import.worksheet_select_timing', array_merge($timingContext, [
                        'stage' => 'preview_finalization_and_file_rewriting',
                        'event' => $finalizationCompleted ? 'complete' : 'failed',
                        'elapsed_ms' => round((hrtime(true) - $finalizationStartedAt) / 1_000_000, 3),
                        'file_rewrite_ms' => $writerMetrics['preview_rewrite_ms'],
                        'local_sqlite_duplicate_index_ms' => $writerMetrics['local_sqlite_duplicate_index_ms'],
                        'rows_processed' => $writerMetrics['rows_written'],
                    ]));
                }
            }
            if ($measurePerformance) {
                $writerMetrics = $previewWriter->performanceMetrics();
                Log::info('member_import.worksheet_select_timing', array_merge($timingContext, [
                    'stage' => 'initial_preview_write',
                    'event' => 'summary',
                    'elapsed_ms' => $writerMetrics['initial_preview_write_ms'],
                    'rows_written' => $writerMetrics['rows_written'],
                    'write_batches' => $writerMetrics['append_batches'],
                ]));
                Log::info('member_import.worksheet_select_timing', array_merge($timingContext, [
                    'stage' => 'local_sqlite_duplicate_index',
                    'event' => 'summary',
                    'elapsed_ms' => $writerMetrics['local_sqlite_duplicate_index_ms'],
                    'rows_indexed' => $writerMetrics['rows_written'],
                    'index_batches' => $writerMetrics['append_batches'],
                ]));
            }
            if ($mode === 'append') {
                $classification = $measurePerformance
                    ? $this->previewStore->classifyAppendPreview(
                        $preview['token'],
                        $preview['hash'],
                        true,
                        $timingContext,
                    )
                    : $this->previewStore->classifyAppendPreview($preview['token'], $preview['hash']);
                $preview['hash'] = $classification['hash'];
                $preview['existing_match_count'] = $classification['existing_matches'];
                $preview['changed_existing_count'] = $classification['changed'];
                $preview['identical_existing_count'] = $classification['identical'];
                $preview['new_member_count'] = $classification['new'];
            } else {
                $preview['existing_match_count'] = 0;
                $preview['changed_existing_count'] = 0;
                $preview['identical_existing_count'] = 0;
                $preview['new_member_count'] = $preview['valid_records'];
            }
            $completed = true;

            return $preview;
        } catch (SheetNotFoundException) {
            throw ValidationException::withMessages([
                'file' => 'The selected worksheet could not be loaded. Please inspect the workbook again.',
            ]);
        } finally {
            config(['excel.transactions.handler' => $previousTransactionHandler]);
            if (! $completed) {
                $previewWriter->cleanup();
            } else {
                $previewWriter->cleanup(false);
            }
        }
    }

    public function validateWorkbook(UploadedFile $file, bool $checkExistingDuplicates = false): array
    {
        $discovery = $this->discoverWorksheets($file);
        if (count($discovery['candidates']) !== 1) {
            throw ValidationException::withMessages([
                'file' => count($discovery['candidates']) === 0
                    ? 'No worksheet contains all six required headers exactly once.'
                    : 'Multiple worksheets contain all required member headers. Select one worksheet to continue.',
            ]);
        }

        $preview = $this->previewWorksheet(
            $file,
            $discovery['candidates'][0],
            $checkExistingDuplicates ? 'append' : 'replace',
        );

        try {
            if (! $preview['can_commit']) {
                $errors = $preview['errors'];
                array_push($errors, ...$this->previewStore->issues($preview['token']));

                throw ValidationException::withMessages(['file' => $errors]);
            }

            return $this->previewStore->records($preview['token']);
        } finally {
            $this->previewStore->delete($preview['token']);
        }
    }

    /**
     * @param  array<int, string>  $memberIds
     * @return array<int, string>
     */
    private function existingMemberIds(array $memberIds): array
    {
        $existingIds = [];
        foreach (array_chunk(array_values(array_unique($memberIds)), self::INSERT_CHUNK_SIZE) as $chunk) {
            $existingIds = array_merge(
                $existingIds,
                Member::whereIn('member_id', $chunk)->pluck('member_id')->all(),
            );
        }

        return array_values(array_unique($existingIds));
    }

    public function appendFromPreview(
        string $token,
        string $hash,
        int $recordCount,
        array $decisions = [],
        bool $appendAll = true,
    ): int {
        return $this->commitPreview($token, $hash, $recordCount, false, $decisions, $appendAll);
    }

    /**
     * @return array{new_members_added: int, identical_records_skipped: int, changed_duplicates_skipped: int, invalid_records_skipped: int, worksheet_duplicates_skipped: int}
     */
    public function appendValidatedFromPreview(string $token, string $hash, int $recordCount): array
    {
        $batchSize = max(
            1,
            min(self::MAX_COMMIT_BATCH_SIZE, (int) config('member_import.commit_batch_size', self::INSERT_CHUNK_SIZE)),
        );

        return DB::transaction(function () use ($token, $hash, $recordCount, $batchSize): array {
            $this->previewStore->validateAppendForCommit($token, $hash, $recordCount);
            $this->registerState->lock();
            $session = AttendanceSession::where('is_active', true)->first();
            $attendanceSessionId = $session?->id;
            $summary = [
                'new_members_added' => 0,
                'identical_records_skipped' => 0,
                'changed_duplicates_skipped' => 0,
                'invalid_records_skipped' => 0,
                'worksheet_duplicates_skipped' => 0,
            ];

            foreach ($this->previewStore->appendBatches($token, $batchSize, $hash) as $rows) {
                $attendanceSessionId = $this->appendValidatedRows($rows, $attendanceSessionId, $summary);
            }

            $this->registerState->incrementLocked();

            return $summary;
        });
    }

    public function replaceFromPreview(string $token, string $hash, int $recordCount): int
    {
        return $this->commitPreview($token, $hash, $recordCount, true);
    }

    /**
     * @param  array<string, mixed>  $duplicate
     * @return 'resolved'|'already_resolved'|'member_missing'
     */
    public function resolveDuplicateFromPreview(
        string $token,
        string $expectedHash,
        array $duplicate,
        string $decision,
    ): string {
        $record = $duplicate['record'] ?? null;
        $snapshot = $duplicate['existing_record'] ?? null;
        $memberId = is_array($record) ? ($record['member_id'] ?? null) : null;

        if (! is_array($record)
            || ! is_array($snapshot)
            || ! is_string($memberId)
            || ! in_array($decision, ['incoming', 'existing'], true)) {
            throw new InvalidMemberImportPreview('The duplicate review data is incomplete.');
        }

        return DB::transaction(function () use ($token, $expectedHash, $record, $snapshot, $memberId, $decision): string {
            $this->previewStore->assertHash($token, $expectedHash);
            $this->registerState->lock();
            $member = Member::query()
                ->where('member_id', $memberId)
                ->lockForUpdate()
                ->first();
            if ($member === null) {
                return 'member_missing';
            }

            if ($this->operationStore->duplicateDecision($token, $memberId) !== null) {
                return 'already_resolved';
            }

            if (! $this->memberMatchesSnapshot($member, $snapshot)) {
                throw new DuplicateReviewConflict('The member changed after this preview was generated.');
            }

            if (! $this->operationStore->claimDuplicateDecision($token, $memberId, $decision)) {
                return 'already_resolved';
            }

            if ($decision === 'incoming') {
                $member->fill([
                    'record_number' => $record['record_number'],
                    'member_id' => $record['member_id'],
                    'name' => $record['name'],
                    'status' => $record['status'],
                    'room_number' => $record['room_number'],
                    'remarks' => $record['remarks'],
                ])->save();
                $this->registerState->incrementLocked();
            }

            return 'resolved';
        });
    }

    private function commitPreview(
        string $token,
        string $hash,
        int $recordCount,
        bool $replace,
        array $decisions = [],
        bool $appendAll = true,
    ): int {
        $defaultBatchSize = $replace ? self::REPLACE_DEFAULT_BATCH_SIZE : self::INSERT_CHUNK_SIZE;
        $batchSize = max(
            1,
            min(self::MAX_COMMIT_BATCH_SIZE, (int) config('member_import.commit_batch_size', $defaultBatchSize)),
        );
        $prevalidatedCount = $replace
            ? $this->previewStore->validateReplacementForCommit($token, $hash, $recordCount)
            : null;

        return DB::transaction(function () use (
            $token,
            $hash,
            $recordCount,
            $replace,
            $batchSize,
            $decisions,
            $appendAll,
            $prevalidatedCount,
        ): int {
            $validatedCount = $prevalidatedCount
                ?? $this->previewStore->validateForCommit($token, $hash, $recordCount);
            $this->registerState->lock();

            if ($replace) {
                $this->previewStore->assertHash($token, $hash);
                if (! $this->operationStore->claimReplacement($token)) {
                    throw new ImportOperationAlreadyCompleted('This replacement has already been completed.');
                }
            }

            $session = AttendanceSession::where('is_active', true)->first();
            $attendanceSessionId = $session?->id;

            if ($replace) {
                AttendanceRecord::query()->delete();
                Member::query()->delete();
                AttendanceSession::query()->delete();
                $attendanceSessionId = null;
            }

            $recordBatches = $replace
                ? $this->previewStore->replacementBatches($token, $batchSize, $hash, $validatedCount)
                : $this->previewStore->recordBatches($token, $batchSize, $hash);

            foreach ($recordBatches as $records) {
                if ($replace) {
                    $attendanceSessionId = $this->insertMembersAndAttendance($records, $attendanceSessionId, true);

                    continue;
                }

                $attendanceSessionId = $this->appendRecords($records, $attendanceSessionId, $decisions, $appendAll);
            }

            $this->registerState->incrementLocked();

            return $validatedCount;
        });
    }

    private function appendRecords(
        array $records,
        ?int $attendanceSessionId,
        array $decisions,
        bool $appendAll,
    ): ?int {
        $memberIds = array_values(array_unique(array_column($records, 'member_id')));
        $existing = Member::query()
            ->whereIn('member_id', $memberIds)
            ->lockForUpdate()
            ->get()
            ->keyBy('member_id');
        $newRecords = [];
        $changedRecords = [];
        $timestamp = now();

        foreach ($records as $record) {
            $memberId = $record['member_id'];
            if (! $existing->has($memberId)) {
                $newRecords[] = $record;

                continue;
            }

            $member = $existing->get($memberId);
            $changedFields = [];
            foreach (['record_number', 'member_id', 'name', 'status', 'room_number', 'remarks'] as $field) {
                $incoming = $record[$field];
                $current = $member->{$field};
                if ($field === 'record_number') {
                    $incoming = (int) $incoming;
                    $current = (int) $current;
                }
                if ($incoming !== $current) {
                    $changedFields[] = $field;
                }
            }
            if ($changedFields === []) {
                continue;
            }

            $decision = $decisions[$memberId] ?? null;
            if (! $appendAll && $decision !== 'incoming') {
                if ($decision === 'existing') {
                    continue;
                }
                throw ValidationException::withMessages([
                    'file' => "MemberID '{$memberId}' has changed. Review the duplicate or use Append All.",
                ]);
            }

            $changedRecords[] = [
                'member_id' => $record['member_id'],
                'record_number' => $record['record_number'],
                'name' => $record['name'],
                'status' => $record['status'],
                'room_number' => $record['room_number'],
                'remarks' => $record['remarks'],
                'created_at' => $member->created_at,
                'updated_at' => $timestamp,
            ];
        }

        if ($changedRecords !== []) {
            DB::table('members')->upsert(
                $changedRecords,
                ['member_id'],
                ['record_number', 'name', 'status', 'room_number', 'remarks', 'updated_at'],
            );
        }

        if ($newRecords !== []) {
            $attendanceSessionId = $this->insertMembersAndAttendance($newRecords, $attendanceSessionId, true);
        }

        return $attendanceSessionId;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, int>  $summary
     */
    private function appendValidatedRows(array $rows, ?int $attendanceSessionId, array &$summary): ?int
    {
        $records = [];
        foreach ($rows as $row) {
            if ($row['classification'] === 'invalid') {
                $summary['invalid_records_skipped']++;

                continue;
            }
            if ($row['classification'] === 'worksheet_duplicate') {
                $summary['worksheet_duplicates_skipped']++;

                continue;
            }
            $records[] = $row['record'];
        }

        if ($records === []) {
            return $attendanceSessionId;
        }

        $existing = Member::query()
            ->whereIn('member_id', array_column($records, 'member_id'))
            ->get(['id', 'record_number', 'member_id', 'name', 'status', 'room_number', 'remarks'])
            ->keyBy('member_id');
        $newRecords = [];

        foreach ($records as $record) {
            $member = $existing->get($record['member_id']);
            if ($member === null) {
                $newRecords[] = $record;

                continue;
            }

            $identical = (int) $member->record_number === $record['record_number']
                && (string) $member->member_id === $record['member_id']
                && (string) $member->name === $record['name']
                && (string) $member->status === $record['status']
                && $member->room_number === $record['room_number']
                && $member->remarks === $record['remarks'];

            if ($identical) {
                $summary['identical_records_skipped']++;
            } else {
                $summary['changed_duplicates_skipped']++;
            }
        }

        if ($newRecords !== []) {
            $attendanceSessionId = $this->insertMembersAndAttendance($newRecords, $attendanceSessionId, true);
            $summary['new_members_added'] += count($newRecords);
        }

        return $attendanceSessionId;
    }

    private function insertMembersAndAttendance(
        array $records,
        ?int $attendanceSessionId,
        bool $returnMemberIds = false,
    ): int {
        $timestamp = now();
        if ($attendanceSessionId === null) {
            $session = AttendanceSession::query()->where('is_active', true)->first();
            if ($session === null) {
                $session = AttendanceSession::query()->create([
                    'name' => 'Default Attendance Session',
                    'is_active' => true,
                    'started_at' => $timestamp,
                ]);
            }
            $attendanceSessionId = $session->id;
        }

        $memberRows = array_map(
            fn (array $record) => [
                ...$record,
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ],
            $records,
        );

        $connection = DB::connection();
        $usesReturning = $returnMemberIds && in_array($connection->getDriverName(), ['pgsql', 'sqlite'], true);
        if ($usesReturning) {
            $memberIds = $this->insertMembersReturningIds($memberRows);
        } else {
            DB::table('members')->insert($memberRows);
            $retrievedMemberIds = DB::table('members')
                ->whereIn('member_id', array_column($records, 'member_id'))
                ->pluck('id', 'member_id');
            $memberIds = [];
            foreach ($retrievedMemberIds as $memberId => $id) {
                $memberIds['member_id:'.(string) $memberId] = $id;
            }
        }

        if (count($memberIds) !== count($records)) {
            throw new RuntimeException('Unable to retrieve every inserted member ID.');
        }

        $attendanceRows = array_map(
            function (array $record) use ($memberIds, $attendanceSessionId, $timestamp): array {
                $memberIdKey = 'member_id:'.$record['member_id'];
                if (! array_key_exists($memberIdKey, $memberIds)) {
                    throw new RuntimeException('Unable to retrieve an inserted member ID.');
                }

                return [
                    'attendance_session_id' => $attendanceSessionId,
                    'member_id' => $memberIds[$memberIdKey],
                    'attendance_status' => null,
                    'created_at' => $timestamp,
                    'updated_at' => $timestamp,
                ];
            },
            $records,
        );

        DB::table('attendance_records')->insert($attendanceRows);

        return $attendanceSessionId;
    }

    /**
     * @param  array<string, mixed>  $snapshot
     */
    private function memberMatchesSnapshot(Member $member, array $snapshot): bool
    {
        foreach ([
            'record_number' => (int) $member->record_number,
            'member_id' => (string) $member->member_id,
            'name' => (string) $member->name,
            'status' => (string) $member->status,
            'room_number' => $member->room_number === null ? null : (string) $member->room_number,
            'remarks' => $member->remarks === null ? null : (string) $member->remarks,
        ] as $field => $currentValue) {
            if (! array_key_exists($field, $snapshot) || $snapshot[$field] !== $currentValue) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<int, array<string, mixed>>  $memberRows
     * @return array<string, int|string>
     */
    private function insertMembersReturningIds(array $memberRows): array
    {
        $connection = DB::connection();
        $grammar = $connection->getQueryGrammar();
        $columns = [
            'record_number',
            'member_id',
            'name',
            'status',
            'room_number',
            'remarks',
            'created_at',
            'updated_at',
        ];
        $placeholders = '('.implode(', ', array_fill(0, count($columns), '?')).')';
        $values = implode(', ', array_fill(0, count($memberRows), $placeholders));
        $bindings = [];

        foreach ($memberRows as $row) {
            foreach ($columns as $column) {
                $bindings[] = $row[$column];
            }
        }

        $sql = 'insert into '.$grammar->wrapTable('members')
            .' ('.implode(', ', array_map($grammar->wrap(...), $columns)).')'
            .' values '.$values
            .' returning '.$grammar->wrap('id').', '.$grammar->wrap('member_id');
        $insertedMembers = $connection->selectFromWriteConnection($sql, $bindings);
        $connection->recordsHaveBeenModified();

        return $this->mapReturnedMemberIds($insertedMembers);
    }

    /**
     * @param  array<int, object>  $insertedMembers
     * @return array<string, int|string>
     */
    private function mapReturnedMemberIds(array $insertedMembers): array
    {
        $memberIds = [];
        foreach ($insertedMembers as $member) {
            $memberIdKey = 'member_id:'.(string) $member->member_id;
            if (array_key_exists($memberIdKey, $memberIds)) {
                throw new RuntimeException('The database returned a duplicate MemberID for an inserted batch.');
            }
            $memberIds[$memberIdKey] = $member->id;
        }

        return $memberIds;
    }
}
