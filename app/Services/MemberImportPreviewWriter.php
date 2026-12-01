<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use JsonException;
use PDO;
use PDOException;
use RuntimeException;

class MemberImportPreviewWriter
{
    private string $partialPath;

    private string $finalizingPath;

    private string $completedPath;

    private string $databasePath;

    private $handle;

    private ?PDO $database = null;

    private ?\PDOStatement $insertMember = null;

    private ?\PDOStatement $insertPreviewRow = null;

    private int $previewRowCount = 0;

    private bool $finalized = false;

    private float $appendRowsWallMs = 0.0;

    private float $initialPreviewWriteMs = 0.0;

    private float $localSqliteDuplicateIndexMs = 0.0;

    private float $previewRewriteMs = 0.0;

    private float $rewriteFlagReadMs = 0.0;

    private int $appendBatches = 0;

    public function __construct(
        private string $token,
        private string $directory,
        private bool $measurePerformance = false,
        private array $timingContext = [],
    ) {
        $base = rtrim($directory, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$token;
        $this->partialPath = $base.'.jsonl.partial';
        $this->finalizingPath = $base.'.jsonl.finalizing';
        $this->completedPath = $base.'.jsonl';
        $this->databasePath = $base.'.sqlite';

        foreach ([
            $this->partialPath,
            $this->finalizingPath,
            $this->completedPath,
            $this->databasePath,
            $this->databasePath.'-journal',
            $this->databasePath.'-wal',
            $this->databasePath.'-shm',
        ] as $path) {
            if (is_file($path)) {
                throw new RuntimeException('A temporary import preview already exists for this token.');
            }
        }

        if (! extension_loaded('pdo_sqlite') || ! in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            throw new RuntimeException('PDO SQLite is required for the temporary import duplicate index.');
        }

        if (! is_dir($directory) || ! is_writable($directory)) {
            throw new RuntimeException('The private import preview directory is not writable.');
        }

        $previewInitializationStartedAt = $this->measurePerformance ? hrtime(true) : null;
        $this->handle = fopen($this->partialPath, 'xb');
        if ($this->handle === false) {
            throw new RuntimeException('Unable to create the incomplete import preview.');
        }
        if ($previewInitializationStartedAt !== null) {
            Log::info('member_import.worksheet_select_timing', array_merge($this->timingContext, [
                'stage' => 'initial_preview_write',
                'event' => 'initialized',
                'elapsed_ms' => round((hrtime(true) - $previewInitializationStartedAt) / 1_000_000, 3),
            ]));
        }

        $indexInitializationStartedAt = $this->measurePerformance ? hrtime(true) : null;
        $indexInitializationCompleted = false;
        try {
            $this->database = new PDO('sqlite:'.$this->databasePath);
            $this->database->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $this->database->exec('PRAGMA journal_mode = DELETE');
            $this->database->exec('PRAGMA synchronous = NORMAL');
            $this->database->exec(
                'CREATE TABLE member_ids (
                    member_id TEXT COLLATE BINARY PRIMARY KEY,
                    occurrence_count INTEGER NOT NULL
                )',
            );
            $this->database->exec(
                'CREATE TABLE preview_rows (
                    row_number INTEGER PRIMARY KEY,
                    member_id TEXT NOT NULL
                )',
            );
            $this->insertMember = $this->database->prepare(
                'INSERT INTO member_ids (member_id, occurrence_count)
                 VALUES (:member_id, 1)
                 ON CONFLICT(member_id) DO UPDATE SET occurrence_count = occurrence_count + 1',
            );
            $this->insertPreviewRow = $this->database->prepare(
                'INSERT INTO preview_rows (row_number, member_id) VALUES (:row_number, :member_id)',
            );
            $indexInitializationCompleted = true;
        } catch (PDOException $exception) {
            $this->cleanup();
            throw new RuntimeException('Unable to initialize the temporary import duplicate index.', 0, $exception);
        } finally {
            if ($indexInitializationStartedAt !== null) {
                $indexInitializationElapsedMs = (hrtime(true) - $indexInitializationStartedAt) / 1_000_000;
                $this->localSqliteDuplicateIndexMs += $indexInitializationElapsedMs;
                Log::info('member_import.worksheet_select_timing', array_merge($this->timingContext, [
                    'stage' => 'local_sqlite_duplicate_index',
                    'event' => $indexInitializationCompleted ? 'initialized' : 'initialization_failed',
                    'elapsed_ms' => round($indexInitializationElapsedMs, 3),
                ]));
            }
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    public function appendRows(array $rows): void
    {
        $this->ensureOpen();
        $appendStartedAt = $this->measurePerformance ? hrtime(true) : null;
        $sqliteElapsedMs = 0.0;
        $previewWriteElapsedMs = 0.0;
        $sqliteStartedAt = $this->measurePerformance ? hrtime(true) : null;
        $this->database?->beginTransaction();
        if ($sqliteStartedAt !== null) {
            $sqliteElapsedMs += (hrtime(true) - $sqliteStartedAt) / 1_000_000;
        }
        $previewRowCount = $this->previewRowCount;

        try {
            foreach ($rows as $row) {
                $sqliteStartedAt = $this->measurePerformance ? hrtime(true) : null;
                try {
                    if ($row['member_id'] !== '') {
                        $this->insertMember?->execute(['member_id' => $row['member_id']]);
                    }
                    $this->insertPreviewRow?->execute([
                        'row_number' => ++$previewRowCount,
                        'member_id' => $row['member_id'],
                    ]);
                } catch (PDOException $exception) {
                    throw new RuntimeException('Unable to update the temporary import duplicate index.', 0, $exception);
                } finally {
                    if ($sqliteStartedAt !== null) {
                        $sqliteElapsedMs += (hrtime(true) - $sqliteStartedAt) / 1_000_000;
                    }
                }

                try {
                    $previewWriteStartedAt = $this->measurePerformance ? hrtime(true) : null;
                    try {
                        $line = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).PHP_EOL;
                    } catch (JsonException $exception) {
                        throw ValidationException::withMessages([
                            'file' => 'The preview contains text that could not be safely stored. Check the workbook and try again.',
                        ]);
                    }
                    $this->writeAll($this->handle, $line, 'Unable to write the incomplete import preview.');
                } finally {
                    if ($previewWriteStartedAt !== null) {
                        $previewWriteElapsedMs += (hrtime(true) - $previewWriteStartedAt) / 1_000_000;
                    }
                }
            }

            $sqliteStartedAt = $this->measurePerformance ? hrtime(true) : null;
            try {
                $this->database?->commit();
            } finally {
                if ($sqliteStartedAt !== null) {
                    $sqliteElapsedMs += (hrtime(true) - $sqliteStartedAt) / 1_000_000;
                }
            }
            $this->previewRowCount = $previewRowCount;
        } catch (\Throwable $exception) {
            if ($this->database?->inTransaction()) {
                $sqliteStartedAt = $this->measurePerformance ? hrtime(true) : null;
                try {
                    $this->database->rollBack();
                } finally {
                    if ($sqliteStartedAt !== null) {
                        $sqliteElapsedMs += (hrtime(true) - $sqliteStartedAt) / 1_000_000;
                    }
                }
            }

            throw $exception;
        }

        if ($this->measurePerformance && $appendStartedAt !== null) {
            $this->appendRowsWallMs += (hrtime(true) - $appendStartedAt) / 1_000_000;
            $this->initialPreviewWriteMs += $previewWriteElapsedMs;
            $this->localSqliteDuplicateIndexMs += $sqliteElapsedMs;
            $this->appendBatches++;
        }

        if ($this->measurePerformance) {
            Log::info('member_import.worksheet_select_timing', array_merge($this->timingContext, [
                'stage' => 'initial_preview_write',
                'event' => 'batch_complete',
                'batch' => $this->appendBatches,
                'elapsed_ms' => round($previewWriteElapsedMs, 3),
                'rows_written' => count($rows),
            ]));
            Log::info('member_import.worksheet_select_timing', array_merge($this->timingContext, [
                'stage' => 'local_sqlite_duplicate_index',
                'event' => 'batch_complete',
                'batch' => $this->appendBatches,
                'elapsed_ms' => round($sqliteElapsedMs, 3),
                'rows_indexed' => count($rows),
            ]));
        }
    }

    /**
     * @return array{
     *     rows_written: int,
     *     append_batches: int,
     *     append_rows_wall_ms: float,
     *     initial_preview_write_ms: float,
     *     local_sqlite_duplicate_index_ms: float,
     *     preview_rewrite_ms: float
     * }
     */
    public function performanceMetrics(): array
    {
        return [
            'rows_written' => $this->previewRowCount,
            'append_batches' => $this->appendBatches,
            'append_rows_wall_ms' => round($this->appendRowsWallMs, 3),
            'initial_preview_write_ms' => round($this->initialPreviewWriteMs, 3),
            'local_sqlite_duplicate_index_ms' => round(
                $this->localSqliteDuplicateIndexMs + $this->rewriteFlagReadMs,
                3,
            ),
            'preview_rewrite_ms' => round(max(0, $this->previewRewriteMs - $this->rewriteFlagReadMs), 3),
        ];
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @param  array<int, string>  $errors
     * @return array<string, mixed>
     */
    public function finalize(array $metadata, array $errors): array
    {
        $this->ensureOpen();
        if ($this->finalized) {
            throw new RuntimeException('The import preview has already been finalized.');
        }

        if (! fflush($this->handle) || ! fclose($this->handle)) {
            $this->handle = null;
            throw new RuntimeException('Unable to close the incomplete import preview.');
        }
        $this->handle = null;

        try {
            $sqliteStartedAt = $this->measurePerformance ? hrtime(true) : null;
            $duplicateMemberCount = (int) $this->database?->query(
                'SELECT COUNT(*) FROM member_ids WHERE occurrence_count > 1',
            )->fetchColumn();
            $duplicateRecordCount = (int) $this->database?->query(
                'SELECT COALESCE(SUM(occurrence_count), 0) FROM member_ids WHERE occurrence_count > 1',
            )->fetchColumn();
            $duplicateMemberIds = $this->database?->query(
                'SELECT member_id FROM member_ids WHERE occurrence_count > 1 ORDER BY rowid LIMIT 20',
            )->fetchAll(PDO::FETCH_COLUMN) ?? [];
            if ($sqliteStartedAt !== null) {
                $this->localSqliteDuplicateIndexMs += (hrtime(true) - $sqliteStartedAt) / 1_000_000;
            }

            $rewriteStartedAt = $this->measurePerformance ? hrtime(true) : null;
            try {
                $this->rewriteWithDuplicateIssues();
            } finally {
                if ($rewriteStartedAt !== null) {
                    $this->previewRewriteMs += (hrtime(true) - $rewriteStartedAt) / 1_000_000;
                }
            }
            $this->closeDatabase();
            $this->deleteDatabaseFiles();

            $hash = hash_file('sha256', $this->finalizingPath);
            if (! is_string($hash)) {
                throw new RuntimeException('Unable to verify the completed import preview.');
            }

            if (is_file($this->completedPath) || ! rename($this->finalizingPath, $this->completedPath)) {
                throw new RuntimeException('Unable to atomically finalize the import preview.');
            }

            $total = $this->finalizedCounts['total'];
            $valid = $this->finalizedCounts['valid'];
            $invalid = $total - $valid;
            $globalErrors = $total === 0
                ? ['The selected worksheet contains no member records.']
                : $errors;

            $this->finalized = true;

            return [
                ...$metadata,
                'token' => $this->token,
                'hash' => $hash,
                'complete' => true,
                'total_records' => $total,
                'valid_records' => $valid,
                'invalid_records' => $invalid,
                'duplicate_member_ids' => $duplicateMemberIds,
                'duplicate_member_id_count' => $duplicateMemberCount,
                'duplicate_records' => $duplicateRecordCount,
                'errors' => $globalErrors,
                'can_commit' => $invalid === 0 && $globalErrors === [],
            ];
        } catch (\Throwable $exception) {
            $this->cleanup();
            throw $exception;
        }
    }

    public function cleanup(bool $removeCompleted = true): void
    {
        if (is_resource($this->handle)) {
            fclose($this->handle);
        }
        $this->handle = null;
        $this->closeDatabase();

        $paths = [
            $this->partialPath,
            $this->finalizingPath,
            $this->databasePath,
            $this->databasePath.'-journal',
            $this->databasePath.'-wal',
            $this->databasePath.'-shm',
        ];
        if ($removeCompleted) {
            $paths[] = $this->completedPath;
        }

        foreach ($paths as $path) {
            if (is_file($path) && ! unlink($path)) {
                throw new RuntimeException('Unable to remove a temporary member-import file.');
            }
        }
    }

    /**
     * @var array{total: int, valid: int}
     */
    private array $finalizedCounts = ['total' => 0, 'valid' => 0];

    private function rewriteWithDuplicateIssues(): void
    {
        $input = fopen($this->partialPath, 'rb');
        if ($input === false) {
            throw new RuntimeException('Unable to read the incomplete import preview.');
        }

        $output = fopen($this->finalizingPath, 'xb');
        if ($output === false) {
            fclose($input);
            throw new RuntimeException('Unable to create the finalizing import preview.');
        }

        try {
            $duplicateFlags = $this->database?->query(
                'SELECT CASE WHEN member_ids.occurrence_count > 1 THEN 1 ELSE 0 END
                 FROM preview_rows
                 LEFT JOIN member_ids ON member_ids.member_id = preview_rows.member_id
                 ORDER BY preview_rows.row_number',
            );
            if ($duplicateFlags === false || $duplicateFlags === null) {
                throw new RuntimeException('Unable to read duplicate flags from the temporary import index.');
            }

            while (($line = fgets($input)) !== false) {
                $row = $this->decodeRow($line);
                $memberId = $row['member_id'] ?? '';

                $flagReadStartedAt = $this->measurePerformance ? hrtime(true) : null;
                $isDuplicate = $duplicateFlags->fetchColumn();
                if ($flagReadStartedAt !== null) {
                    $this->rewriteFlagReadMs += (hrtime(true) - $flagReadStartedAt) / 1_000_000;
                }
                if ($isDuplicate === false) {
                    throw new RuntimeException('The temporary import duplicate index does not match the preview rows.');
                }

                if ((int) $isDuplicate === 1) {
                    $row['issues'][] = "Row {$row['excel_row']}: Duplicate MemberID '{$memberId}' within the workbook.";
                    $row['workbook_duplicate'] = true;
                } else {
                    $row['workbook_duplicate'] = false;
                }

                $this->finalizedCounts['total']++;
                if ($row['issues'] === []) {
                    $this->finalizedCounts['valid']++;
                }

                try {
                    $finalLine = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).PHP_EOL;
                } catch (JsonException $exception) {
                    throw ValidationException::withMessages([
                        'file' => 'The preview contains text that could not be safely stored. Check the workbook and try again.',
                    ]);
                }

                $this->writeAll($output, $finalLine, 'Unable to write the finalizing import preview.');
            }

            if (! feof($input)) {
                throw new RuntimeException('Unable to read the incomplete import preview.');
            }

            if ($duplicateFlags->fetchColumn() !== false) {
                throw new RuntimeException('The temporary import duplicate index does not match the preview rows.');
            }
            $duplicateFlags->closeCursor();

            if (! fflush($output)) {
                throw new RuntimeException('Unable to flush the finalizing import preview.');
            }
        } finally {
            fclose($input);
            fclose($output);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeRow(string $line): array
    {
        try {
            $row = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('The incomplete import preview contains invalid JSON.', 0, $exception);
        }

        if (! is_array($row) || ! isset($row['issues'], $row['record'], $row['excel_row'])) {
            throw new RuntimeException('The incomplete import preview contains an invalid row.');
        }

        return $row;
    }

    private function writeAll($handle, string $value, string $errorMessage): void
    {
        $length = strlen($value);
        $offset = 0;

        while ($offset < $length) {
            $written = fwrite($handle, substr($value, $offset));
            if ($written === false || $written === 0) {
                throw new RuntimeException($errorMessage);
            }

            $offset += $written;
        }
    }

    private function closeDatabase(): void
    {
        $this->insertMember = null;
        $this->insertPreviewRow = null;
        $this->database = null;
    }

    private function ensureOpen(): void
    {
        if (! is_resource($this->handle) || $this->database === null) {
            throw new RuntimeException('The temporary import preview is no longer available.');
        }
    }

    private function deleteDatabaseFiles(): void
    {
        foreach ([
            $this->databasePath,
            $this->databasePath.'-journal',
            $this->databasePath.'-wal',
            $this->databasePath.'-shm',
        ] as $path) {
            if (is_file($path) && ! unlink($path)) {
                throw new RuntimeException('Unable to remove the temporary import duplicate index.');
            }
        }
    }
}
