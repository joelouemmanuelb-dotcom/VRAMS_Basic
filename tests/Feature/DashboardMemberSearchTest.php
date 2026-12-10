<?php

namespace Tests\Feature;

use App\Models\AttendanceRecord;
use App\Models\AttendanceSession;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardMemberSearchTest extends TestCase
{
    use RefreshDatabase;

    private AttendanceSession $session;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withSession(['vrams_access_role' => 'admin']);
        $this->session = AttendanceSession::create(['name' => 'Search Test Session', 'is_active' => true]);

        $this->createMember('F-1001', 'Flores, Chris H.', 'MIGS', 'present');
        $this->createMember('S-1002', 'Santos, Ana María', 'Non-MIGS', 'absent');
        $this->createMember('C-1003', 'De la Cruz, Jose Ramon', 'MIGS', 'absent');
        $this->createMember('M-1004', 'van der Meer, Peter J.', 'Non-MIGS', 'present');
        $this->createMember('O-1005', "O'Neil, Mary-Kate", 'MIGS', null);
        $this->createMember('G-1006', 'Garcia-Santos, Christopher Allan', 'Non-MIGS', 'absent');
        $this->createMember('N-1007', 'Nguyen, Thu Ha', 'MIGS', 'present');
    }

    public function test_name_search_ignores_case_punctuation_spacing_and_word_order(): void
    {
        foreach ([
            'Flores, Chris H.' => 'F-1001',
            'FLORES CHRIS H' => 'F-1001',
            'Flores Chris H.' => 'F-1001',
            'Flores, Chris H' => 'F-1001',
            'flores Chris H' => 'F-1001',
            'chris  h' => 'F-1001',
            'Chris Flores' => 'F-1001',
        ] as $search => $memberId) {
            $this->assertSearchContainsOnly($search, $memberId);
        }
    }

    public function test_partial_and_approximate_name_searches_find_the_intended_member(): void
    {
        $this->assertContains('F-1001', $this->searchIds('Flo'));
        $this->assertContains('F-1001', $this->searchIds('Chr Flor'));
        $this->assertContains('F-1001', $this->searchIds('Chris'));
        $this->assertContains('F-1001', $this->searchIds('cris h'));
        $this->assertContains('S-1002', $this->searchIds('Ana Maria'));
    }

    public function test_compound_surnames_middle_names_and_initials_are_searchable(): void
    {
        $this->assertSearchContainsOnly('Cruz Jose', 'C-1003');
        $this->assertSearchContainsOnly('Ramon Jose', 'C-1003');
        $this->assertSearchContainsOnly('Meer Peter J', 'M-1004');
        $this->assertSearchContainsOnly('Neil Mary', 'O-1005');
        $this->assertContains('G-1006', $this->searchIds('Garcia Allan'));
    }

    public function test_member_id_search_keeps_case_insensitive_substring_behavior(): void
    {
        $this->assertSearchContainsOnly('f-100', 'F-1001');
    }

    public function test_search_combines_with_attendance_and_member_status_filters(): void
    {
        $this->assertSearchContainsOnly('Chris', 'F-1001', [
            'status' => 'MIGS',
            'attendance' => 'present',
        ]);
        $this->assertSearchContainsOnly('Garcia Chris', 'G-1006', [
            'status' => 'Non-MIGS',
            'attendance' => 'absent',
        ]);
        $this->assertSame([], $this->searchIds('Flores', ['attendance' => 'absent']));
        $this->assertSearchContainsOnly('Flores Chris', 'F-1001', ['card' => 'present_migs']);
    }

    public function test_search_paginates_matching_members_with_correct_totals_and_query_string(): void
    {
        for ($number = 1; $number <= 30; $number++) {
            $this->createMember(
                sprintf('R-%02d', $number),
                sprintf('Rivera, Alex Member %02d', $number),
                'Non-MIGS',
                null,
            );
        }

        $firstPage = $this->get(route('dashboard', ['search' => 'Alex Rivera']))
            ->assertOk()
            ->viewData('members');
        $this->assertSame(30, $firstPage->total());
        $this->assertSame(25, $firstPage->count());
        $this->assertSame('R-01', $firstPage->getCollection()->first()->member_id);
        $this->assertStringContainsString('search=Alex Rivera', urldecode($firstPage->url(2)));

        $secondPage = $this->get(route('dashboard', ['search' => 'Alex Rivera', 'page' => 2]))
            ->assertOk()
            ->viewData('members');
        $this->assertSame(30, $secondPage->total());
        $this->assertSame(5, $secondPage->count());
        $this->assertSame('R-30', $secondPage->getCollection()->last()->member_id);
    }

    public function test_empty_search_is_unchanged_and_short_ambiguous_terms_stay_precise(): void
    {
        $emptySearch = $this->get(route('dashboard', ['search' => '']))
            ->assertOk()
            ->viewData('members');
        $this->assertSame(7, $emptySearch->total());

        $this->assertSearchContainsOnly('h', 'F-1001');
        $this->assertSame([], $this->searchIds('a'));
    }

    /** @param array<string, string> $filters */
    private function searchIds(string $search, array $filters = []): array
    {
        $response = $this->get(route('dashboard', ['search' => $search] + $filters));
        $response->assertOk();

        return $response->viewData('members')->getCollection()->pluck('member_id')->all();
    }

    /** @param array<string, string> $filters */
    private function assertSearchContainsOnly(string $search, string $expectedMemberId, array $filters = []): void
    {
        $this->assertSame([$expectedMemberId], $this->searchIds($search, $filters));
    }

    private function createMember(string $memberId, string $name, string $status, ?string $attendanceStatus): Member
    {
        $member = Member::create([
            'record_number' => Member::count() + 1,
            'member_id' => $memberId,
            'name' => $name,
            'status' => $status,
        ]);

        AttendanceRecord::create([
            'attendance_session_id' => $this->session->id,
            'member_id' => $member->id,
            'attendance_status' => $attendanceStatus,
        ]);

        return $member;
    }
}
