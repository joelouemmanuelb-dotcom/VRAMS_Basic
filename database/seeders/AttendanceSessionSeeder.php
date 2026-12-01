<?php

namespace Database\Seeders;

use App\Models\AttendanceSession;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class AttendanceSessionSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function () {
            AttendanceSession::query()->update(['is_active' => false]);

            $session = AttendanceSession::query()->firstOrCreate(
                ['name' => 'Default Attendance Session'],
                ['is_active' => true, 'started_at' => now()],
            );
            $session->update(['is_active' => true]);
        });
    }
}
