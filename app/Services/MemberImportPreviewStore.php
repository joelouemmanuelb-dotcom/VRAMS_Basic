<?php

namespace App\Services;

use App\Exceptions\InvalidMemberImportPreview;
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

    private const LIFETIME_HOURS = 2;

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
                throw new InvalidMemberImportPreview('The temporary import preview cannot be read.');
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

    public function hasPreview(string $token): bool
    {
        return $this->isValidToken($token)
            && $this->isFreshFile($this->path($token));
    }

    public function hasStagedWorkbook(string $token): bool
    {
        return $this->isValidToken($token)
            && $this->isFreshFile($this->stagedPath($token));
    }

    public function validateStagedWorkbook(string $token, string $expectedHash): void
    {
        if (! preg_match('/^[a-f0-9]{64}$/i', $expectedHash)) {
            throw new InvalidMemberImportPreview('The staged workbook metadata is incomplete.');
        }

        $path = $this->stagedPath($token);
        $this->assertFreshFile($path);
        $actualHash = hash_file('sha256', $path);
        if (! is_string($actualHash) || ! hash_equals($expectedHash, $actualHash)) {
            throw new InvalidMemberImportPreview('The staged workbook has changed.');
        }
    }

    public function validatePreview(array $preview, ?string $expectedMode = null): void
    {
        $token = $preview['token'] ?? null;
        $hash = $preview['hash'] ?? null;
        $mode = $preview['mode'] ?? null;
        $totalRecords = $preview['total_records'] ?? null;
        $validRecords = $preview['valid_records'] ?? null;
        $invalidRecords = $preview['invalid_records'] ?? null;
        $errors = $preview['errors'] ?? null;
        $duplicateMemberIds = $preview['duplicate_member_ids'] ?? null;
        $duplicateMemberIdCount = $preview['duplicate_member_id_count'] ?? null;
        $duplicateRecords = $preview['duplicate_records'] ?? null;

        if (! is_string($token)
            || ! $this->isValidToken($token)
            || ! is_string($hash)
            || ! preg_match('/^[a-f0-9]{64}$/i', $hash)
            || ! in_array($mode, ['append', 'replace'], true)
            || ($expectedMode !== null && $mode !== $expectedMode)
            || ($preview['complete'] ?? false) !== true
            || ! is_int($totalRecords)
            || $totalRecords < 0
            || ! is_int($validRecords)
            || $validRecords < 0
            || ! is_int($invalidRecords)
            || $invalidRecords < 0
            || $validRecords + $invalidRecords !== $totalRecords
            || ! is_array($errors)
            || ! array_is_list($errors)
            || ! $this->isStringList($errors)
            || ! is_array($duplicateMemberIds)
            || ! array_is_list($duplicateMemberIds)
            || ! $this->isStringList($duplicateMemberIds)
            || ! is_int($duplicateMemberIdCount)
            || $duplicateMemberIdCount < 0
            || ! is_int($duplicateRecords)
            || $duplicateRecords < 0
            || ! is_bool($preview['can_commit'] ?? null)
            || ! is_string($preview['worksheet_name'] ?? null)
            || ! is_int($preview['header_row'] ?? null)
            || $preview['header_row'] < 1
            || ! is_int($preview['chunk_size'] ?? null)
            || $preview['chunk_size'] < 1
            || ! is_int($preview['chunk_count'] ?? null)
            || $preview['chunk_count'] < 0
            || ! is_int($preview['existing_match_count'] ?? null)
            || ! is_int($preview['changed_existing_count'] ?? null)
            || ! is_int($preview['identical_existing_count'] ?? null)
            || ! is_int($preview['new_member_count'] ?? null)) {
            throw new InvalidMemberImportPreview('The import preview metadata is incomplete or invalid.');
        }

        foreach ([
            $preview['existing_match_count'],
            $preview['changed_existing_count'],
            $preview['identical_existing_count'],
            $preview['new_member_count'],
        ] as $count) {
            if ($count < 0) {
                throw new InvalidMemberImportPreview('The import preview metadata contains invalid counts.');
            }
        }

        $appendValidatedCompleted = $preview['append_validated_completed'] ?? false;
        if (! is_bool($appendValidatedCompleted)
            || ($mode === 'replace' && $appendValidatedCompleted)) {
            throw new InvalidMemberImportPreview('The import preview completion metadata is invalid.');
        }

        if ($appendValidatedCompleted) {
            $summary = $preview['append_validated_summary'] ?? null;
            $summaryKeys = [
                'new_members_added',
                'identical_records_skipped',
                'changed_duplicates_skipped',
                'invalid_records_skipped',
                'worksheet_duplicates_skipped',
            ];
            if (! is_array($summary)
                || ! $this->hasExactKeys($summary, $summaryKeys)) {
                throw new InvalidMemberImportPreview('The completed append summary is incomplete.');
            }
            foreach ($summary as $count) {
                if (! is_int($count) || $count < 0) {
                    throw new InvalidMemberImportPreview('The completed append summary is invalid.');
                }
            }
        } elseif (array_key_exists('append_validated_summary', $preview)) {
            throw new InvalidMemberImportPreview('The import preview summary metadata is inconsistent.');
        }

        if ($mode === 'replace') {
            if (! is_int($preview['existing_count'] ?? null)
                || $preview['existing_count'] < 0
                || $preview['existing_match_count'] !== 0
                || $preview['changed_existing_count'] !== 0
                || $preview['identical_existing_count'] !== 0
                || $preview['new_member_count'] !== $validRecords) {
                throw new InvalidMemberImportPreview('The replacement preview metadata is inconsistent.');
            }
        } elseif (($preview['existing_count'] ?? null) !== null) {
            throw new InvalidMemberImportPreview('The append preview metadata is inconsistent.');
        }

        $path = $this->path($token);
        $this->assertFreshFile($path);
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new InvalidMemberImportPreview('The temporary import preview cannot be read.');
        }

        $hashContext = hash_init('sha256');
        $actualCount = 0;
        $actualValidRecords = 0;
        $actualDuplicateRecords = 0;
        $actualDuplicateIds = [];
        $classificationCounts = [
            'new' => 0,
            'identical' => 0,
            'changed' => 0,
            'invalid' => 0,
            'worksheet_duplicate' => 0,
        ];

        try {
            while (($line = fgets($handle)) !== false) {
                hash_update($hashContext, $line);
                $row = $this->decodeRow($line);
                $this->validatePreviewRow($row, $mode);
                $actualCount++;
                if ($row['issues'] === []) {
                    $actualValidRecords++;
                }
                if ($row['workbook_duplicate']) {
                    $actualDuplicateRecords++;
                    $actualDuplicateIds['member_id:'.$row['member_id']] = $row['member_id'];
                }
                if ($mode === 'append') {
                    $classificationCounts[$row['classification']]++;
                }
            }

            if (! feof($handle)) {
                throw new InvalidMemberImportPreview('The temporary import preview is incomplete.');
            }
        } finally {
            fclose($handle);
        }

        $actualHash = hash_final($hashContext);
        if (! hash_equals($hash, $actualHash)
            || $actualCount !== $totalRecords
            || $actualValidRecords !== $validRecords
            || $actualDuplicateRecords !== $duplicateRecords
            || count($actualDuplicateIds) !== $duplicateMemberIdCount
            || array_slice(array_values($actualDuplicateIds), 0, 20) !== $duplicateMemberIds
            || $preview['can_commit'] !== ($invalidRecords === 0 && $errors === [])) {
            throw new InvalidMemberImportPreview('The temporary import preview is incomplete or has changed.');
        }

        if ($mode === 'append'
            && ($preview['new_member_count'] !== $classificationCounts['new']
                || $preview['identical_existing_count'] !== $classificationCounts['identical']
                || $preview['changed_existing_count'] !== $classificationCounts['changed']
                || $preview['existing_match_count'] !== $classificationCounts['identical'] + $classificationCounts['changed']
                || $validRecords !== $classificationCounts['new'] + $classificationCounts['identical'] + $classificationCounts['changed']
                || $invalidRecords !== $classificationCounts['invalid'] + $classificationCounts['worksheet_duplicate'])) {
            throw new InvalidMemberImportPreview('The append preview metadata does not match its rows.');
        }
    }

    public function deleteStagedWorkbook(string $token): void
    {
        if (! $this->isValidToken($token)) {
            return;
        }

        $path = $this->stagedPath($token);
        if (is_file($path) && ! File::delete($path)) {
            throw new RuntimeException('Unable to remove a temporary member-import workbook.');
        }
    }

    /**
     * @return array{items: array<int, array<string, mixed>>, total: int, available: bool}
     */
    public function page(string $token, string $search, int $page, int $perPage): array
    {
        $path = $this->path($token);
        if (! $this->isFreshFile($path)) {
            return ['items' => [], 'total' => 0, 'available' => false];
        }

        $handle = fopen($path, 'rb');
        if ($handle === false) {
            if (! is_file($path)) {
                return ['items' => [], 'total' => 0, 'available' => false];
            }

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
        $this->assertFreshFile($path);

        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new InvalidMemberImportPreview('The temporary import preview cannot be read.');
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
            throw new InvalidMemberImportPreview('The completed preview does not match its validated record count.');
        }

        return $count;
    }

    public function validateReplacementForCommit(string $token, string $expectedHash, int $expectedCount): int
    {
        $this->assertFreshFile($this->path($token));
        $hashContext = hash_init('sha256');
        $count = 0;

        foreach ($this->commitRows($token, $hashContext) as $_record) {
            $count++;
        }

        if (! hash_equals($expectedHash, hash_final($hashContext))) {
            throw new InvalidMemberImportPreview('The import preview changed or expired.');
        }

        if ($count === 0 || $count !== $expectedCount) {
            throw ValidationException::withMessages([
                'token' => 'The completed preview does not match its validated record count.',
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
            throw new InvalidMemberImportPreview('The completed preview does not match its validated record count.');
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
            throw new InvalidMemberImportPreview('The import preview changed or expired.');
        }

        if ($count === 0 || $count !== $expectedCount) {
            throw new InvalidMemberImportPreview('The completed preview does not match its validated record count.');
        }

        $this->assertHash($token, $expectedHash);
    }

    public function assertHash(string $token, string $expectedHash): void
    {
        $path = $this->path($token);
        $this->assertFreshFile($path);
        $actualHash = hash_file('sha256', $path);
        if (! is_string($actualHash) || ! hash_equals($expectedHash, $actualHash)) {
            throw new InvalidMemberImportPreview('The import preview changed or expired.');
        }
    }

    /**
     * @return array<int, string>
     */
    public function issues(string $token): array
    {
        $path = $this->path($token);
        $this->assertFreshFile($path);

        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new InvalidMemberImportPreview('The temporary import preview cannot be read.');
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
        if (! $this->isFreshFile($path)) {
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

        $expiry = now()->subHours(self::LIFETIME_HOURS)->getTimestamp();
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
        if (! $this->isValidToken($token)) {
            throw ValidationException::withMessages([
                'token' => 'The import preview is invalid. Please inspect the workbook again.',
            ]);
        }

        return storage_path(self::DIRECTORY.'/'.$token.'.jsonl');
    }

    private function stagedPath(string $token): string
    {
        if (! $this->isValidToken($token)) {
            throw new InvalidMemberImportPreview('The staged workbook token is invalid.');
        }

        return storage_path(self::DIRECTORY.'/'.$token.'.xlsx');
    }

    private function isFreshFile(string $path): bool
    {
        clearstatcache(true, $path);
        $modifiedAt = is_file($path) ? filemtime($path) : false;

        return is_int($modifiedAt)
            && $modifiedAt >= now()->subHours(self::LIFETIME_HOURS)->getTimestamp();
    }

    private function assertFreshFile(string $path): void
    {
        if (! $this->isFreshFile($path)) {
            throw new InvalidMemberImportPreview('The temporary import file is missing or expired.');
        }
    }

    private function isValidToken(string $token): bool
    {
        return preg_match('/^[a-f0-9-]{36}$/i', $token) === 1;
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeRow(string $line): array
    {
        if (! str_ends_with($line, PHP_EOL)) {
            throw new InvalidMemberImportPreview('The temporary import preview is incomplete.');
        }

        try {
            $row = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidMemberImportPreview('The temporary import preview contains invalid JSON.');
        }

        if (! is_array($row)
            || ! isset($row['issues'], $row['record'])
            || ! is_array($row['issues'])
            || ! is_array($row['record'])) {
            throw new InvalidMemberImportPreview('The temporary import preview contains invalid data.');
        }

        return $row;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function validatePreviewRow(array $row, string $mode): void
    {
        $fields = [
            'excel_row',
            'record_number',
            'member_id',
            'name',
            'status',
            'room_number',
            'remarks',
            'issues',
            'record',
            'workbook_duplicate',
        ];
        if ($mode === 'append') {
            array_push($fields, 'classification', 'existing_record', 'changed_fields');
        }
        $rowFields = array_keys($row);
        sort($fields);
        sort($rowFields);

        $record = $row['record'] ?? null;
        if ($fields !== $rowFields
            || ! is_int($row['excel_row'] ?? null)
            || $row['excel_row'] < 1
            || ! is_string($row['record_number'] ?? null)
            || ! is_string($row['member_id'] ?? null)
            || ! is_string($row['name'] ?? null)
            || ! is_string($row['status'] ?? null)
            || ! $this->isNullableString($row['room_number'] ?? null)
            || ! $this->isNullableString($row['remarks'] ?? null)
            || ! is_array($row['issues'] ?? null)
            || ! array_is_list($row['issues'])
            || ! $this->isStringList($row['issues'])
            || ! is_bool($row['workbook_duplicate'] ?? null)
            || ! is_array($record)
            || ! $this->hasExactKeys($record, [
                'record_number',
                'member_id',
                'name',
                'status',
                'room_number',
                'remarks',
            ])
            || ! is_int($record['record_number'] ?? null)
            || ! is_string($record['member_id'] ?? null)
            || ! is_string($record['name'] ?? null)
            || ! is_string($record['status'] ?? null)
            || ! $this->isNullableString($record['room_number'] ?? null)
            || ! $this->isNullableString($record['remarks'] ?? null)
            || $record['record_number'] !== (int) $row['record_number']
            || $record['member_id'] !== $row['member_id']
            || $record['name'] !== $row['name']
            || $record['status'] !== $row['status']
            || $record['room_number'] !== $row['room_number']
            || $record['remarks'] !== $row['remarks']) {
            throw new InvalidMemberImportPreview('The temporary import preview contains an unexpected row structure.');
        }

        if ($row['workbook_duplicate'] && $row['issues'] === []) {
            throw new InvalidMemberImportPreview('The temporary import preview has inconsistent duplicate data.');
        }

        if ($mode !== 'append') {
            return;
        }

        $classification = $row['classification'] ?? null;
        $existingRecord = $row['existing_record'] ?? null;
        $changedFields = $row['changed_fields'] ?? null;
        if (! in_array($classification, ['new', 'identical', 'changed', 'invalid', 'worksheet_duplicate'], true)
            || ! is_array($changedFields)
            || ! array_is_list($changedFields)
            || ! $this->isStringList($changedFields)) {
            throw new InvalidMemberImportPreview('The append preview contains invalid classification data.');
        }

        if (in_array($classification, ['changed', 'identical'], true)) {
            if (! is_array($existingRecord)
                || ! $this->hasExactKeys($existingRecord, [
                    'record_number',
                    'member_id',
                    'name',
                    'status',
                    'room_number',
                    'remarks',
                ])
                || ! is_int($existingRecord['record_number'] ?? null)
                || ! is_string($existingRecord['member_id'] ?? null)
                || ! is_string($existingRecord['name'] ?? null)
                || ! is_string($existingRecord['status'] ?? null)
                || ! $this->isNullableString($existingRecord['room_number'] ?? null)
                || ! $this->isNullableString($existingRecord['remarks'] ?? null)
                || $existingRecord['member_id'] !== $row['member_id']) {
                throw new InvalidMemberImportPreview('The append preview has an invalid existing-record snapshot.');
            }

            $expectedChangedFields = [];
            foreach (['record_number', 'member_id', 'name', 'status', 'room_number', 'remarks'] as $field) {
                if ($existingRecord[$field] !== $record[$field]) {
                    $expectedChangedFields[] = $field;
                }
            }
            if ($expectedChangedFields !== $changedFields
                || ($classification === 'changed') !== ($changedFields !== [])) {
                throw new InvalidMemberImportPreview('The append preview has inconsistent changed-field data.');
            }
        } elseif ($existingRecord !== null || $changedFields !== []) {
            throw new InvalidMemberImportPreview('The append preview has unexpected existing-record data.');
        }

        $validImportedValues = $record['record_number'] > 0
            && $record['member_id'] !== ''
            && trim($record['name']) !== ''
            && in_array($record['status'], ['MIGS', 'Non-MIGS'], true);
        $validClassification = match ($classification) {
            'worksheet_duplicate' => $row['workbook_duplicate'] && $row['issues'] !== [],
            'invalid' => ! $row['workbook_duplicate'] && $row['issues'] !== [],
            'new', 'identical', 'changed' => ! $row['workbook_duplicate']
                && $row['issues'] === []
                && $validImportedValues,
        };
        if (! $validClassification) {
            throw new InvalidMemberImportPreview('The append preview classification does not match its row.');
        }
    }

    /**
     * @param  array<string, mixed>  $value
     * @param  array<int, string>  $keys
     */
    private function hasExactKeys(array $value, array $keys): bool
    {
        $actualKeys = array_keys($value);
        sort($actualKeys);
        sort($keys);

        return $actualKeys === $keys;
    }

    private function isNullableString(mixed $value): bool
    {
        return $value === null || is_string($value);
    }

    /**
     * @param  array<mixed>  $values
     */
    private function isStringList(array $values): bool
    {
        foreach ($values as $value) {
            if (! is_string($value)) {
                return false;
            }
        }

        return true;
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
        $this->assertFreshFile($path);
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new InvalidMemberImportPreview('The temporary import preview cannot be read.');
        }
        try {
            while (($line = fgets($handle)) !== false) {
                yield $this->decodeRow($line);
            }
            if (! feof($handle)) {
                throw new InvalidMemberImportPreview('The temporary import preview is incomplete.');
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
                throw new InvalidMemberImportPreview('The preview contains an invalid append record.');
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
                throw new InvalidMemberImportPreview('The preview classification is inconsistent.');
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
        $this->assertFreshFile($path);

        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new InvalidMemberImportPreview('The temporary import preview cannot be read.');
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
                throw new InvalidMemberImportPreview('The temporary import preview is incomplete.');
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
