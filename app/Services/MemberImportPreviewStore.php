<?php

namespace App\Services;

use App\Models\Member;
use Generator;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use JsonException;
use RuntimeException;

class MemberImportPreviewStore
{
    private const DIRECTORY = 'app/private/member-imports';

    /**
     * @return array{hash: string, existing_matches: int, changed: int, identical: int, new: int, invalid: int, worksheet_duplicates: int}
     */
    public function classifyAppendPreview(
        string $token,
        string $currentHash,
        bool $measurePerformance = false,
        array $timingContext = [],
    ): array {
        $classificationStartedAt = $measurePerformance ? hrtime(true) : null;
        $path = $this->path($token);
        $this->assertHash($token, $currentHash);
        $classifiedPath = $path.'.classifying';
        if (is_file($classifiedPath)) {
            throw new RuntimeException('A temporary append classification is already in progress.');
        }

        $input = fopen($path, 'rb');
        $output = fopen($classifiedPath, 'xb');
        if ($input === false || $output === false) {
            if (is_resource($input)) {
                fclose($input);
            }
            if (is_resource($output)) {
                fclose($output);
            }
            throw new RuntimeException('Unable to classify the temporary import preview.');
        }

        $counts = [
            'existing_matches' => 0,
            'changed' => 0,
            'identical' => 0,
            'new' => 0,
            'invalid' => 0,
            'worksheet_duplicates' => 0,
        ];
        $pending = [];
        $lookupMetrics = [
            'elapsed_ms' => 0.0,
            'batch_count' => 0,
            'rows' => 0,
            'member_ids' => 0,
        ];

        try {
            while (($line = fgets($input)) !== false) {
                $row = $this->decodeRow($line);
                $pending[] = $row;

                if (count($pending) === 500) {
                    $this->writeClassifiedBatch(
                        $pending,
                        $output,
                        $counts,
                        $lookupMetrics,
                        $measurePerformance,
                        $timingContext,
                    );
                    $pending = [];
                }
            }
            if (! feof($input)) {
                throw new RuntimeException('Unable to read the temporary import preview.');
            }
            if ($pending !== []) {
                $this->writeClassifiedBatch(
                    $pending,
                    $output,
                    $counts,
                    $lookupMetrics,
                    $measurePerformance,
                    $timingContext,
                );
            }
            if (! fflush($output)) {
                throw new RuntimeException('Unable to flush the classified import preview.');
            }
        } finally {
            fclose($input);
            fclose($output);
        }

        if (! rename($classifiedPath, $path)) {
            if (is_file($classifiedPath)) {
                unlink($classifiedPath);
            }
            throw new RuntimeException('Unable to finalize append duplicate classification.');
        }

        $hash = $this->hash($token);
        if (! is_string($hash)) {
            throw new RuntimeException('Unable to verify the classified import preview.');
        }

        if ($measurePerformance && $classificationStartedAt !== null) {
            Log::info('member_import.worksheet_select_timing', array_merge($timingContext, [
                'stage' => 'append_classification_against_postgres_members',
                'event' => 'complete',
                'elapsed_ms' => round((hrtime(true) - $classificationStartedAt) / 1_000_000, 3),
                'member_lookup_elapsed_ms' => round($lookupMetrics['elapsed_ms'], 3),
                'member_lookup_batches' => $lookupMetrics['batch_count'],
                'preview_rows_classified' => $lookupMetrics['rows'],
                'member_ids_looked_up' => $lookupMetrics['member_ids'],
            ]));
        }

        return ['hash' => $hash, ...$counts];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function duplicateAt(string $token, int $zeroBasedIndex): ?array
    {
        $position = 0;
        foreach ($this->commitRowsIncludingInvalid($token) as $row) {
            if (($row['classification'] ?? null) === 'changed') {
                if ($position === $zeroBasedIndex) {
                    return $row;
                }
                $position++;
            }
        }

        return null;
    }

    public function duplicateCount(string $token): int
    {
        $count = 0;
        foreach ($this->commitRowsIncludingInvalid($token) as $row) {
            if (($row['classification'] ?? null) === 'changed') {
                $count++;
            }
        }

        return $count;
    }

    public function begin(
        string $token,
        bool $measurePerformance = false,
        array $timingContext = [],
    ): MemberImportPreviewWriter {
        $path = $this->path($token);
        File::ensureDirectoryExists(dirname($path));

        return new MemberImportPreviewWriter($token, dirname($path), $measurePerformance, $timingContext);
    }

    /**
     * @return array{items: array<int, array<string, mixed>>, total: int, available: bool}
     */
    public function page(string $token, string $search, int $page, int $perPage): array
    {
        $path = $this->path($token);
        if (! is_file($path)) {
            return ['items' => [], 'total' => 0, 'available' => false];
        }

        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('Unable to read the temporary import preview.');
        }

        $needle = mb_strtolower(trim($search));
        $start = ($page - 1) * $perPage;
        $total = 0;
        $items = [];

        try {
            while (($line = fgets($handle)) !== false) {
                $row = $this->decodeRow($line);
                if (! $this->matchesSearch($row, $needle)) {
                    continue;
                }

                if ($total >= $start && count($items) < $perPage) {
                    $items[] = $row;
                }

                $total++;
            }
        } finally {
            fclose($handle);
        }

        return ['items' => $items, 'total' => $total, 'available' => true];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function records(string $token): array
    {
        $path = $this->path($token);
        if (! is_file($path)) {
            throw ValidationException::withMessages([
                'token' => 'The import preview expired. Please inspect the workbook again.',
            ]);
        }

        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('Unable to read the temporary import preview.');
        }

        $records = [];
        try {
            while (($line = fgets($handle)) !== false) {
                $row = $this->decodeRow($line);
                if ($row['issues'] !== []) {
                    throw ValidationException::withMessages([
                        'token' => 'The preview contains invalid records and cannot be committed.',
                    ]);
                }

                $records[] = $row['record'];
            }
        } finally {
            fclose($handle);
        }

        return $records;
    }

    public function validateForCommit(string $token, string $expectedHash, int $expectedCount): int
    {
        $this->assertHash($token, $expectedHash);

        $count = 0;
        foreach ($this->commitRows($token) as $_record) {
            $count++;
        }

        $this->assertHash($token, $expectedHash);
        if ($count === 0 || $count !== $expectedCount) {
            throw ValidationException::withMessages([
                'token' => 'The completed preview does not match its validated record count. Please inspect the workbook again.',
            ]);
        }

        return $count;
    }

    public function validateReplacementForCommit(string $token, string $expectedHash, int $expectedCount): int
    {
        $hashContext = hash_init('sha256');
        $count = 0;

        foreach ($this->commitRows($token, $hashContext) as $_record) {
            $count++;
        }

        if (! hash_equals($expectedHash, hash_final($hashContext))) {
            throw ValidationException::withMessages([
                'token' => 'The import preview changed or expired. Please inspect the workbook again.',
            ]);
        }

        if ($count === 0 || $count !== $expectedCount) {
            throw ValidationException::withMessages([
                'token' => 'The completed preview does not match its validated record count. Please inspect the workbook again.',
            ]);
        }

        return $count;
    }

    public function validateAppendForCommit(string $token, string $expectedHash, int $expectedCount): int
    {
        $this->assertHash($token, $expectedHash);

        $count = 0;
        foreach ($this->appendCommitRows($token) as $_row) {
            $count++;
        }

        $this->assertHash($token, $expectedHash);
        if ($count === 0 || $count !== $expectedCount) {
            throw ValidationException::withMessages([
                'token' => 'The completed preview does not match its validated record count. Please inspect the workbook again.',
            ]);
        }

        return $count;
    }

    /**
     * @return Generator<int, array<int, array<string, mixed>>>
     */
    public function appendBatches(string $token, int $batchSize, string $expectedHash): Generator
    {
        if ($batchSize < 1 || $batchSize > 1000) {
            throw new RuntimeException('The import batch size is outside the safe range.');
        }

        $this->assertHash($token, $expectedHash);

        $batch = [];
        foreach ($this->appendCommitRows($token) as $row) {
            $batch[] = $row;
            if (count($batch) === $batchSize) {
                yield $batch;
                $batch = [];
            }
        }

        if ($batch !== []) {
            yield $batch;
        }

        $this->assertHash($token, $expectedHash);
    }

    /**
     * @return Generator<int, array<int, array<string, mixed>>>
     */
    public function recordBatches(string $token, int $batchSize, string $expectedHash): Generator
    {
        if ($batchSize < 1 || $batchSize > 1000) {
            throw new RuntimeException('The import batch size is outside the safe range.');
        }

        $this->assertHash($token, $expectedHash);

        $batch = [];
        foreach ($this->commitRows($token) as $record) {
            $batch[] = $record;
            if (count($batch) === $batchSize) {
                yield $batch;
                $batch = [];
            }
        }

        if ($batch !== []) {
            yield $batch;
        }

        $this->assertHash($token, $expectedHash);
    }

    /**
     * @return Generator<int, array<int, array<string, mixed>>>
     */
    public function replacementBatches(
        string $token,
        int $batchSize,
        string $expectedHash,
        int $expectedCount,
    ): Generator {
        if ($batchSize < 1 || $batchSize > 1000) {
            throw new RuntimeException('The import batch size is outside the safe range.');
        }

        $hashContext = hash_init('sha256');
        $count = 0;
        $batch = [];

        foreach ($this->commitRows($token, $hashContext) as $record) {
            $count++;
            $batch[] = $record;
            if (count($batch) === $batchSize) {
                yield $batch;
                $batch = [];
            }
        }

        if ($batch !== []) {
            yield $batch;
        }

        if (! hash_equals($expectedHash, hash_final($hashContext))) {
            throw ValidationException::withMessages([
                'token' => 'The import preview changed or expired. Please inspect the workbook again.',
            ]);
        }

        if ($count === 0 || $count !== $expectedCount) {
            throw ValidationException::withMessages([
                'token' => 'The completed preview does not match its validated record count. Please inspect the workbook again.',
            ]);
        }

        $this->assertHash($token, $expectedHash);
    }

    public function assertHash(string $token, string $expectedHash): void
    {
        $actualHash = $this->hash($token);
        if (! is_string($actualHash) || ! hash_equals($expectedHash, $actualHash)) {
            throw ValidationException::withMessages([
                'token' => 'The import preview changed or expired. Please inspect the workbook again.',
            ]);
        }
    }

    /**
     * @return array<int, string>
     */
    public function issues(string $token): array
    {
        $path = $this->path($token);
        if (! is_file($path)) {
            throw ValidationException::withMessages([
                'token' => 'The import preview expired. Please inspect the workbook again.',
            ]);
        }

        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('Unable to read the temporary import preview.');
        }

        $issues = [];
        try {
            while (($line = fgets($handle)) !== false) {
                array_push($issues, ...$this->decodeRow($line)['issues']);
            }
        } finally {
            fclose($handle);
        }

        return $issues;
    }

    public function hash(string $token): ?string
    {
        $path = $this->path($token);
        if (! is_file($path)) {
            return null;
        }

        $hash = hash_file('sha256', $path);

        return is_string($hash) ? $hash : null;
    }

    public function delete(string $token): void
    {
        if (! preg_match('/^[a-f0-9-]{36}$/i', $token)) {
            return;
        }

        $base = storage_path(self::DIRECTORY.'/'.$token);
        foreach ([
            $base.'.jsonl',
            $base.'.jsonl.partial',
            $base.'.jsonl.finalizing',
            $base.'.sqlite',
            $base.'.sqlite-journal',
            $base.'.sqlite-wal',
            $base.'.sqlite-shm',
            $base.'.jsonl.classifying',
        ] as $path) {
            if (is_file($path) && ! File::delete($path)) {
                throw new RuntimeException('Unable to remove a temporary member-import file.');
            }
        }
    }

    public function cleanupExpired(): void
    {
        $directory = storage_path(self::DIRECTORY);
        if (! File::isDirectory($directory)) {
            return;
        }

        $expiry = now()->subHours(2)->getTimestamp();
        foreach (File::files($directory) as $file) {
            if (! preg_match('/^[a-f0-9-]{36}\.(xlsx|jsonl(?:\.(?:partial|finalizing|classifying))?|sqlite(?:-(?:journal|wal|shm))?)$/i', $file->getFilename())) {
                continue;
            }

            if ($file->getMTime() < $expiry && ! File::delete($file->getPathname())) {
                throw new RuntimeException('Unable to remove an expired temporary member-import file.');
            }
        }
    }

    private function path(string $token): string
    {
        if (! preg_match('/^[a-f0-9-]{36}$/i', $token)) {
            throw ValidationException::withMessages([
                'token' => 'The import preview is invalid. Please inspect the workbook again.',
            ]);
        }

        return storage_path(self::DIRECTORY.'/'.$token.'.jsonl');
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeRow(string $line): array
    {
        try {
            $row = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('The temporary import preview could not be read.');
        }

        if (! is_array($row)
            || ! isset($row['issues'], $row['record'])
            || ! is_array($row['issues'])
            || ! is_array($row['record'])) {
            throw new RuntimeException('The temporary import preview contains invalid data.');
        }

        return $row;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, int>  $counts
     */
    private function writeClassifiedBatch(
        array &$rows,
        mixed $output,
        array &$counts,
        array &$lookupMetrics,
        bool $measurePerformance,
        array $timingContext,
    ): void {
        $memberIds = array_values(array_unique(array_filter(
            array_column(array_map(static fn (array $row): array => $row['record'], $rows), 'member_id'),
            static fn ($memberId): bool => is_string($memberId) && $memberId !== '',
        )));

        $lookupStartedAt = $measurePerformance ? hrtime(true) : null;
        $existing = Member::query()
            ->whereIn('member_id', $memberIds)
            ->get(['record_number', 'member_id', 'name', 'status', 'room_number', 'remarks'])
            ->keyBy('member_id');
        $lookupElapsedMs = 0.0;
        if ($lookupStartedAt !== null) {
            $lookupElapsedMs = (hrtime(true) - $lookupStartedAt) / 1_000_000;
            $lookupMetrics['elapsed_ms'] += $lookupElapsedMs;
            $lookupMetrics['batch_count']++;
            $lookupMetrics['rows'] += count($rows);
            $lookupMetrics['member_ids'] += count($memberIds);
        }

        if ($measurePerformance) {
            Log::info('member_import.worksheet_select_timing', array_merge($timingContext, [
                'stage' => 'append_member_lookup_batch',
                'batch' => $lookupMetrics['batch_count'],
                'elapsed_ms' => round($lookupElapsedMs, 3),
                'rows' => count($rows),
                'member_ids_queried' => count($memberIds),
            ]));
        }

        foreach ($rows as &$row) {
            $record = $row['record'];
            if (($row['workbook_duplicate'] ?? false) === true) {
                $row['classification'] = 'worksheet_duplicate';
                $row['existing_record'] = null;
                $row['changed_fields'] = [];
                $counts['worksheet_duplicates']++;
            } elseif ($row['issues'] !== []) {
                $row['classification'] = 'invalid';
                $row['existing_record'] = null;
                $row['changed_fields'] = [];
                $counts['invalid']++;
            } elseif (! $existing->has($record['member_id'])) {
                $row['classification'] = 'new';
                $row['existing_record'] = null;
                $row['changed_fields'] = [];
                $counts['new']++;
            } else {
                $member = $existing->get($record['member_id']);
                $existingRecord = [
                    'record_number' => (int) $member->record_number,
                    'member_id' => (string) $member->member_id,
                    'name' => (string) $member->name,
                    'status' => (string) $member->status,
                    'room_number' => $member->room_number,
                    'remarks' => $member->remarks,
                ];
                $changedFields = [];
                foreach (['record_number', 'member_id', 'name', 'status', 'room_number', 'remarks'] as $field) {
                    if (($existingRecord[$field] ?? null) !== ($record[$field] ?? null)) {
                        $changedFields[] = $field;
                    }
                }

                $row['existing_record'] = $existingRecord;
                $row['changed_fields'] = $changedFields;
                if ($changedFields === []) {
                    $row['classification'] = 'identical';
                    $counts['identical']++;
                } else {
                    $row['classification'] = 'changed';
                    $counts['changed']++;
                }
                $counts['existing_matches']++;
            }

            try {
                $line = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).PHP_EOL;
            } catch (JsonException $exception) {
                throw new RuntimeException('Unable to safely rewrite the classified import preview.', 0, $exception);
            }
            $this->writeAll($output, $line, 'Unable to write the classified import preview.');
        }
        unset($row);
    }

    /**
     * @return Generator<int, array<string, mixed>>
     */
    private function commitRowsIncludingInvalid(string $token): Generator
    {
        $path = $this->path($token);
        if (! is_file($path)) {
            throw ValidationException::withMessages([
                'token' => 'The import preview expired. Please inspect the workbook again.',
            ]);
        }
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('Unable to read the temporary import preview.');
        }
        try {
            while (($line = fgets($handle)) !== false) {
                yield $this->decodeRow($line);
            }
            if (! feof($handle)) {
                throw new RuntimeException('Unable to read the temporary import preview.');
            }
        } finally {
            fclose($handle);
        }
    }

    private function writeAll(mixed $handle, string $content, string $failureMessage): void
    {
        $length = strlen($content);
        $offset = 0;
        while ($offset < $length) {
            $written = fwrite($handle, substr($content, $offset));
            if ($written === false || $written === 0) {
                throw new RuntimeException($failureMessage);
            }
            $offset += $written;
        }
    }

    /**
     * @return Generator<int, array<string, mixed>>
     */
    private function appendCommitRows(string $token): Generator
    {
        foreach ($this->commitRowsIncludingInvalid($token) as $row) {
            $record = $row['record'];
            $classification = $row['classification'] ?? null;
            $validRecordShape = is_int($row['excel_row'] ?? null)
                && $row['excel_row'] > 0
                && isset($record['record_number'])
                && is_int($record['record_number'])
                && array_key_exists('member_id', $record)
                && is_string($record['member_id'])
                && array_key_exists('name', $record)
                && is_string($record['name'])
                && array_key_exists('status', $record)
                && is_string($record['status'])
                && array_key_exists('room_number', $record)
                && ($record['room_number'] === null || is_string($record['room_number']))
                && array_key_exists('remarks', $record)
                && ($record['remarks'] === null || is_string($record['remarks']))
                && array_is_list($row['issues'])
                && array_reduce(
                    $row['issues'],
                    static fn (bool $valid, mixed $issue): bool => $valid && is_string($issue),
                    true,
                );

            if (! $validRecordShape || ! in_array(
                $classification,
                ['new', 'identical', 'changed', 'invalid', 'worksheet_duplicate'],
                true,
            )) {
                throw ValidationException::withMessages([
                    'token' => 'The preview contains an invalid append record. Please inspect the workbook again.',
                ]);
            }

            $workbookDuplicate = ($row['workbook_duplicate'] ?? false) === true;
            $validImportedValues = $record['record_number'] > 0
                && $record['member_id'] !== ''
                && trim($record['name']) !== ''
                && in_array($record['status'], ['MIGS', 'Non-MIGS'], true);
            $validClassification = match ($classification) {
                'worksheet_duplicate' => $workbookDuplicate && $row['issues'] !== [],
                'invalid' => ! $workbookDuplicate && $row['issues'] !== [],
                default => ! $workbookDuplicate && $row['issues'] === [] && $validImportedValues,
            };
            if (! $validClassification) {
                throw ValidationException::withMessages([
                    'token' => 'The preview classification is inconsistent. Please inspect the workbook again.',
                ]);
            }

            yield $row;
        }
    }

    /**
     * @return Generator<int, array<string, mixed>>
     */
    private function commitRows(string $token, ?\HashContext $hashContext = null): Generator
    {
        $path = $this->path($token);
        if (! is_file($path)) {
            throw ValidationException::withMessages([
                'token' => 'The import preview expired. Please inspect the workbook again.',
            ]);
        }

        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('Unable to read the temporary import preview.');
        }

        try {
            while (($line = fgets($handle)) !== false) {
                if ($hashContext !== null) {
                    hash_update($hashContext, $line);
                }

                $row = $this->decodeRow($line);
                $record = $row['record'];
                $excelRow = $row['excel_row'] ?? null;

                if ($row['issues'] !== []) {
                    throw ValidationException::withMessages([
                        'file' => $row['issues'],
                    ]);
                }

                if (! is_int($excelRow)
                    || ! isset($record['record_number'])
                    || ! is_int($record['record_number'])
                    || $record['record_number'] < 1
                    || ! isset($record['member_id'])
                    || ! is_string($record['member_id'])
                    || $record['member_id'] === ''
                    || ! isset($record['name'])
                    || ! is_string($record['name'])
                    || trim($record['name']) === ''
                    || ! isset($record['status'])
                    || ! in_array($record['status'], ['MIGS', 'Non-MIGS'], true)
                    || ! array_key_exists('room_number', $record)
                    || ($record['room_number'] !== null && ! is_string($record['room_number']))
                    || ! array_key_exists('remarks', $record)
                    || ($record['remarks'] !== null && ! is_string($record['remarks']))) {
                    throw ValidationException::withMessages([
                        'file' => is_int($excelRow)
                            ? "The preview record at Excel row {$excelRow} is invalid. Please inspect the workbook again."
                            : 'The preview contains a record with an invalid Excel row number. Please inspect the workbook again.',
                    ]);
                }

                yield $record;
            }

            if (! feof($handle)) {
                throw new RuntimeException('Unable to read the temporary import preview.');
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function matchesSearch(array $row, string $needle): bool
    {
        if ($needle === '') {
            return true;
        }

        $searchable = [
            $row['excel_row'] ?? '',
            $row['record_number'] ?? '',
            $row['member_id'] ?? '',
            $row['name'] ?? '',
            $row['status'] ?? '',
            $row['room_number'] ?? '',
            $row['remarks'] ?? '',
            implode(' ', $row['issues']),
        ];

        foreach ($searchable as $value) {
            if ($value !== null && str_contains(mb_strtolower((string) $value), $needle)) {
                return true;
            }
        }

        return false;
    }
}
