<?php

namespace Tests\Feature;

use App\Models\AttendanceSession;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AccessControlTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'access.admin_code_hash' => Hash::make('admin-test-code'),
            'access.staff_code_hash' => Hash::make('staff-test-code'),
        ]);
    }

    public function test_admin_code_grants_admin_access_and_admin_can_mark_attendance(): void
    {
        $session = AttendanceSession::create([
            'name' => 'Default Attendance Session',
            'is_active' => true,
        ]);
        $member = $this->createMember();

        $this->post(route('access.authenticate'), [
            'role' => 'admin',
            'code' => 'admin-test-code',
        ])->assertRedirect(route('dashboard'));

        $this->get(route('dashboard'))->assertOk()->assertSee('Admin mode')->assertSee('Clear session and member register');

        $this->patch(route('attendance.update', $member), [
            'attendance_status' => 'present',
        ])->assertOk()->assertJsonPath('attendance_status', 'present');

        $this->assertDatabaseHas('attendance_records', [
            'attendance_session_id' => $session->id,
            'member_id' => $member->id,
            'attendance_status' => 'present',
        ]);
    }

    public function test_staff_code_allows_attendance_but_denies_admin_routes(): void
    {
        AttendanceSession::create([
            'name' => 'Default Attendance Session',
            'is_active' => true,
        ]);
        $member = $this->createMember();

        $this->post(route('access.authenticate'), [
            'role' => 'staff',
            'code' => 'staff-test-code',
        ])->assertRedirect(route('dashboard'));

        $this->get(route('dashboard'))->assertOk()->assertSee('Staff mode')->assertDontSee('Clear session and member register');

        $this->patch(route('attendance.update', $member), [
            'attendance_status' => 'absent',
        ])->assertOk()->assertJsonPath('attendance_status', 'absent');

        $this->post(route('imports.inspect'))->assertForbidden();
        $this->get(route('attendance.export'))->assertForbidden();
        $this->post(route('attendance.clear'))->assertForbidden();
    }

    public function test_guest_sees_only_the_five_allowed_member_columns_and_cannot_change_attendance(): void
    {
        $this->createMember();

        $this->post(route('access.guest'))->assertRedirect(route('dashboard'));

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Guest mode')
            ->assertSee('MemberID')
            ->assertSee('Name')
            ->assertSee('Status')
            ->assertSee('Room No.')
            ->assertSee('Remarks')
            ->assertDontSee('<th>No.</th>', false)
            ->assertDontSee('Attendance</th>', false)
            ->assertDontSee('Present</button>', false)
            ->assertDontSee('Absent</button>', false)
            ->assertDontSee('Clear session and member register');

        $member = Member::firstOrFail();
        $this->patch(route('attendance.update', $member), [
            'attendance_status' => 'present',
        ])->assertForbidden();
    }

    public function test_incorrect_security_code_does_not_grant_access(): void
    {
        $this->post(route('access.authenticate'), [
            'role' => 'admin',
            'code' => 'incorrect-code',
        ])->assertSessionHasErrors('code');

        $this->get(route('dashboard'))->assertRedirect(route('access.show'));
    }

    public function test_leaving_access_mode_removes_the_role_from_the_session(): void
    {
        $this->withSession(['vrams_access_role' => 'guest']);

        $this->post(route('access.leave'))->assertRedirect(route('access.show'));

        $this->get(route('dashboard'))->assertRedirect(route('access.show'));
    }

    private function createMember(): Member
    {
        return Member::create([
            'record_number' => 1,
            'member_id' => '000123',
            'name' => 'Juan Dela Cruz',
            'status' => 'MIGS',
            'room_number' => 'Room 1',
            'remarks' => 'Updated',
        ]);
    }
}
