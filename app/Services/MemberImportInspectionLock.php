<?php

namespace App\Services;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class MemberImportInspectionLock
{
    private const POSTGRES_LOCK_NAMESPACE = 0x5652414D;

    private const POSTGRES_LOCK_ID = 1;

    private ?Connection $connection = null;

    /**
     * @var resource|null
     */
    private $fileHandle = null;

    public function acquire(): bool
    {
        $connection = DB::connection();

        if ($connection->getDriverName() === 'pgsql') {
            $acquired = (int) $connection->scalar(
                'SELECT CASE WHEN pg_try_advisory_lock(?, ?) THEN 1 ELSE 0 END',
                [self::POSTGRES_LOCK_NAMESPACE, self::POSTGRES_LOCK_ID],
                false,
            ) === 1;

            if ($acquired) {
                $this->connection = $connection;
            }

            return $acquired;
        }

        $lockPath = storage_path('framework/cache/locks/member-import-inspection.lock');
        $lockDirectory = dirname($lockPath);
        if (! is_dir($lockDirectory)
            && ! mkdir($lockDirectory, 0775, true)
            && ! is_dir($lockDirectory)) {
            throw new RuntimeException('Unable to create the member-import inspection lock directory.');
        }

        $file = fopen($lockPath, 'c');
        if (! is_resource($file)) {
            throw new RuntimeException('Unable to open the member-import inspection lock file.');
        }

        $wouldBlock = 0;
        if (! flock($file, LOCK_EX | LOCK_NB, $wouldBlock)) {
            fclose($file);
            if ($wouldBlock === 1) {
                return false;
            }

            throw new RuntimeException('Unable to acquire the member-import inspection file lock.');
        }

        $this->fileHandle = $file;

        return true;
    }

    public function release(): void
    {
        if ($this->connection !== null) {
            $connection = $this->connection;
            $released = (int) $connection->scalar(
                'SELECT CASE WHEN pg_advisory_unlock(?, ?) THEN 1 ELSE 0 END',
                [self::POSTGRES_LOCK_NAMESPACE, self::POSTGRES_LOCK_ID],
                false,
            ) === 1;

            if (! $released) {
                throw new RuntimeException('Unable to release the member-import inspection database lock.');
            }

            $this->connection = null;

            return;
        }

        if (is_resource($this->fileHandle)) {
            $file = $this->fileHandle;
            $this->fileHandle = null;

            $released = flock($file, LOCK_UN);
            fclose($file);

            if (! $released) {
                throw new RuntimeException('Unable to release the member-import inspection file lock.');
            }
        }
    }
}
