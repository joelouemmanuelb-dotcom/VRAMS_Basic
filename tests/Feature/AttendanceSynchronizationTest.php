<?php

namespace Tests\Feature;

use App\Models\AttendanceRecord;
use App\Models\AttendanceSession;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AttendanceSynchronizationTest extends TestCase
{
    use RefreshDatabase;

    private AttendanceSession $session;

    private Member $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withSession(['vrams_access_role' => 'staff']);
        $this->session = AttendanceSession::create(['name' => 'Attendance', 'is_active' => true]);
        $this->member = Member::create([
            'record_number' => 1,
            'member_id' => 'M-100',
            'name' => 'Test Member',
            'status' => 'MIGS',
        ]);
    }

    public function test_unmarked_member_can_be_marked_present_or_absent(): void
    {
        $this->patchAttendance('present', 0)->assertOk()->assertJsonPath('version', 1);
        $this->patchAttendance('absent', 1)->assertOk()->assertJsonPath('version', 2);
        $this->assertSame('absent', AttendanceRecord::firstOrFail()->attendance_status);
        $this->assertDatabaseCount('attendance_changes', 2);
    }

    public function test_unmarked_member_can_be_marked_absent(): void
    {
        $this->patchAttendance('absent', 0)->assertOk()->assertJsonPath('version', 1);
        $this->assertSame('absent', AttendanceRecord::firstOrFail()->attendance_status);
    }

    public function test_stale_opposite_status_is_a_conflict_and_same_status_is_idempotent(): void
    {
        $this->patchAttendance('present', 0)->assertOk();
        $this->assertDatabaseCount('attendance_changes', 1);

        $this->patchAttendance('present', 0)->assertOk()->assertJsonPath('version', 1);
        $this->assertDatabaseCount('attendance_changes', 1);
        $this->patchAttendance('absent', 0)->assertStatus(409)
            ->assertJsonPath('conflict', true)
            ->assertJsonPath('member.id', 'M-100')
            ->assertJsonPath('member.name', 'Test Member')
            ->assertJsonPath('attendance_status', 'present')
            ->assertJsonPath('version', 1);
        $this->assertSame('present', AttendanceRecord::firstOrFail()->attendance_status);
        $this->assertDatabaseCount('attendance_changes', 1);
    }

    public function test_latest_version_allows_a_legitimate_correction_and_confirmation_is_revalidated(): void
    {
        $this->patchAttendance('absent', 0)->assertOk();
        $this->patchAttendance('present', 0)->assertStatus(409)->assertJsonPath('version', 1);

        // This is the explicit confirm action using the conflict's latest version.
        $this->patchAttendance('present', 1)->assertOk()->assertJsonPath('version', 2);
        $this->patchAttendance('absent', 1)->assertStatus(409)->assertJsonPath('version', 2);
        $this->assertSame('present', AttendanceRecord::firstOrFail()->attendance_status);
    }

    public function test_updates_to_an_unrelated_member_do_not_conflict(): void
    {
        $this->patchAttendance('present', 0)->assertOk();
        $other = Member::create([
            'record_number' => 2,
            'member_id' => 'M-200',
            'name' => 'Other Member',
            'status' => 'MIGS',
        ]);
        $this->patch(route('attendance.update', $other), [
            'attendance_status' => 'present', 'version' => 0, 'session_id' => $this->session->id,
        ])->assertOk();
        $this->patchAttendance('absent', 1)->assertOk();
    }

    public function test_poll_returns_only_ordered_session_changes_and_does_not_write(): void
    {
        $this->patchAttendance('present', 0)->assertOk();
        $this->patchAttendance('absent', 1)->assertOk();
        $otherSession = AttendanceSession::create(['name' => 'Other Session', 'is_active' => false]);
        DB::table('attendance_changes')->insert([
            'attendance_session_id' => $otherSession->id,
            'member_id' => $this->member->id,
            'attendance_status' => 'present',
            'attendance_record_version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $savedStatus = AttendanceRecord::firstOrFail()->attendance_status;
        $registerVersion = app(\App\Services\MemberRegisterStateStore::class)->currentVersion();

        $response = $this->getJson(route('attendance.changes', ['since' => 0]))
            ->assertOk()
            ->assertJsonPath('session_id', $this->session->id)
            ->assertJsonPath('has_more', false)
            ->assertJsonPath('changes.0.attendance_status', 'present')
            ->assertJsonPath('changes.0.version', 1)
            ->assertJsonPath('changes.1.attendance_status', 'absent')
            ->assertJsonPath('changes.1.version', 2);
        $changeIds = collect($response->json('changes'))->pluck('id')->all();
        $this->assertTrue($changeIds[0] < $changeIds[1]);
        $this->assertSame($response->json('high_watermark'), $response->json('next_cursor'));

        $this->assertSame($savedStatus, AttendanceRecord::firstOrFail()->attendance_status);
        $this->assertDatabaseCount('attendance_changes', 3);
        $this->assertSame($registerVersion, app(\App\Services\MemberRegisterStateStore::class)->currentVersion());
    }

    public function test_changes_are_batched_without_skipping_cursor_rows(): void
    {
        $this->patchAttendance('present', 0)->assertOk();
        $timestamp = now();
        $rows = [];
        for ($version = 2; $version <= 1002; $version++) {
            $rows[] = [
                'attendance_session_id' => $this->session->id,
                'member_id' => $this->member->id,
                'attendance_status' => $version % 2 === 0 ? 'absent' : 'present',
                'attendance_record_version' => $version,
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ];
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('attendance_changes')->insert($chunk);
        }

        $first = $this->getJson(route('attendance.changes', ['since' => 0]))
            ->assertOk()
            ->assertJsonPath('has_more', true);
        $firstIds = collect($first->json('changes'))->pluck('id');
        $this->assertCount(500, $firstIds);
        $this->assertSame($firstIds->sort()->values()->all(), $firstIds->values()->all());

        $second = $this->getJson(route('attendance.changes', ['since' => $first->json('next_cursor')]))
            ->assertOk()
            ->assertJsonPath('has_more', true);
        $secondIds = collect($second->json('changes'))->pluck('id');
        $this->assertCount(500, $secondIds);
        $this->assertSame($firstIds->last() + 1, $secondIds->first());

        $third = $this->getJson(route('attendance.changes', ['since' => $second->json('next_cursor')]))
            ->assertOk()
            ->assertJsonPath('has_more', false);
        $thirdIds = collect($third->json('changes'))->pluck('id');
        $this->assertCount(2, $thirdIds);
        $this->assertSame($secondIds->last() + 1, $thirdIds->first());
        $this->assertSame($third->json('high_watermark'), $third->json('next_cursor'));
    }

    public function test_failed_change_insert_rolls_back_attendance_and_global_version(): void
    {
        $register = app(\App\Services\MemberRegisterStateStore::class);
        $initialRegisterVersion = $register->currentVersion();
        DB::unprepared("CREATE TRIGGER reject_attendance_change BEFORE INSERT ON attendance_changes BEGIN SELECT RAISE(ABORT, 'reject change'); END");

        $this->patchAttendance('present', 0)->assertServerError();

        DB::unprepared('DROP TRIGGER reject_attendance_change');
        $this->assertDatabaseCount('attendance_records', 0);
        $this->assertDatabaseCount('attendance_changes', 0);
        $this->assertSame($initialRegisterVersion, $register->currentVersion());
    }

    public function test_polling_and_updates_remain_protected_by_role_and_active_session(): void
    {
        $this->withSession(['vrams_access_role' => 'guest'])
            ->getJson(route('attendance.changes', ['since' => 0]))
            ->assertForbidden();

        $this->withSession(['vrams_access_role' => 'staff']);
        $this->session->update(['is_active' => false]);
        $this->getJson(route('attendance.changes', ['since' => 0]))
            ->assertOk()
            ->assertJsonPath('session_id', null)
            ->assertJsonPath('changes', []);
        $this->patchAttendance('present', 0)->assertStatus(409)->assertJsonPath('session_changed', true);
    }

    public function test_poll_reports_replaced_session_without_returning_old_session_changes(): void
    {
        $this->patchAttendance('present', 0)->assertOk();
        $this->session->update(['is_active' => false]);
        $replacement = AttendanceSession::create(['name' => 'Replacement', 'is_active' => true]);

        $this->getJson(route('attendance.changes', ['since' => 0]))
            ->assertOk()
            ->assertJsonPath('session_id', $replacement->id)
            ->assertJsonPath('changes', []);

        $this->patchAttendance('absent', 1)->assertStatus(409)->assertJsonPath('session_changed', true);
        $this->assertDatabaseMissing('attendance_records', [
            'attendance_session_id' => $replacement->id,
            'member_id' => $this->member->id,
        ]);
    }

    private function patchAttendance(string $status, int $version)
    {
        return $this->patchJson(route('attendance.update', $this->member), [
            'attendance_status' => $status,
            'version' => $version,
            'session_id' => $this->session->id,
        ]);
    }
}
