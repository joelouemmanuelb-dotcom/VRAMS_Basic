<?php

namespace Tests\Feature;

use App\Models\AttendanceRecord;
use App\Models\AttendanceSession;
use App\Models\Member;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DashboardStatisticsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withSession(['vrams_access_role' => 'admin']);
    }

    public function test_dashboard_calculates_statistics_for_marked_members_in_the_active_session_with_one_aggregate_query(): void
    {
        $activeSession = AttendanceSession::create([
            'name' => 'Active Test Session',
            'is_active' => true,
        ]);
        $otherSession = AttendanceSession::create([
            'name' => 'Inactive Test Session',
            'is_active' => false,
        ]);

        $migsPresent = $this->createMember(1, 'MIGS');
        $migsAbsent = $this->createMember(2, 'MIGS');
        $migsUnmarked = $this->createMember(3, 'MIGS');
        $migsWithoutAttendance = $this->createMember(4, 'MIGS');
        $nonMigsPresent = $this->createMember(5, 'Non-MIGS');
        $nonMigsAbsent = $this->createMember(6, 'Non-MIGS');
        $nonMigsUnmarked = $this->createMember(7, 'Non-MIGS');
        $otherSessionOnly = $this->createMember(8, 'Non-MIGS');

        $this->recordAttendance($activeSession, $migsPresent, 'present');
        $this->recordAttendance($activeSession, $migsAbsent, 'absent');
        $this->recordAttendance($activeSession, $migsUnmarked, null);
        $this->recordAttendance($activeSession, $nonMigsPresent, 'present');
        $this->recordAttendance($activeSession, $nonMigsAbsent, 'absent');
        $this->recordAttendance($activeSession, $nonMigsUnmarked, null);

        $this->recordAttendance($otherSession, $migsPresent, 'absent');
        $this->recordAttendance($otherSession, $otherSessionOnly, 'present');

        $aggregateQueries = [];
        DB::listen(static function (QueryExecuted $query) use (&$aggregateQueries): void {
            $sql = strtolower($query->sql);
            if (str_contains($sql, 'count(case when')) {
                $aggregateQueries[] = $sql;
            }
        });

        $response = $this->get(route('dashboard'));

        $response->assertOk()->assertViewHas('stats', [
            'present' => 2,
            'absent' => 2,
            'present_migs' => 1,
            'absent_migs' => 1,
            'present_non_migs' => 1,
            'absent_non_migs' => 1,
        ]);

        $this->assertCount(1, $aggregateQueries);
        $this->assertSame(6, substr_count($aggregateQueries[0], 'count(case when'));
    }

    public function test_dashboard_statistics_remain_zero_without_an_active_session(): void
    {
        $inactiveSession = AttendanceSession::create([
            'name' => 'Inactive Test Session',
            'is_active' => false,
        ]);
        $member = $this->createMember(1, 'MIGS');
        $this->recordAttendance($inactiveSession, $member, 'present');

        $aggregateQueryCount = 0;
        DB::listen(static function (QueryExecuted $query) use (&$aggregateQueryCount): void {
            if (str_contains(strtolower($query->sql), 'count(case when')) {
                $aggregateQueryCount++;
            }
        });

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertViewHas('activeSession', null)
            ->assertViewHas('stats', [
                'present' => 0,
                'absent' => 0,
                'present_migs' => 0,
                'absent_migs' => 0,
                'present_non_migs' => 0,
                'absent_non_migs' => 0,
            ]);

        $this->assertSame(0, $aggregateQueryCount);
    }

    private function createMember(int $recordNumber, string $status): Member
    {
        return Member::create([
            'record_number' => $recordNumber,
            'member_id' => sprintf('TEST-%03d', $recordNumber),
            'name' => sprintf('Test Member %03d', $recordNumber),
            'status' => $status,
        ]);
    }

    private function recordAttendance(
        AttendanceSession $session,
        Member $member,
        ?string $status,
    ): void {
        AttendanceRecord::create([
            'attendance_session_id' => $session->id,
            'member_id' => $member->id,
            'attendance_status' => $status,
        ]);
    }
}
