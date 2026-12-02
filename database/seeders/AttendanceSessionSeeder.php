<?php

namespace Database\Seeders;

use App\Models\AttendanceSession;
use App\Services\MemberRegisterStateStore;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class AttendanceSessionSeeder extends Seeder
{
    public function run(MemberRegisterStateStore $registerState): void
    {
        DB::transaction(function () use ($registerState): void {
            $registerState->lock();
            $session = AttendanceSession::query()
                ->where('name', 'Default Attendance Session')
                ->first();
            $changed = false;

            if ($session === null) {
                AttendanceSession::query()
                    ->where('is_active', true)
                    ->update(['is_active' => false]);

                $session = AttendanceSession::query()->create([
                    'name' => 'Default Attendance Session',
                    'is_active' => true,
                    'started_at' => now(),
                ]);
                $changed = true;
            } else {
                $deactivatedSessions = AttendanceSession::query()
                    ->where('id', '!=', $session->id)
                    ->where('is_active', true)
                    ->update(['is_active' => false]);
                $changed = $deactivatedSessions > 0;

                if (! $session->is_active) {
                    $session->update(['is_active' => true]);
                    $changed = true;
                }
            }

            if ($changed) {
                $registerState->incrementLocked();
            }
        });
    }
}
