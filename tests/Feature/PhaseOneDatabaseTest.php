<?php

namespace Tests\Feature;

use App\Models\AttendanceRecord;
use App\Models\AttendanceSession;
use App\Models\Member;
use Database\Seeders\AttendanceSessionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PhaseOneDatabaseTest extends TestCase
{
    use RefreshDatabase;

    public function test_default_attendance_session_can_be_seeded(): void
    {
        $this->seed(AttendanceSessionSeeder::class);

        $session = AttendanceSession::where('name', 'Default Attendance Session')->first();

        $this->assertNotNull($session);
        $this->assertTrue($session->is_active);
        $this->assertSame(1, AttendanceSession::where('is_active', true)->count());
    }

    public function test_member_and_attendance_relationships_and_unique_constraint(): void
    {
        $member = Member::create([
            'record_number' => 1,
            'member_id' => '000558',
            'name' => 'SANTOS, MARK A.',
            'status' => 'MIGS',
            'room_number' => 'R1.1',
            'remarks' => 'Updated',
        ]);

        $session = AttendanceSession::create([
            'name' => 'Default Attendance Session',
            'is_active' => true,
        ]);

        AttendanceRecord::create([
            'attendance_session_id' => $session->id,
            'member_id' => $member->id,
            'attendance_status' => null,
        ]);

        $this->assertTrue($member->attendanceRecords()->first()->member->is($member));
        $this->assertTrue($session->attendanceRecords()->first()->attendanceSession->is($session));

        $this->expectException(QueryException::class);

        AttendanceRecord::create([
            'attendance_session_id' => $session->id,
            'member_id' => $member->id,
            'attendance_status' => 'present',
        ]);
    }
}
