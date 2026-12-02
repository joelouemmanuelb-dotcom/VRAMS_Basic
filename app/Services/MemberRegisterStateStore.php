<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use RuntimeException;

class MemberRegisterStateStore
{
    private const STATE_ID = 1;

    public function currentVersion(): int
    {
        $version = DB::table('member_register_state')
            ->where('id', self::STATE_ID)
            ->value('version');

        if ($version === null) {
            throw new RuntimeException('The member register state has not been initialized.');
        }

        return (int) $version;
    }

    public function lock(): int
    {
        $state = DB::table('member_register_state')
            ->where('id', self::STATE_ID)
            ->lockForUpdate()
            ->first();

        if ($state === null) {
            throw new RuntimeException('The member register state has not been initialized.');
        }

        return (int) $state->version;
    }

    public function incrementLocked(): void
    {
        $updated = DB::table('member_register_state')
            ->where('id', self::STATE_ID)
            ->increment('version', 1, ['updated_at' => now()]);

        if ($updated !== 1) {
            throw new RuntimeException('The member register state could not be updated.');
        }
    }
}
