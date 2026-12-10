<?php

namespace Tests\Feature;

use App\Models\AttendanceSession;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AccessControlTest extends TestCase
{
    use RefreshDatabase;


    protected function setUp(): void
    {
    parent::setUp();

    foreach ([
        'admin' => 'admin-test-code',
        'staff' => 'staff-test-code',
        ] as $role => $code) {
        DB::table('access_credentials')->updateOrInsert(
            ['role' => $role],
            [
                'password_hash' => Hash::make($code),
                'updated_at' => now(),
                'created_at' => now(),
            ]
           );
      }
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

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Admin mode')
            ->assertSee('Clear Data')
            ->assertHeader('Cache-Control', 'max-age=0, must-revalidate, no-cache, no-store, private')
            ->assertHeader('Pragma', 'no-cache');

        $this->patch(route('attendance.update', $member), [
            'attendance_status' => 'present',
            'version' => 0,
            'session_id' => $session->id,
        ])->assertOk()->assertJsonPath('attendance_status', 'present');

        $this->assertDatabaseHas('attendance_records', [
            'attendance_session_id' => $session->id,
            'member_id' => $member->id,
            'attendance_status' => 'present',
        ]);
    }

    public function test_staff_code_allows_attendance_but_denies_admin_routes(): void
    {
        $session = AttendanceSession::create([
            'name' => 'Default Attendance Session',
            'is_active' => true,
        ]);
        $member = $this->createMember();

        $this->post(route('access.authenticate'), [
            'role' => 'staff',
            'code' => 'staff-test-code',
        ])->assertRedirect(route('dashboard'));

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Staff mode')
            ->assertDontSee('Clear Data');

        $this->patch(route('attendance.update', $member), [
            'attendance_status' => 'absent',
            'version' => 0,
            'session_id' => $session->id,
        ])->assertOk()->assertJsonPath('attendance_status', 'absent');

        $this->post(route('imports.inspect'))->assertForbidden();
        $this->get(route('attendance.export'))->assertForbidden();
        $this->post(route('attendance.clear'))->assertForbidden();
    }


    public function test_guest_agreement_page_is_accessible(): void
    {
        $this->get(route('access.guest-agreement'))
            ->assertOk()
            ->assertSee('GUEST ACCESS')
            ->assertSee('DATA PRIVACY AND CONFIDENTIALITY AGREEMENT')
            ->assertSee('Agree and Continue');
    }

    public function test_guest_must_accept_agreement_before_access_is_granted(): void
    {
        $this->post(route('access.guest'), [
            'agreement_accepted' => '1',
        ])->assertRedirect(route('dashboard'));

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Guest mode');
    }

    public function test_guest_cannot_access_without_accepting_agreement(): void
    {
        $this->post(route('access.guest'))
            ->assertSessionHasErrors('agreement_accepted');

        $this->get(route('dashboard'))
            ->assertRedirect(route('access.show'));
    }

    public function test_guest_sees_only_the_five_allowed_member_columns_and_cannot_change_attendance(): void
    {
        $this->createMember();

        $this->post(route('access.guest'), [
            'agreement_accepted' => '1',
        ])->assertRedirect(route('dashboard'));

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
            ->assertDontSee('Clear Data');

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

    public function test_leaving_access_mode_invalidates_the_session(): void
    {
        $this->withSession([
            'vrams_access_role' => 'guest',
            'test_session_value' => 'should-be-removed',
        ]);

        $this->post(route('access.leave'))
            ->assertRedirect(route('access.show'))
            ->assertSessionMissing('vrams_access_role')
            ->assertSessionMissing('test_session_value');

        $this->get(route('dashboard'))
            ->assertRedirect(route('access.show'));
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
