<?php

namespace Tests\Feature;

use App\Exports\AttendanceSessionExport;
use App\Models\AttendanceRecord;
use App\Models\AttendanceSession;
use App\Models\Member;
use App\Services\MemberImportInspectionLock;
use App\Services\MemberImportPreviewStore;
use App\Services\MemberImportService;
use Carbon\Carbon;
use Database\Seeders\AttendanceSessionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\TestCase;

class VramsBasicFeatureTest extends TestCase
{
    use RefreshDatabase;

    private AttendanceSession $activeSession;

    private array $previewTokensToClean = [];

    private array $stagedTokensToClean = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->withSession(['vrams_access_role' => 'admin']);

        $this->activeSession = AttendanceSession::create([
            'name' => 'Default Attendance Session',
            'is_active' => true,
        ]);
    }

    protected function tearDown(): void
    {
        foreach (array_unique($this->previewTokensToClean) as $token) {
            app(MemberImportPreviewStore::class)->delete($token);
        }

        foreach (array_unique($this->stagedTokensToClean) as $token) {
            $stagedFile = storage_path('app/private/member-imports/'.$token.'.xlsx');
            if (is_file($stagedFile)) {
                File::delete($stagedFile);
            }
        }

        parent::tearDown();
    }

    public function test_valid_workbook_appends_one_hundred_members_and_null_attendance(): void
    {
        $rows = [[
            'No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks',
        ]];

        for ($number = 1; $number <= 100; $number++) {
            $rows[] = [
                $number,
                str_pad((string) $number, 5, '0', STR_PAD_LEFT),
                "MEMBER {$number}, TEST",
                $number % 2 ? 'MIGS' : 'Non-MIGS',
                $number % 10 === 0 ? '-' : "R{$number}",
                'Updated',
            ];
        }

        $response = $this->importWorkbook($this->makeWorkbook($rows));

        $response->assertRedirect(route('dashboard'));
        $this->assertSame(100, Member::count());
        $this->assertSame(100, AttendanceRecord::where('attendance_session_id', $this->activeSession->id)->count());
        $this->assertSame(100, AttendanceRecord::whereNull('attendance_status')->count());
        $this->assertSame('00001', Member::where('record_number', 1)->value('member_id'));
        $this->assertNull(Member::where('record_number', 10)->value('room_number'));
    }

    public function test_formula_numbers_import_members_and_skip_formula_only_blank_rows(): void
    {
        $rows = [[
            'No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks',
        ]];
        $formulas = [];

        for ($number = 1; $number <= 8; $number++) {
            $rows[] = [
                null,
                "FORMULA-{$number}",
                "Test Member {$number}",
                $number % 2 ? 'MIGS' : 'Non-MIGS',
                '',
                '',
            ];
        }

        for ($row = 2; $row <= 208; $row++) {
            $formulas["A{$row}"] = '=IF(B'.$row.'="","",ROW()-1)';
        }

        $response = $this->importWorkbook($this->makeWorkbook($rows, $formulas));

        $response->assertRedirect(route('dashboard'));
        $this->assertSame(8, Member::count());
        $this->assertSame(8, AttendanceRecord::where('attendance_session_id', $this->activeSession->id)->count());
        $this->assertSame(range(1, 8), Member::orderBy('record_number')->pluck('record_number')->all());
    }

    public function test_member_headers_are_found_on_worksheets_with_different_names(): void
    {
        foreach (['Members', 'Member Data', 'Sheet1'] as $index => $worksheetName) {
            $response = $this->importWorkbook($this->makeWorkbook([
                ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
                [$index + 1, 'SHEET-'.($index + 1), 'Surname, Given', 'MIGS', 'R1', 'Remark'],
            ], [], true, $worksheetName));

            $response->assertRedirect(route('dashboard'));
        }

        $this->assertSame(3, Member::count());
    }

    public function test_reordered_columns_map_values_and_formula_member_id_reference_correctly(): void
    {
        $response = $this->importWorkbook($this->makeWorkbook([
            ['MemberID', 'Remarks', 'No.', 'Status', 'Name', 'Room No.'],
            ['00042', 'Remark, with punctuation', null, 'Non-MIGS', 'Family, Given', '-'],
        ], [
            'C2' => '=IF(A2="","",ROW()-1)',
        ], true, 'Member Data'));

        $response->assertRedirect(route('dashboard'));
        $member = Member::where('member_id', '00042')->firstOrFail();
        $this->assertSame(1, $member->record_number);
        $this->assertSame('Family, Given', $member->name);
        $this->assertSame('Non-MIGS', $member->status);
        $this->assertNull($member->room_number);
        $this->assertSame('Remark, with punctuation', $member->remarks);
    }

    public function test_workbook_without_all_required_headers_is_rejected(): void
    {
        $response = $this->inspectWorkbook($this->makeWorkbook([
            ['No.', 'MemberID', 'Name', 'Status', 'Room No.'],
            [1, 'MISSING-1', 'Member', 'MIGS', 'R1'],
        ], [], true, 'Roster'));

        $response->assertRedirect(route('dashboard'));
        $this->assertSame([], session('member_import_discovery')['candidates']);
        $this->assertStringContainsString('No worksheet contains all six required headers', session('member_import_discovery')['message']);
        $this->assertSame(0, Member::count());
    }

    public function test_duplicate_required_headers_are_rejected(): void
    {
        $response = $this->inspectWorkbook($this->makeWorkbook([
            ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks', 'MemberID'],
            [1, 'DUPLICATE-1', 'Member', 'MIGS', 'R1', 'Remark', 'DUPLICATE-2'],
        ], [], true, 'Roster'));

        $response->assertRedirect(route('dashboard'));
        $this->assertSame([], session('member_import_discovery')['candidates']);
        $this->assertStringContainsString('duplicate required header', implode(' ', session('member_import_discovery')['worksheets'][0]['warnings']));
        $this->assertSame(0, Member::count());
    }

    public function test_required_headers_match_case_whitespace_periods_and_aliases(): void
    {
        $headerSets = [
            ['NO', 'MEMBERID', 'NAME', 'STATUS', 'ROOM NO', 'REMARKS'],
            ['no', 'memberid', 'name', 'status', 'room no', 'remarks'],
            [' no. ', 'Member   ID', ' Name ', ' Status ', ' Room   No. ', ' Remarks '],
            ['No / Record Number', 'Member ID', 'Name', 'Status', 'Room No', 'Remarks'],
            ['No. / Record Number', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
            ['Record Number', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
        ];

        foreach ($headerSets as $headers) {
            $response = $this->inspectWorkbook($this->makeWorkbook([
                $headers,
                [1, '000042', 'Member Name', 'MIGS', 'R1', 'Remark'],
            ]));

            $response->assertRedirect(route('dashboard'));
            $preview = session('member_import_preview');
            $this->assertIsArray($preview);
            $this->assertTrue($preview['can_commit']);
            $this->assertSame(1, $preview['total_records']);

            $rows = $this->storedPreviewRows($preview['token']);
            $this->assertCount(1, $rows);
            $this->assertSame('000042', $rows[0]['record']['member_id']);
            $this->assertSame('Member Name', $rows[0]['record']['name']);
        }
    }

    public function test_duplicate_headers_after_normalization_are_rejected(): void
    {
        $response = $this->inspectWorkbook($this->makeWorkbook([
            ['No.', 'no', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
            [1, 2, 'DUPLICATE-1', 'Member', 'MIGS', 'R1', 'Remark'],
        ]));

        $response->assertRedirect(route('dashboard'));
        $this->assertSame([], session('member_import_discovery')['candidates']);
        $this->assertStringContainsString(
            'duplicate required header',
            implode(' ', session('member_import_discovery')['worksheets'][0]['warnings']),
        );
    }

    public function test_normalized_headers_import_member_id_without_changing_leading_zeros(): void
    {
        $response = $this->importWorkbook($this->makeWorkbook([
            [' NO ', 'MEMBER   ID', 'name', 'STATUS', 'Room No', 'Remarks'],
            [1, '000042', 'Member Name', 'MIGS', 'R1', 'Remark'],
        ]));

        $response->assertRedirect(route('dashboard'));
        $this->assertSame('000042', Member::firstOrFail()->member_id);
    }

    public function test_duplicate_header_worksheet_does_not_block_another_valid_candidate(): void
    {
        $response = $this->importWorkbook($this->makeWorkbookWithSheets([
            'Invalid Headers' => [
                ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks', 'MemberID'],
                [1, 'BAD-1', 'Bad Row', 'MIGS', null, null, 'BAD-2'],
            ],
            'Valid Register' => [
                ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
                [2, 'GOOD-1', 'Valid Row', 'Non-MIGS', null, null],
            ],
        ]));

        $response->assertRedirect(route('dashboard'));
        $this->assertSame(1, Member::count());
        $this->assertSame(1, Member::where('member_id', 'GOOD-1')->count());
        $this->assertSame(0, Member::where('member_id', 'BAD-1')->count());
    }

    public function test_multiple_matching_worksheets_are_shown_for_user_selection(): void
    {
        $response = $this->inspectWorkbook($this->makeWorkbookWithSheets([
            'Roster A' => [
                ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
                [1, 'FROM-A', 'First Candidate', 'MIGS', 'R1', 'Remark A'],
            ],
            'Roster B' => [
                ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
                [2, 'FROM-B', 'Chosen Candidate', 'Non-MIGS', 'R2', 'Remark B'],
            ],
        ]));

        $response->assertRedirect(route('dashboard'));
        $this->assertCount(2, session('member_import_discovery')['candidates']);
        $this->assertSame(1, session('member_import_discovery')['candidates'][0]['estimated_records']);
        $selectionView = $this->get(route('dashboard'));
        $selectionView->assertOk()->assertSee('Roster A')->assertSee('Roster B');
        $selectionView->assertDontSee('name="candidate" value="0" checked');
        $this->assertSame(0, Member::count());

        $response = $this->post(route('imports.worksheets.select'), ['candidate' => 1]);
        $response->assertRedirect(route('dashboard'));
        $this->assertSame('Roster B', session('member_import_preview')['worksheet_name']);

        $preview = session('member_import_preview');
        $response = $this->post(route('imports.append'), ['token' => $preview['token']]);
        $response->assertRedirect(route('dashboard'));
        $this->assertSame(1, Member::count());
        $this->assertSame(1, Member::where('member_id', 'FROM-B')->count());
        $this->assertSame(0, Member::where('member_id', 'FROM-A')->count());
    }

    public function test_notes_sheet_is_ignored_when_another_sheet_matches(): void
    {
        $response = $this->importWorkbook($this->makeWorkbookWithSheets([
            'Notes' => [
                ['Instructions'],
                ['Only the worksheet with the required headers is imported.'],
            ],
            'Member Register' => [
                ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
                [1, 'REGISTER-1', 'Member', 'MIGS', 'R1', 'Remark'],
            ],
        ]));

        $response->assertRedirect(route('dashboard'));
        $this->assertSame(1, Member::count());
        $this->assertSame(1, Member::where('member_id', 'REGISTER-1')->count());
    }

    public function test_headers_on_later_row_preserve_excel_row_numbers_and_column_mapping(): void
    {
        $response = $this->importWorkbook($this->makeWorkbook([
            ['title'],
            ['notes'],
            [''],
            [''],
            [''],
            [''],
            ['MemberID', 'Remarks', 'No.', 'Status', 'Name', 'Room No.', 'Other'],
            ['00087', 'Comma, retained', 1, 'MIGS', 'Family, Given', '-', 'ignored'],
        ], [], true, 'Cooperative Register'));

        $response->assertRedirect(route('dashboard'));
        $member = Member::where('member_id', '00087')->firstOrFail();
        $this->assertSame(1, $member->record_number);
        $this->assertSame('Family, Given', $member->name);
        $this->assertNull($member->room_number);
        $this->assertSame('Comma, retained', $member->remarks);
    }

    public function test_later_header_row_displays_original_excel_row_for_invalid_record(): void
    {
        $response = $this->inspectWorkbook($this->makeWorkbook([
            ['title'],
            ['notes'],
            [''],
            [''],
            [''],
            [''],
            ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
            [1, '', 'Incomplete', 'MIGS', null, null],
        ], [], true, 'Roster'));

        $response->assertRedirect(route('dashboard'));
        $preview = session('member_import_preview');
        $this->assertSame(7, $preview['header_row']);
        $rows = $this->storedPreviewRows($preview['token']);
        $this->assertSame(8, $rows[0]['excel_row']);
        $this->assertContains('Row 8: MemberID is required.', $rows[0]['issues']);
        $this->assertSame(0, Member::count());
    }

    public function test_formula_number_with_moved_columns_and_later_header_is_supported(): void
    {
        $formulas = [
            'C8' => '=IF(A8="","",ROW()-1)',
        ];

        $response = $this->importWorkbook($this->makeWorkbook([
            ['title'],
            [''],
            [''],
            [''],
            [''],
            [''],
            ['MemberID', 'Remarks', 'No.', 'Status', 'Name', 'Room No.'],
            ['FORMULA-7', 'Note', null, 'MIGS', 'Test Member', null],
        ], $formulas, true, 'Register'));

        $response->assertRedirect(route('dashboard'));
        $member = Member::where('member_id', 'FORMULA-7')->firstOrFail();
        $this->assertSame(7, $member->record_number);
    }

    public function test_single_matching_worksheet_is_previewed_automatically_without_writes(): void
    {
        $response = $this->inspectWorkbook($this->makeWorkbookWithSheets([
            'Notes' => [['Instructions']],
            'Cooperative List' => [
                ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
                [1, 'AUTO-1', 'Auto Preview', 'MIGS', null, null],
            ],
        ]));

        $response->assertRedirect(route('dashboard'));
        $preview = session('member_import_preview');
        $this->assertSame('Cooperative List', $preview['worksheet_name']);
        $this->assertSame(2500, $preview['chunk_size']);
        $this->assertTrue($preview['can_commit']);
        $this->assertSame(0, Member::count());
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_append_preview_supports_search_pagination_and_all_ten_thousand_records(): void
    {
        $rows = [['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks']];
        for ($number = 1; $number <= 10000; $number++) {
            $rows[] = [
                $number,
                sprintf('CAP-%05d', $number),
                "Capacity Member {$number}",
                $number % 2 === 0 ? 'Non-MIGS' : 'MIGS',
                null,
                null,
            ];
        }

        $response = $this->inspectWorkbook($this->makeWorkbook($rows));
        $response->assertRedirect(route('dashboard'));
        $preview = session('member_import_preview');
        $this->assertSame(10000, $preview['total_records']);
        $this->assertArrayNotHasKey('rows', $preview);
        $this->assertSame(0, Member::count());

        $lastPage = $this->get(route('dashboard', ['preview_page' => 200]));
        $lastPage->assertOk()->assertSee('CAP-10000');
        $this->assertSame(200, $lastPage->viewData('previewRows')->currentPage());
        $this->assertSame(50, $lastPage->viewData('previewRows')->count());

        $this->post(route('imports.preview.search'), ['search' => 'CAP-10000'])
            ->assertRedirect(route('dashboard'));
        $search = $this->get(route('dashboard'));
        $search->assertOk()->assertSee('CAP-10000')->assertDontSee('CAP-09999');
        $this->assertSame(1, $search->viewData('previewRows')->total());

        $committed = $this->post(route('imports.append'), ['token' => $preview['token']]);
        $committed->assertRedirect(route('dashboard'));
        $this->assertSame(10000, Member::count());
        $this->assertSame(10000, AttendanceRecord::where('attendance_session_id', $this->activeSession->id)->count());
        $this->assertFileDoesNotExist(storage_path('app/private/member-imports/'.$preview['token'].'.jsonl'));
    }

    public function test_blank_formula_rows_do_not_hide_incomplete_records_or_shift_error_rows(): void
    {
        $formulas = [];
        for ($row = 2; $row <= 4; $row++) {
            $formulas["E{$row}"] = '=IF(A'.$row.'="","",ROW()-1)';
        }

        $response = $this->inspectWorkbook($this->makeWorkbook([
            ['MemberID', 'Name', 'Status', 'Remarks', 'No.', 'Room No.'],
            [null, null, null, null, null, null],
            [null, null, null, null, null, null],
            [null, 'Incomplete record', 'MIGS', null, null, null],
        ], $formulas, true, 'Roster'));

        $response->assertRedirect(route('dashboard'));
        $errors = $this->storedPreviewRows(session('member_import_preview')['token'])[0]['issues'];
        $this->assertContains('Row 4: No. must be a positive integer.', $errors);
        $this->assertContains('Row 4: MemberID is required.', $errors);
        $this->assertSame(0, Member::count());
    }

    public function test_formula_calculation_failure_is_rejected_before_import(): void
    {
        $file = $this->makeWorkbook([
            ['MemberID', 'Remarks', 'No.', 'Status', 'Name', 'Room No.'],
            [null, null, null, 'MIGS', 'Formula error test', null],
        ], [
            'A2' => '=UNKNOWN_FUNCTION(1)',
            'C2' => '=IF(A2="","",ROW()-1)',
        ], false, 'Roster');
        $this->setCachedFormulaValue($file, 'C2', '1');

        $workbook = IOFactory::createReader('Xlsx')->load($file->getRealPath());
        $this->assertSame(1, $workbook->getSheetByName('Roster')->getCell('C2')->getOldCalculatedValue());
        $workbook->disconnectWorksheets();

        $response = $this->inspectWorkbook($file);

        $response->assertSessionHasErrors('file');
        $this->assertContains(
            'The formula in No. at row 2 could not be calculated.',
            session('errors')->getBag('default')->get('file'),
        );
        $this->assertSame(0, Member::count());
    }

    public function test_positive_whole_number_floats_are_accepted(): void
    {
        $file = $this->makeWorkbook([
            ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
            [1.0, 'FLOAT-1', 'Float Member One', 'MIGS', null, null],
            [2.0, 'FLOAT-2', 'Float Member Two', 'Non-MIGS', null, null],
        ]);
        $workbook = IOFactory::createReader('Xlsx')->load($file->getRealPath());
        $this->assertIsFloat($workbook->getSheetByName('Members')->getCell('A2')->getValue());
        $workbook->disconnectWorksheets();

        $response = $this->importWorkbook($file);

        $response->assertRedirect(route('dashboard'));
        $this->assertSame(2, Member::count());
    }

    public function test_non_whole_number_no_values_are_rejected(): void
    {
        $response = $this->inspectWorkbook($this->makeWorkbook([
            ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
            [1.5, 'DECIMAL-1', 'Decimal Member', 'MIGS', null, null],
        ]));

        $response->assertRedirect(route('dashboard'));
        $this->assertSame(1, session('member_import_preview')['invalid_records']);
        $this->assertSame(0, Member::count());
    }

    public function test_append_skips_all_conflicting_duplicate_ids_inside_the_workbook(): void
    {
        $response = $this->inspectWorkbook($this->makeWorkbook([
            ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
            [1, 'A001', 'One', 'MIGS', 'R1.1', 'Updated'],
            [2, 'A001', 'Two', 'Non-MIGS', '-', 'Updated'],
        ]));

        $response->assertRedirect(route('dashboard'));
        $preview = session('member_import_preview');
        $this->assertSame(2, $preview['invalid_records']);
        $this->assertSame(1, count($preview['duplicate_member_ids']));

        $this->post(route('imports.append'), ['token' => $preview['token']])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('append_summary', [
                'new_members_added' => 0,
                'identical_records_skipped' => 0,
                'changed_duplicates_skipped' => 0,
                'invalid_records_skipped' => 0,
                'worksheet_duplicates_skipped' => 2,
            ]);
        $this->assertSame(0, Member::count());
        $this->assertFileDoesNotExist(storage_path('app/private/member-imports/'.$preview['token'].'.jsonl'));
    }

    public function test_chunked_preview_marks_duplicate_ids_across_chunks_and_preserves_excel_rows(): void
    {
        config(['member_import.chunk_size' => 2]);
        $file = $this->makeWorkbook([
            ['title'],
            ['notes'],
            [''],
            [''],
            [''],
            [''],
            ['MemberID', 'Remarks', 'No.', 'Status', 'Name', 'Room No.'],
            ['CROSS-1', 'first', 1, 'MIGS', 'First', null],
            ['UNIQUE-1', 'other chunk', 2, 'Non-MIGS', 'Second', null],
            ['CROSS-1', 'duplicate', 3, 'MIGS', 'Third', null],
            ['INVALID-1', 'invalid', 4, 'Invalid', 'Fourth', null],
        ], [], true, 'Selected Register');
        $service = app(MemberImportService::class);
        $candidate = $service->discoverWorksheets($file)['candidates'][0];

        $preview = $service->previewWorksheet($file, $candidate, 'replace');
        $this->previewTokensToClean[] = $preview['token'];
        $rows = $this->storedPreviewRows($preview['token']);

        $this->assertSame(2, $preview['chunk_count']);
        $this->assertSame([8, 9, 10, 11], array_column($rows, 'excel_row'));
        $this->assertContains("Row 8: Duplicate MemberID 'CROSS-1' within the workbook.", $rows[0]['issues']);
        $this->assertContains("Row 10: Duplicate MemberID 'CROSS-1' within the workbook.", $rows[2]['issues']);
        $this->assertContains('Row 11: Status must be MIGS or Non-MIGS.', $rows[3]['issues']);
        $this->assertSame(3, $preview['invalid_records']);
        $this->assertSame(2, $preview['duplicate_records']);
    }

    public function test_preview_finalization_leaves_unique_and_blank_member_ids_unchanged(): void
    {
        $token = (string) Str::uuid();
        $this->previewTokensToClean[] = $token;
        $writer = app(MemberImportPreviewStore::class)->begin($token);
        $writer->appendRows([
            $this->previewWriterRow(7, 'UNIQUE-1'),
            $this->previewWriterRow(8, '', ['Row 8: MemberID is required.']),
            $this->previewWriterRow(9, 'UNIQUE-2'),
        ]);

        $preview = $writer->finalize([], []);
        $rows = $this->storedPreviewRows($token);

        $this->assertSame(0, $preview['duplicate_member_id_count']);
        $this->assertSame(0, $preview['duplicate_records']);
        $this->assertSame(3, $preview['total_records']);
        $this->assertSame(2, $preview['valid_records']);
        $this->assertSame([7, 8, 9], array_column($rows, 'excel_row'));
        $this->assertSame([], $rows[0]['issues']);
        $this->assertSame(['Row 8: MemberID is required.'], $rows[1]['issues']);
        $this->assertSame([], $rows[2]['issues']);
    }

    public function test_preview_finalization_marks_every_occurrence_of_multiple_duplicates(): void
    {
        $token = (string) Str::uuid();
        $this->previewTokensToClean[] = $token;
        $writer = app(MemberImportPreviewStore::class)->begin($token);
        $writer->appendRows([
            $this->previewWriterRow(12, 'REPEATED-1'),
            $this->previewWriterRow(14, 'UNIQUE-1', ['Row 14: Name is required.']),
            $this->previewWriterRow(18, 'REPEATED-1'),
            $this->previewWriterRow(23, 'REPEATED-1'),
            $this->previewWriterRow(29, 'REPEATED-2'),
            $this->previewWriterRow(31, 'REPEATED-2'),
        ]);

        $preview = $writer->finalize([], []);
        $rows = $this->storedPreviewRows($token);

        $this->assertSame(2, $preview['duplicate_member_id_count']);
        $this->assertSame(5, $preview['duplicate_records']);
        $this->assertSame([12, 14, 18, 23, 29, 31], array_column($rows, 'excel_row'));
        $this->assertSame(
            ["Row 12: Duplicate MemberID 'REPEATED-1' within the workbook."],
            $rows[0]['issues'],
        );
        $this->assertSame(['Row 14: Name is required.'], $rows[1]['issues']);
        $this->assertSame(
            ["Row 18: Duplicate MemberID 'REPEATED-1' within the workbook."],
            $rows[2]['issues'],
        );
        $this->assertSame(
            ["Row 23: Duplicate MemberID 'REPEATED-1' within the workbook."],
            $rows[3]['issues'],
        );
        $this->assertSame(
            ["Row 29: Duplicate MemberID 'REPEATED-2' within the workbook."],
            $rows[4]['issues'],
        );
        $this->assertSame(
            ["Row 31: Duplicate MemberID 'REPEATED-2' within the workbook."],
            $rows[5]['issues'],
        );
    }

    public function test_large_preview_finalization_streams_duplicate_flags_with_bounded_memory(): void
    {
        $token = (string) Str::uuid();
        $this->previewTokensToClean[] = $token;
        $writer = app(MemberImportPreviewStore::class)->begin($token);
        $batch = [];

        for ($row = 1; $row <= 12000; $row++) {
            $batch[] = $this->previewWriterRow($row + 6, 'MEMBER-'.$row);
            if (count($batch) === 250) {
                $writer->appendRows($batch);
                $batch = [];
            }
        }
        if ($batch !== []) {
            $writer->appendRows($batch);
        }

        $baselineMemory = memory_get_usage(false);
        memory_reset_peak_usage();
        $preview = $writer->finalize([], []);
        $peakMemoryIncrease = memory_get_peak_usage(false) - $baselineMemory;

        $this->assertLessThan(4 * 1024 * 1024, $peakMemoryIncrease);
        $this->assertSame(12000, $preview['total_records']);
        $this->assertSame(12000, $preview['valid_records']);
        $this->assertSame(0, $preview['duplicate_records']);
        $this->assertNotEmpty($preview['hash']);
    }

    public function test_replace_preview_does_not_reject_member_ids_already_in_database(): void
    {
        Member::create([
            'record_number' => 1,
            'member_id' => 'EXISTING-1',
            'name' => 'Existing',
            'status' => 'MIGS',
            'room_number' => null,
            'remarks' => null,
        ]);

        $file = $this->makeWorkbook([
            ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
            [2, 'EXISTING-1', 'Replacement', 'MIGS', null, null],
        ]);
        $service = app(MemberImportService::class);
        $candidate = $service->discoverWorksheets($file)['candidates'][0];
        $preview = $service->previewWorksheet($file, $candidate, 'replace', 1);
        $this->previewTokensToClean[] = $preview['token'];

        $this->assertTrue($preview['can_commit']);
        $this->assertSame(0, $preview['invalid_records']);
    }

    public function test_unsupported_formula_fails_and_cleans_incomplete_preview_files(): void
    {
        $directory = storage_path('app/private/member-imports');
        $before = array_map(
            static fn (\SplFileInfo $file): string => $file->getFilename(),
            File::files($directory),
        );
        $response = $this->inspectWorkbook($this->makeWorkbook([
            ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
            [null, 'FORMULA-1', 'Formula row', 'MIGS', null, null],
        ], [
            'A2' => '=SUM(1,2)',
        ]));

        $response->assertSessionHasErrors('file');
        $this->assertContains(
            'The formula in No. at row 2 is not supported.',
            session('errors')->getBag('default')->get('file'),
        );
        $after = array_map(
            static fn (\SplFileInfo $file): string => $file->getFilename(),
            File::files($directory),
        );
        $this->assertSame($before, $after);
    }

    public function test_incomplete_jsonl_preview_is_unavailable_and_cleanup_removes_sqlite_artifacts(): void
    {
        $token = (string) Str::uuid();
        $this->previewTokensToClean[] = $token;
        $store = app(MemberImportPreviewStore::class);
        $writer = $store->begin($token);
        $writer->appendRows([[
            'excel_row' => 2,
            'record_number' => '1',
            'member_id' => 'INCOMPLETE-1',
            'name' => 'Incomplete',
            'status' => 'MIGS',
            'room_number' => null,
            'remarks' => null,
            'issues' => [],
            'record' => [
                'record_number' => 1,
                'member_id' => 'INCOMPLETE-1',
                'name' => 'Incomplete',
                'status' => 'MIGS',
                'room_number' => null,
                'remarks' => null,
            ],
        ]]);

        $this->assertNull($store->hash($token));
        $this->assertFalse($store->page($token, '', 1, 50)['available']);

        $writer->cleanup();
        $base = storage_path('app/private/member-imports/'.$token);
        foreach ([
            '.jsonl',
            '.jsonl.partial',
            '.jsonl.finalizing',
            '.sqlite',
            '.sqlite-journal',
            '.sqlite-wal',
            '.sqlite-shm',
        ] as $suffix) {
            $this->assertFileDoesNotExist($base.$suffix);
        }
    }

    public function test_append_validated_skips_existing_records_and_preserves_attendance(): void
    {
        $changed = Member::create([
            'record_number' => 1,
            'member_id' => 'A001',
            'name' => 'Existing',
            'status' => 'MIGS',
            'room_number' => null,
            'remarks' => null,
        ]);
        $identical = Member::create([
            'record_number' => 3,
            'member_id' => 'A-IDENTICAL',
            'name' => 'Identical',
            'status' => 'Non-MIGS',
            'room_number' => 'R3',
            'remarks' => 'Keep',
        ]);
        $otherSession = AttendanceSession::create([
            'name' => 'Previous Session',
            'is_active' => false,
        ]);
        AttendanceRecord::create([
            'attendance_session_id' => $this->activeSession->id,
            'member_id' => $changed->id,
            'attendance_status' => 'present',
        ]);
        AttendanceRecord::create([
            'attendance_session_id' => $otherSession->id,
            'member_id' => $changed->id,
            'attendance_status' => 'absent',
        ]);
        AttendanceRecord::create([
            'attendance_session_id' => $this->activeSession->id,
            'member_id' => $identical->id,
            'attendance_status' => 'absent',
        ]);

        $response = $this->inspectWorkbook($this->makeWorkbook([
            ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
            [2, 'A001', 'Duplicate', 'MIGS', 'R2', 'Updated'],
            [3, '0002', 'Valid', 'Non-MIGS', '', 'Below 1K'],
            [3, 'A-IDENTICAL', 'Identical', 'Non-MIGS', 'R3', 'Keep'],
        ]));

        $response->assertRedirect(route('dashboard'));
        $preview = session('member_import_preview');
        $this->assertSame(0, $preview['invalid_records']);
        $this->assertSame(1, $preview['changed_existing_count']);
        $this->get(route('dashboard'))
            ->assertOk()
            ->assertSee('id="append-validated-confirmation"', false)
            ->assertSee('Changed existing records will be skipped and remain available in Duplicate Review.')
            ->assertDontSee('data-confirm-append disabled', false);
        $returningMemberQueries = 0;
        DB::listen(static function ($query) use (&$returningMemberQueries): void {
            $sql = strtolower(ltrim($query->sql));
            if (str_contains($sql, 'insert into "members"')
                && str_contains($sql, 'returning "id", "member_id"')) {
                $returningMemberQueries++;
            }
        });
        $this->post(route('imports.append'), ['token' => $preview['token']])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('append_summary', [
                'new_members_added' => 1,
                'identical_records_skipped' => 1,
                'changed_duplicates_skipped' => 1,
                'invalid_records_skipped' => 0,
                'worksheet_duplicates_skipped' => 0,
            ]);
        $this->assertSame(1, $returningMemberQueries);

        $changed->refresh();
        $identical->refresh();
        $this->assertSame('Existing', $changed->name);
        $this->assertSame('MIGS', $changed->status);
        $this->assertNull($changed->room_number);
        $this->assertSame('Keep', $identical->remarks);
        $this->assertSame(3, Member::count());
        $this->assertSame(4, AttendanceRecord::count());
        $this->assertSame('present', AttendanceRecord::where('member_id', $changed->id)
            ->where('attendance_session_id', $this->activeSession->id)
            ->value('attendance_status'));
        $newMember = Member::where('member_id', '0002')->firstOrFail();
        $this->assertSame('0002', $newMember->member_id);
        $this->assertNull(AttendanceRecord::where('member_id', $newMember->id)
            ->where('attendance_session_id', $this->activeSession->id)
            ->value('attendance_status'));
        $this->assertTrue(session('member_import_preview.append_validated_completed'));
        $this->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Append result summary')
            ->assertSee('Conflicting worksheet duplicates skipped')
            ->assertSee('Continue Duplicate Review');
        $reviewPreview = session('member_import_preview');
        $this->get(route('imports.duplicates'))->assertOk();
        $this->post(route('imports.duplicates.resolve'), [
            'token' => $preview['token'],
            'member_id' => 'A001',
            'decision' => 'incoming',
            'index' => 0,
        ])->assertRedirect(route('dashboard'));
        $this->assertSame($reviewPreview, session('member_import_preview'));
        $this->assertSame(['A001' => 'incoming'], session('member_import_duplicate_decisions'));
        $changed->refresh();
        $this->assertSame('Duplicate', $changed->name);
        $this->assertSame('R2', $changed->room_number);
        $this->assertSame('Updated', $changed->remarks);
        $this->assertSame(2, $changed->record_number);
        $this->assertSame(2, AttendanceRecord::where('member_id', $changed->id)->count());
        $this->assertSame('present', AttendanceRecord::where('member_id', $changed->id)
            ->where('attendance_session_id', $this->activeSession->id)
            ->value('attendance_status'));

        $this->post(route('imports.append'), ['token' => $preview['token']])
            ->assertSessionHasErrors('token');
        $this->assertSame(3, Member::count());
    }

    public function test_final_duplicate_review_returns_to_preview_without_importing(): void
    {
        $first = Member::create([
            'record_number' => 1,
            'member_id' => 'REVIEW-ONE',
            'name' => 'Existing One',
            'status' => 'MIGS',
            'room_number' => null,
            'remarks' => null,
        ]);
        $second = Member::create([
            'record_number' => 2,
            'member_id' => 'REVIEW-TWO',
            'name' => 'Existing Two',
            'status' => 'MIGS',
            'room_number' => null,
            'remarks' => null,
        ]);

        $this->inspectWorkbook($this->makeWorkbook([
            ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
            [11, 'REVIEW-ONE', 'Incoming One', 'MIGS', null, null],
            [12, 'REVIEW-TWO', 'Incoming Two', 'MIGS', null, null],
        ]))->assertRedirect(route('dashboard'));
        $preview = session('member_import_preview');
        $this->assertSame(2, $preview['changed_existing_count']);
        $this->get(route('imports.duplicates'))->assertOk();

        $this->post(route('imports.duplicates.resolve'), [
            'token' => $preview['token'],
            'member_id' => 'REVIEW-ONE',
            'decision' => 'existing',
            'index' => 0,
        ])->assertRedirect(route('imports.duplicates', ['index' => 1]));
        $this->get(route('imports.duplicates', ['index' => 1]))
            ->assertOk()
            ->assertSee('1 of 2 unresolved duplicates resolved');

        $this->post(route('imports.duplicates.resolve'), [
            'token' => $preview['token'],
            'member_id' => 'REVIEW-TWO',
            'decision' => 'existing',
            'index' => 1,
        ])->assertRedirect(route('dashboard'));

        $this->assertSame($preview, session('member_import_preview'));
        $this->assertSame([
            'REVIEW-ONE' => 'existing',
            'REVIEW-TWO' => 'existing',
        ], session('member_import_duplicate_decisions'));
        $this->assertSame(2, Member::count());
        $this->assertSame('Existing One', $first->fresh()->name);
        $this->assertSame('Existing Two', $second->fresh()->name);
        $this->get(route('imports.duplicates'))->assertRedirect(route('dashboard'));
        $this->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Append All')
            ->assertSee('Append validated records');
        $this->assertSame(2, Member::count());
    }

    public function test_duplicate_review_returns_to_preview_when_there_are_no_changed_records(): void
    {
        $this->inspectWorkbook($this->makeWorkbook([
            ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
            [1, 'NEW-MEMBER', 'New Member', 'MIGS', null, null],
        ]))->assertRedirect(route('dashboard'));
        $preview = session('member_import_preview');

        $this->get(route('imports.duplicates'))->assertRedirect(route('dashboard'));
        $this->assertSame($preview, session('member_import_preview'));
        $this->assertSame(0, Member::count());
    }

    public function test_duplicate_decision_does_not_overwrite_a_member_changed_after_preview(): void
    {
        $member = Member::create([
            'record_number' => 1,
            'member_id' => 'STALE-DUPLICATE',
            'name' => 'Snapshot Name',
            'status' => 'MIGS',
            'room_number' => 'R1',
            'remarks' => 'Snapshot remarks',
        ]);
        $memberId = $member->id;
        $attendance = AttendanceRecord::create([
            'attendance_session_id' => $this->activeSession->id,
            'member_id' => $member->id,
            'attendance_status' => 'present',
        ]);

        $this->inspectWorkbook($this->makeWorkbook([
            ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
            [2, 'STALE-DUPLICATE', 'Incoming Name', 'Non-MIGS', 'R2', 'Incoming remarks'],
        ]))->assertRedirect(route('dashboard'));
        $preview = session('member_import_preview');

        $member->update([
            'name' => 'Newer database edit',
            'status' => 'Non-MIGS',
            'room_number' => 'R3',
            'remarks' => 'Newer remarks',
        ]);

        $form = [
            'token' => $preview['token'],
            'member_id' => 'STALE-DUPLICATE',
            'decision' => 'incoming',
            'index' => 0,
        ];
        $this->post(route('imports.duplicates.resolve'), $form)
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('import_recovery_message', 'The member changed after this preview was generated. Upload the workbook again to review the latest record.');

        $member->refresh();
        $this->assertSame($memberId, $member->id);
        $this->assertSame('Newer database edit', $member->name);
        $this->assertSame('R3', $member->room_number);
        $this->assertSame('Newer remarks', $member->remarks);
        $this->assertSame($memberId, $attendance->fresh()->member_id);
        $this->assertSame('present', $attendance->fresh()->attendance_status);
        $this->assertNull(session('member_import_preview'));

        $this->post(route('imports.duplicates.resolve'), $form)
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('import_preview_expired', true);
        $this->assertSame('Newer database edit', $member->fresh()->name);
    }

    public function test_duplicate_decision_replay_cannot_overwrite_a_newer_edit(): void
    {
        $member = Member::create([
            'record_number' => 1,
            'member_id' => 'DUPLICATE-REPLAY',
            'name' => 'Snapshot Name',
            'status' => 'MIGS',
            'room_number' => null,
            'remarks' => null,
        ]);
        $memberId = $member->id;
        $attendance = AttendanceRecord::create([
            'attendance_session_id' => $this->activeSession->id,
            'member_id' => $member->id,
            'attendance_status' => 'absent',
        ]);
        $this->inspectWorkbook($this->makeWorkbook([
            ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
            [2, 'DUPLICATE-REPLAY', 'Incoming Name', 'Non-MIGS', 'R2', 'Incoming remarks'],
        ]))->assertRedirect(route('dashboard'));
        $preview = session('member_import_preview');
        $form = [
            'token' => $preview['token'],
            'member_id' => 'DUPLICATE-REPLAY',
            'decision' => 'incoming',
            'index' => 0,
        ];

        $this->post(route('imports.duplicates.resolve'), $form)->assertRedirect(route('dashboard'));
        $this->assertSame('Incoming Name', $member->fresh()->name);

        $member->update([
            'name' => 'Newer database edit',
            'remarks' => 'Keep this edit',
        ]);
        session()->forget('member_import_duplicate_decisions');

        $this->post(route('imports.duplicates.resolve'), $form)
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('import_recovery_message', 'This duplicate decision was already recorded. No change was applied from this submission.');

        $member->refresh();
        $this->assertSame($memberId, $member->id);
        $this->assertSame('Newer database edit', $member->name);
        $this->assertSame('Keep this edit', $member->remarks);
        $this->assertSame($memberId, $attendance->fresh()->member_id);
        $this->assertSame('absent', $attendance->fresh()->attendance_status);
        $this->assertSame(1, DB::table('member_import_operations')
            ->where('preview_token', $preview['token'])
            ->where('operation', 'duplicate')
            ->count());
    }

    public function test_failed_duplicate_update_rolls_back_its_decision_marker_and_can_retry(): void
    {
        $member = Member::create([
            'record_number' => 1,
            'member_id' => 'DUPLICATE-RETRY',
            'name' => 'Snapshot Name',
            'status' => 'MIGS',
            'room_number' => null,
            'remarks' => null,
        ]);
        $memberId = $member->id;
        $attendance = AttendanceRecord::create([
            'attendance_session_id' => $this->activeSession->id,
            'member_id' => $member->id,
            'attendance_status' => 'present',
        ]);
        $this->inspectWorkbook($this->makeWorkbook([
            ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
            [2, 'DUPLICATE-RETRY', 'Incoming Name', 'Non-MIGS', 'R2', 'Incoming remarks'],
        ]))->assertRedirect(route('dashboard'));
        $preview = session('member_import_preview');
        $form = [
            'token' => $preview['token'],
            'member_id' => 'DUPLICATE-RETRY',
            'decision' => 'incoming',
            'index' => 0,
        ];

        DB::statement(<<<'SQL'
            CREATE TRIGGER fail_duplicate_member_update
            BEFORE UPDATE ON members
            WHEN OLD.member_id = 'DUPLICATE-RETRY'
            BEGIN
                SELECT RAISE(ABORT, 'simulated duplicate update failure');
            END
            SQL);

        $this->post(route('imports.duplicates.resolve'), $form)
            ->assertRedirect(route('dashboard'))
            ->assertSessionHasErrors('file');
        $this->assertSame('Snapshot Name', $member->fresh()->name);
        $this->assertSame(0, DB::table('member_import_operations')
            ->where('preview_token', $preview['token'])
            ->where('operation', 'duplicate')
            ->count());

        DB::statement('DROP TRIGGER fail_duplicate_member_update');
        $this->post(route('imports.duplicates.resolve'), $form)->assertRedirect(route('dashboard'));
        $member->refresh();
        $this->assertSame('Incoming Name', $member->name);
        $this->assertSame('R2', $member->room_number);
        $this->assertSame($memberId, $member->id);
        $this->assertSame($memberId, $attendance->fresh()->member_id);
        $this->assertSame('present', $attendance->fresh()->attendance_status);
        $this->assertSame(1, DB::table('member_import_operations')
            ->where('preview_token', $preview['token'])
            ->where('operation', 'duplicate')
            ->count());
    }

    public function test_append_validated_skips_invalid_and_workbook_duplicate_rows(): void
    {
        $this->inspectWorkbook($this->makeWorkbook([
            ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
            [1, 'REPEAT-WORKBOOK', 'First', 'MIGS', null, null],
            [2, 'REPEAT-WORKBOOK', 'Second', 'MIGS', null, null],
            [3, 'INVALID-ROW', '', 'MIGS', null, null],
            [4, 'VALID-NEW', 'Valid New', 'MIGS', null, null],
        ]))->assertRedirect(route('dashboard'));
        $preview = session('member_import_preview');

        $this->post(route('imports.append'), ['token' => $preview['token']])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('append_summary', [
                'new_members_added' => 1,
                'identical_records_skipped' => 0,
                'changed_duplicates_skipped' => 0,
                'invalid_records_skipped' => 1,
                'worksheet_duplicates_skipped' => 2,
            ]);

        $this->assertSame(1, Member::count());
        $this->assertSame(0, Member::where('member_id', 'REPEAT-WORKBOOK')->count());
        $this->assertSame(0, Member::where('member_id', 'INVALID-ROW')->count());
        $this->assertSame(1, AttendanceRecord::count());
        $this->assertNull(AttendanceRecord::first()->attendance_status);
    }

    public function test_append_all_updates_existing_member_in_place_and_preserves_attendance(): void
    {
        config(['member_import.commit_batch_size' => 2]);
        $otherSession = AttendanceSession::create([
            'name' => 'Previous Session',
            'is_active' => false,
        ]);
        $existingMembers = [];
        for ($number = 1; $number <= 5; $number++) {
            $member = Member::create([
                'record_number' => $number,
                'member_id' => "SMART-{$number}",
                'name' => "Old Name {$number}",
                'status' => 'MIGS',
                'room_number' => "Old Room {$number}",
                'remarks' => "Old Remarks {$number}",
            ]);
            $existingMembers[] = $member;
            AttendanceRecord::create([
                'attendance_session_id' => $this->activeSession->id,
                'member_id' => $member->id,
                'attendance_status' => $number % 2 === 0 ? 'absent' : 'present',
            ]);
            AttendanceRecord::create([
                'attendance_session_id' => $otherSession->id,
                'member_id' => $member->id,
                'attendance_status' => 'absent',
            ]);
        }
        $existingIds = array_map(static fn (Member $member): int => $member->id, $existingMembers);
        $identical = Member::create([
            'record_number' => 10,
            'member_id' => 'SMART-IDENTICAL',
            'name' => 'Unchanged',
            'status' => 'Non-MIGS',
            'room_number' => 'R10',
            'remarks' => 'Keep',
        ]);
        $identicalUpdatedAt = $identical->updated_at->toDateTimeString();
        AttendanceRecord::create([
            'attendance_session_id' => $this->activeSession->id,
            'member_id' => $identical->id,
            'attendance_status' => 'absent',
        ]);

        $rows = [['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks']];
        foreach ($existingMembers as $index => $member) {
            $rows[] = [
                101 + $index,
                $member->member_id,
                "New Name {$index}",
                'Non-MIGS',
                "New Room {$index}",
                "New Remarks {$index}",
            ];
        }
        $rows[] = [10, 'SMART-IDENTICAL', 'Unchanged', 'Non-MIGS', 'R10', 'Keep'];
        $rows[] = [11, '0009', 'New Member', 'MIGS', null, null];
        $this->inspectWorkbook($this->makeWorkbook($rows))->assertRedirect(route('dashboard'));
        $preview = session('member_import_preview');

        $upsertQueries = 0;
        $returningMemberQueries = 0;
        DB::listen(static function ($query) use (&$upsertQueries, &$returningMemberQueries): void {
            $sql = strtolower(ltrim($query->sql));
            if (str_contains($sql, 'on conflict ("member_id") do update')) {
                $upsertQueries++;
            }
            if (str_contains($sql, 'insert into "members"')
                && str_contains($sql, 'returning "id", "member_id"')) {
                $returningMemberQueries++;
            }
        });

        $this->post(route('imports.append_all'), [
            'token' => $preview['token'],
            'confirmed' => '1',
        ])->assertRedirect(route('dashboard'));

        foreach ($existingMembers as $index => $member) {
            $member->refresh();
            $this->assertSame($existingIds[$index], $member->id);
            $this->assertSame(101 + $index, $member->record_number);
            $this->assertSame("New Name {$index}", $member->name);
            $this->assertSame('Non-MIGS', $member->status);
            $this->assertSame(2, AttendanceRecord::where('member_id', $member->id)->count());
            $this->assertSame($index % 2 === 0 ? 'present' : 'absent', AttendanceRecord::where('member_id', $member->id)
                ->where('attendance_session_id', $this->activeSession->id)
                ->value('attendance_status'));
        }
        $identical->refresh();
        $this->assertSame($identicalUpdatedAt, $identical->updated_at->toDateTimeString());
        $newMember = Member::where('member_id', '0009')->firstOrFail();
        $this->assertSame('0009', $newMember->member_id);
        $this->assertNull(AttendanceRecord::where('member_id', $newMember->id)
            ->where('attendance_session_id', $this->activeSession->id)
            ->value('attendance_status'));
        $this->assertSame(3, $upsertQueries);
        $this->assertSame(1, $returningMemberQueries);
        $this->assertSame(7, Member::count());
        $this->assertSame(12, AttendanceRecord::count());
    }

    public function test_returned_member_ids_map_by_member_id_when_database_rows_are_out_of_order(): void
    {
        $mapper = new \ReflectionMethod(MemberImportService::class, 'mapReturnedMemberIds');
        $mapper->setAccessible(true);

        $memberIds = $mapper->invoke(app(MemberImportService::class), [
            (object) ['id' => 42, 'member_id' => '0010'],
            (object) ['id' => 17, 'member_id' => '0007'],
        ]);

        $this->assertSame([
            'member_id:0010' => 42,
            'member_id:0007' => 17,
        ], $memberIds);
    }

    public function test_large_append_all_processes_members_in_multiple_batches(): void
    {
        $rows = [['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks']];
        for ($number = 1; $number <= 501; $number++) {
            $rows[] = [
                $number,
                sprintf('APPEND-%05d', $number),
                "Append Member {$number}",
                'MIGS',
                null,
                null,
            ];
        }

        $this->inspectWorkbook($this->makeWorkbook($rows))->assertRedirect(route('dashboard'));
        $preview = session('member_import_preview');

        $this->post(route('imports.append_all'), [
            'token' => $preview['token'],
            'confirmed' => '1',
        ])->assertRedirect(route('dashboard'));

        $this->assertSame(501, Member::count());
        $this->assertSame(501, AttendanceRecord::where('attendance_session_id', $this->activeSession->id)->count());
        $this->assertSame(501, AttendanceRecord::whereNull('attendance_status')->count());
    }

    public function test_append_preview_renders_spaced_actions_and_validated_append_dialog(): void
    {
        $this->inspectWorkbook($this->makeWorkbook([
            ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
            [1, 'PREVIEW-ONLY', 'Preview member', 'MIGS', null, null],
        ]))->assertRedirect(route('dashboard'));

        $response = $this->get(route('dashboard'));

        $response->assertOk()
            ->assertSee('class="append-actions"', false)
            ->assertSee('Append validated records')
            ->assertSee('Append All')
            ->assertSee('id="append-validated-confirmation"', false)
            ->assertSee('Confirm Append Validated Records')
            ->assertSee('Changed existing records will be skipped and remain available in Duplicate Review.')
            ->assertSee('Invalid records will not be imported.')
            ->assertSee('data-cancel-append', false)
            ->assertSee('data-confirm-append', false);
        $this->assertSame(0, Member::count());
    }

    public function test_append_all_is_blocked_by_invalid_records_and_requires_confirmation(): void
    {
        $this->inspectWorkbook($this->makeWorkbook([
            ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
            [1, 'INVALID-NEW', '', 'MIGS', null, null],
        ]))->assertRedirect(route('dashboard'));
        $preview = session('member_import_preview');

        $this->post(route('imports.append_all'), ['token' => $preview['token']])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHasErrors('confirmed');
        $this->assertSame(0, Member::count());

        $this->post(route('imports.append_all'), [
            'token' => $preview['token'],
            'confirmed' => '1',
        ])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHasErrors('file');
        $this->assertSame(0, Member::count());
    }

    public function test_append_rechecks_database_duplicates_after_preview(): void
    {
        $this->inspectWorkbook($this->makeWorkbook([
            ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
            [1, 'LATE-DUPLICATE', 'Preview member', 'MIGS', null, null],
        ]))->assertRedirect(route('dashboard'));
        $preview = session('member_import_preview');
        $this->assertTrue($preview['can_commit']);

        Member::create([
            'record_number' => 50,
            'member_id' => 'LATE-DUPLICATE',
            'name' => 'Inserted after preview',
            'status' => 'MIGS',
            'room_number' => null,
            'remarks' => null,
        ]);

        $this->post(route('imports.append'), ['token' => $preview['token']])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('append_summary', [
                'new_members_added' => 0,
                'identical_records_skipped' => 0,
                'changed_duplicates_skipped' => 1,
                'invalid_records_skipped' => 0,
                'worksheet_duplicates_skipped' => 0,
            ]);

        $this->assertSame(1, Member::count());
        $this->assertSame(0, AttendanceRecord::count());
        $this->assertFileDoesNotExist(storage_path('app/private/member-imports/'.$preview['token'].'.jsonl'));
    }

    public function test_invalid_and_corrupted_previews_cannot_be_committed(): void
    {
        $this->inspectWorkbook($this->makeWorkbook([
            ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
            [1, 'INVALID-1', '', 'MIGS', null, null],
        ]))->assertRedirect(route('dashboard'));
        $invalidPreview = session('member_import_preview');

        $this->post(route('imports.append'), ['token' => $invalidPreview['token']])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('append_summary', [
                'new_members_added' => 0,
                'identical_records_skipped' => 0,
                'changed_duplicates_skipped' => 0,
                'invalid_records_skipped' => 1,
                'worksheet_duplicates_skipped' => 0,
            ]);
        $this->assertSame(0, Member::count());

        $this->inspectWorkbook($this->makeWorkbook([
            ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
            [1, 'CORRUPTED-1', 'Valid member', 'MIGS', null, null],
        ]))->assertRedirect(route('dashboard'));
        $corruptedPreview = session('member_import_preview');
        File::append(
            storage_path('app/private/member-imports/'.$corruptedPreview['token'].'.jsonl'),
            '{"invalid":true}'.PHP_EOL,
        );

        $this->post(route('imports.append'), ['token' => $corruptedPreview['token']])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('import_preview_expired', true);
        $this->assertSame(0, Member::count());
        $this->assertNull(session('member_import_preview'));
        $this->assertFileDoesNotExist(storage_path('app/private/member-imports/'.$corruptedPreview['token'].'.jsonl'));
    }

    public function test_incomplete_jsonl_preview_cannot_be_committed(): void
    {
        $this->inspectWorkbook($this->makeWorkbook([
            ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
            [1, 'INCOMPLETE-COMMIT', 'Member', 'MIGS', null, null],
        ]))->assertRedirect(route('dashboard'));
        $preview = session('member_import_preview');
        $completedPath = storage_path('app/private/member-imports/'.$preview['token'].'.jsonl');
        $partialPath = $completedPath.'.partial';

        $this->assertTrue(rename($completedPath, $partialPath));
        $this->post(route('imports.append'), ['token' => $preview['token']])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('import_preview_expired', true);

        $this->assertSame(0, Member::count());
        $this->assertFileDoesNotExist($partialPath);
        $this->assertNull(session('member_import_preview'));
    }

    public function test_dashboard_recovers_from_missing_append_preview_without_clearing_unrelated_state(): void
    {
        $this->withSession(['unrelated_state' => 'keep']);
        $this->inspectWorkbook($this->makeWorkbook([
            ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
            [1, 'MISSING-DASHBOARD', 'Preview Member', 'MIGS', null, null],
        ]))->assertRedirect(route('dashboard'));
        $preview = session('member_import_preview');
        $this->previewTokensToClean[] = $preview['token'];
        $missingPath = storage_path('app/private/member-imports/'.$preview['token'].'.jsonl');
        $this->assertTrue(File::delete($missingPath));

        $otherWorkbook = $this->makeWorkbook([
            ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
            [1, 'OTHER-ID', 'Other member', 'MIGS', null, null],
        ]);
        $otherDiscovery = app(MemberImportService::class)->discoverWorksheets($otherWorkbook);
        $otherPreview = app(MemberImportService::class)->previewWorksheet(
            $otherWorkbook,
            $otherDiscovery['candidates'][0],
            'append',
        );
        $this->previewTokensToClean[] = $otherPreview['token'];
        app(MemberImportPreviewStore::class)->validatePreview($otherPreview);
        $otherPreviewPath = storage_path('app/private/member-imports/'.$otherPreview['token'].'.jsonl');
        $otherImportSessionState = [
            'preview' => $otherPreview,
            'search' => 'Other member',
        ];
        session()->put('other_import_session_state', $otherImportSessionState);
        session()->put('member_import_preview_search', 'old search');
        session()->put('member_import_preview_page', 3);
        session()->put('member_import_duplicate_decisions', ['OTHER-ID' => 'existing']);

        $this->get(route('dashboard', ['preview_page' => 4]))
            ->assertOk()
            ->assertSee('The temporary import preview or staged workbook is no longer available.')
            ->assertSee('Upload the original Excel workbook again')
            ->assertSee('href="#import-workbooks"', false);

        $this->assertNull(session('member_import_preview'));
        $this->assertNull(session('member_import_preview_search'));
        $this->assertNull(session('member_import_preview_page'));
        $this->assertNull(session('member_import_duplicate_decisions'));
        $this->assertSame('keep', session('unrelated_state'));
        $this->assertSame($otherImportSessionState, session('other_import_session_state'));
        $this->assertFileExists($otherPreviewPath);

        $this->get(route('dashboard'))->assertOk()
            ->assertDontSee('The temporary import preview or staged workbook is no longer available.');
    }

    public function test_expired_and_corrupted_preview_recovery_preserves_other_imports(): void
    {
        foreach (['expired', 'corrupted'] as $recovery) {
            $primaryMemberId = 'RECOVERY-'.$recovery;
            $this->inspectWorkbook($this->makeWorkbook([
                ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
                [1, $primaryMemberId, 'Primary Preview', 'MIGS', null, null],
            ]))->assertRedirect(route('dashboard'));
            $primaryPreview = session('member_import_preview');
            $this->previewTokensToClean[] = $primaryPreview['token'];
            $primaryPath = storage_path('app/private/member-imports/'.$primaryPreview['token'].'.jsonl');

            if ($recovery === 'expired') {
                $this->assertTrue(touch($primaryPath, time() - 7201));
            } else {
                $this->assertNotFalse(file_put_contents($primaryPath, '{invalid-json'.PHP_EOL));
                $primaryPreview['hash'] = hash_file('sha256', $primaryPath);
                session()->put('member_import_preview', $primaryPreview);
            }

            $otherStagedWorkbook = $this->makeWorkbookWithSheets([
                'Other Roster A' => [
                    ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
                    [1, 'OTHER-STAGED-A-'.$recovery, 'Other A', 'MIGS', null, null],
                ],
                'Other Roster B' => [
                    ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
                    [2, 'OTHER-STAGED-B-'.$recovery, 'Other B', 'MIGS', null, null],
                ],
            ]);
            $otherStagedDiscovery = app(MemberImportService::class)->discoverWorksheets($otherStagedWorkbook);
            $this->assertCount(2, $otherStagedDiscovery['candidates']);

            $otherStagedToken = (string) Str::uuid();
            $otherStagedPath = storage_path('app/private/member-imports/'.$otherStagedToken.'.xlsx');
            File::ensureDirectoryExists(dirname($otherStagedPath));
            $otherStagedSource = $otherStagedWorkbook->getRealPath();
            $this->assertIsString($otherStagedSource);
            $this->assertTrue(File::copy($otherStagedSource, $otherStagedPath));
            $this->stagedTokensToClean[] = $otherStagedToken;
            $otherStagedHash = hash_file('sha256', $otherStagedPath);
            $this->assertIsString($otherStagedHash);

            $otherStagedState = [
                'mode' => 'append',
                'candidates' => $otherStagedDiscovery['candidates'],
                'worksheets' => $otherStagedDiscovery['worksheets'],
                'message' => null,
                'upload_token' => $otherStagedToken,
                'upload_hash' => $otherStagedHash,
            ];
            session()->put('member_import_discovery', $otherStagedState);

            $otherValidWorkbook = $this->makeWorkbook([
                ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
                [1, 'OTHER-VALID-'.$recovery, 'Valid Other Import', 'MIGS', null, null],
            ]);
            $otherValidDiscovery = app(MemberImportService::class)->discoverWorksheets($otherValidWorkbook);
            $otherValidPreview = app(MemberImportService::class)->previewWorksheet(
                $otherValidWorkbook,
                $otherValidDiscovery['candidates'][0],
                'append',
            );
            $this->previewTokensToClean[] = $otherValidPreview['token'];
            app(MemberImportPreviewStore::class)->validatePreview($otherValidPreview);

            $otherImportSessionState = [
                'preview' => $otherValidPreview,
                'search' => 'Valid Other Import',
            ];
            session()->put('other_import_session_state', $otherImportSessionState);
            session()->put('member_import_preview_search', 'Primary search');
            session()->put('member_import_preview_page', 3);
            session()->put('member_import_duplicate_decisions', [$primaryMemberId => 'incoming']);

            $this->get(route('dashboard'))
                ->assertOk()
                ->assertSee('The temporary import preview or staged workbook is no longer available.');

            $this->assertNull(session('member_import_preview'));
            $this->assertNull(session('member_import_preview_search'));
            $this->assertNull(session('member_import_preview_page'));
            $this->assertNull(session('member_import_duplicate_decisions'));
            $this->assertSame($otherStagedState, session('member_import_discovery'));
            $this->assertSame($otherImportSessionState, session('other_import_session_state'));
            $this->assertFileDoesNotExist($primaryPath);
            $this->assertFileExists($otherStagedPath);
            app(MemberImportPreviewStore::class)->validateStagedWorkbook($otherStagedToken, $otherStagedHash);

            $otherPreviewPath = storage_path('app/private/member-imports/'.$otherValidPreview['token'].'.jsonl');
            $this->assertFileExists($otherPreviewPath);
            app(MemberImportPreviewStore::class)->validatePreview($otherValidPreview);
            $this->assertSame(1, app(MemberImportService::class)->appendFromPreview(
                $otherValidPreview['token'],
                $otherValidPreview['hash'],
                $otherValidPreview['total_records'],
            ));

            $this->assertSame(1, Member::where('member_id', 'OTHER-VALID-'.$recovery)->count());
            $this->assertSame(0, Member::where('member_id', $primaryMemberId)->count());
        }
    }

    public function test_duplicate_review_redirects_cleanly_when_preview_file_is_missing(): void
    {
        $this->inspectWorkbook($this->makeWorkbook([
            ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
            [1, 'MISSING-DUPLICATE', 'Preview Member', 'MIGS', null, null],
        ]))->assertRedirect(route('dashboard'));
        $preview = session('member_import_preview');
        $this->previewTokensToClean[] = $preview['token'];
        File::delete(storage_path('app/private/member-imports/'.$preview['token'].'.jsonl'));

        $this->get(route('imports.duplicates'))
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('import_preview_expired', true);
        $this->assertNull(session('member_import_preview'));
        $this->get(route('imports.duplicates'))->assertRedirect(route('dashboard'));
    }

    public function test_missing_append_preview_blocks_append_validated_and_append_all(): void
    {
        foreach ([
            ['imports.append', 'MISSING-VALIDATED', []],
            ['imports.append_all', 'MISSING-ALL', ['confirmed' => '1']],
        ] as [$route, $memberId, $extra]) {
            $this->inspectWorkbook($this->makeWorkbook([
                ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
                [1, $memberId, 'Preview Member', 'MIGS', null, null],
            ]))->assertRedirect(route('dashboard'));
            $preview = session('member_import_preview');
            $this->previewTokensToClean[] = $preview['token'];
            File::delete(storage_path('app/private/member-imports/'.$preview['token'].'.jsonl'));

            $this->post(route($route), array_merge(['token' => $preview['token']], $extra))
                ->assertRedirect(route('dashboard'))
                ->assertSessionHas('import_preview_expired', true);
            $this->assertSame(0, Member::where('member_id', $memberId)->count());
        }

        $this->assertSame(0, Member::count());
    }

    public function test_missing_replacement_preview_does_not_replace_members_or_attendance(): void
    {
        $existing = Member::create([
            'record_number' => 1,
            'member_id' => 'KEEP-AFTER-MISSING-REPLACE',
            'name' => 'Existing Member',
            'status' => 'MIGS',
            'room_number' => null,
            'remarks' => null,
        ]);
        $attendance = AttendanceRecord::create([
            'attendance_session_id' => $this->activeSession->id,
            'member_id' => $existing->id,
            'attendance_status' => 'present',
        ]);
        $this->inspectWorkbook($this->makeWorkbook([
            ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
            [2, 'MISSING-REPLACEMENT', 'Replacement Member', 'Non-MIGS', null, null],
        ]), 'replace')->assertRedirect(route('dashboard'));
        $preview = session('member_import_preview');
        $this->previewTokensToClean[] = $preview['token'];
        File::delete(storage_path('app/private/member-imports/'.$preview['token'].'.jsonl'));

        $this->post(route('imports.replacement.confirm'), ['token' => $preview['token']])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('import_preview_expired', true);

        $this->assertSame(1, Member::count());
        $this->assertSame('Existing Member', $existing->fresh()->name);
        $this->assertSame('present', $attendance->fresh()->attendance_status);
    }

    public function test_missing_staged_workbook_clears_discovery_and_returns_to_import_dashboard(): void
    {
        $this->withSession(['unrelated_state' => 'keep']);
        $this->inspectWorkbook($this->makeWorkbookWithSheets([
            'Roster A' => [
                ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
                [1, 'MISSING-STAGED-A', 'First', 'MIGS', null, null],
            ],
            'Roster B' => [
                ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
                [2, 'MISSING-STAGED-B', 'Second', 'MIGS', null, null],
            ],
        ]), 'replace')->assertRedirect(route('dashboard'));
        $discovery = session('member_import_discovery');
        $this->stagedTokensToClean[] = $discovery['upload_token'];
        File::delete(storage_path('app/private/member-imports/'.$discovery['upload_token'].'.xlsx'));

        $this->get(route('dashboard'))->assertOk()
            ->assertSee('The temporary import preview or staged workbook is no longer available.')
            ->assertDontSee('Select a worksheet');
        $this->assertNull(session('member_import_discovery'));
        $this->assertSame('keep', session('unrelated_state'));
        $this->assertSame(0, Member::count());
    }

    public function test_missing_staged_workbook_during_selection_returns_to_dashboard(): void
    {
        $this->inspectWorkbook($this->makeWorkbookWithSheets([
            'Roster A' => [
                ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
                [1, 'MISSING-SELECTION-A', 'First', 'MIGS', null, null],
            ],
            'Roster B' => [
                ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
                [2, 'MISSING-SELECTION-B', 'Second', 'MIGS', null, null],
            ],
        ]))->assertRedirect(route('dashboard'));
        $discovery = session('member_import_discovery');
        $this->stagedTokensToClean[] = $discovery['upload_token'];
        File::delete(storage_path('app/private/member-imports/'.$discovery['upload_token'].'.xlsx'));

        $this->post(route('imports.worksheets.select'), ['candidate' => 0])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('import_preview_expired', true);
        $this->assertNull(session('member_import_discovery'));
        $this->assertNull(session('member_import_preview'));
        $this->assertSame(0, Member::count());
    }

    public function test_preview_search_recovers_when_preview_file_is_missing(): void
    {
        $this->inspectWorkbook($this->makeWorkbook([
            ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
            [1, 'MISSING-SEARCH', 'Preview Member', 'MIGS', null, null],
        ]))->assertRedirect(route('dashboard'));
        $preview = session('member_import_preview');
        $this->previewTokensToClean[] = $preview['token'];
        File::delete(storage_path('app/private/member-imports/'.$preview['token'].'.jsonl'));

        $this->post(route('imports.preview.search'), ['search' => 'Preview Member'])
            ->assertRedirect(route('dashboard'));
        $this->get(route('dashboard'))->assertOk()
            ->assertSee('The temporary import preview or staged workbook is no longer available.');
        $this->assertNull(session('member_import_preview'));
        $this->assertNull(session('member_import_preview_search'));
    }

    public function test_dashboard_recovers_from_truncated_malformed_and_unexpected_preview_rows(): void
    {
        foreach (['truncated', 'invalid_json', 'unexpected_structure'] as $corruption) {
            $this->inspectWorkbook($this->makeWorkbook([
                ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
                [1, 'CORRUPT-'.$corruption, 'Preview Member', 'MIGS', null, null],
            ]))->assertRedirect(route('dashboard'));
            $preview = session('member_import_preview');
            $this->previewTokensToClean[] = $preview['token'];
            $path = storage_path('app/private/member-imports/'.$preview['token'].'.jsonl');
            $contents = file_get_contents($path);
            $this->assertIsString($contents);

            if ($corruption === 'truncated') {
                $contents = substr($contents, 0, -strlen(PHP_EOL));
            } elseif ($corruption === 'invalid_json') {
                $contents = '{invalid-json'.PHP_EOL;
            } else {
                $row = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
                $row['unexpected_field'] = true;
                $contents = json_encode($row, JSON_THROW_ON_ERROR).PHP_EOL;
            }

            $this->assertNotFalse(file_put_contents($path, $contents));
            $preview['hash'] = hash_file('sha256', $path);
            session()->put('member_import_preview', $preview);

            $this->get(route('dashboard'))
                ->assertOk()
                ->assertSee('Upload the original Excel workbook again');
            $this->assertNull(session('member_import_preview'));
            $this->assertFileDoesNotExist($path);
            $this->assertSame(0, Member::count());
        }
    }

    public function test_dashboard_recovers_from_incomplete_preview_metadata(): void
    {
        $this->inspectWorkbook($this->makeWorkbook([
            ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
            [1, 'INCOMPLETE-METADATA', 'Preview Member', 'MIGS', null, null],
        ]))->assertRedirect(route('dashboard'));
        $preview = session('member_import_preview');
        $this->previewTokensToClean[] = $preview['token'];
        $path = storage_path('app/private/member-imports/'.$preview['token'].'.jsonl');
        unset($preview['complete']);
        session()->put('member_import_preview', $preview);

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Upload the original Excel workbook again');
        $this->assertNull(session('member_import_preview'));
        $this->assertFileDoesNotExist($path);
        $this->assertSame(0, Member::count());
    }

    public function test_corrupted_previews_are_rejected_by_append_and_replacement_actions(): void
    {
        foreach ([
            ['append', 'imports.append', 'CORRUPT-APPEND', []],
            ['append', 'imports.append_all', 'CORRUPT-APPEND-ALL', ['confirmed' => '1']],
        ] as [$mode, $route, $memberId, $extra]) {
            $this->inspectWorkbook($this->makeWorkbook([
                ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
                [1, $memberId, 'Preview Member', 'MIGS', null, null],
            ]), $mode)->assertRedirect(route('dashboard'));
            $preview = session('member_import_preview');
            $this->previewTokensToClean[] = $preview['token'];
            $path = storage_path('app/private/member-imports/'.$preview['token'].'.jsonl');
            $this->assertNotFalse(file_put_contents($path, '{invalid-json'.PHP_EOL));
            $preview['hash'] = hash_file('sha256', $path);
            session()->put('member_import_preview', $preview);

            $this->post(route($route), array_merge(['token' => $preview['token']], $extra))
                ->assertRedirect(route('dashboard'))
                ->assertSessionHas('import_preview_expired', true);
            $this->assertSame(0, Member::where('member_id', $memberId)->count());
            $this->assertNull(session('member_import_preview'));
            $this->assertFileDoesNotExist($path);
        }
    }

    public function test_tampered_classification_counters_are_rejected_by_append_and_replace(): void
    {
        $this->inspectWorkbook($this->makeWorkbook([
            ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
            [1, 'TAMPERED-APPEND-COUNTERS', 'Preview Member', 'MIGS', null, null],
        ]))->assertRedirect(route('dashboard'));
        $appendPreview = session('member_import_preview');
        $this->previewTokensToClean[] = $appendPreview['token'];
        $appendPath = storage_path('app/private/member-imports/'.$appendPreview['token'].'.jsonl');
        $appendContents = file_get_contents($appendPath);
        $this->assertIsString($appendContents);
        $this->assertNotFalse(file_put_contents(
            $appendPath,
            rtrim($appendContents, "\r\n").'  '.PHP_EOL,
        ));
        $appendPreview['new_member_count'] = 0;
        $appendPreview['identical_existing_count'] = 1;
        $appendPreview['existing_match_count'] = 1;
        $appendPreview['hash'] = hash_file('sha256', $appendPath);
        session()->put('member_import_preview', $appendPreview);

        $this->post(route('imports.append'), ['token' => $appendPreview['token']])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('import_preview_expired', true);
        $this->assertSame(0, Member::count());
        $this->assertSame(0, AttendanceRecord::count());
        $this->assertFileDoesNotExist($appendPath);

        $existing = Member::create([
            'record_number' => 9,
            'member_id' => 'PRESERVE-TAMPERED-REPLACE',
            'name' => 'Existing Member',
            'status' => 'MIGS',
        ]);
        $attendance = AttendanceRecord::create([
            'attendance_session_id' => $this->activeSession->id,
            'member_id' => $existing->id,
            'attendance_status' => 'present',
        ]);
        $this->inspectWorkbook($this->makeWorkbook([
            ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
            [1, 'TAMPERED-REPLACE-COUNTERS', 'Replacement Member', 'MIGS', null, null],
        ]), 'replace')->assertRedirect(route('dashboard'));
        $replacePreview = session('member_import_preview');
        $this->previewTokensToClean[] = $replacePreview['token'];
        $replacePath = storage_path('app/private/member-imports/'.$replacePreview['token'].'.jsonl');
        $replaceContents = file_get_contents($replacePath);
        $this->assertIsString($replaceContents);
        $this->assertNotFalse(file_put_contents(
            $replacePath,
            rtrim($replaceContents, "\r\n").'  '.PHP_EOL,
        ));
        $replacePreview['new_member_count'] = 0;
        $replacePreview['hash'] = hash_file('sha256', $replacePath);
        session()->put('member_import_preview', $replacePreview);

        $this->post(route('imports.replacement.confirm'), ['token' => $replacePreview['token']])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('import_preview_expired', true);
        $this->assertSame(1, Member::count());
        $this->assertSame('Existing Member', $existing->fresh()->name);
        $this->assertSame(1, AttendanceRecord::count());
        $this->assertSame('present', $attendance->fresh()->attendance_status);
        $this->assertFileDoesNotExist($replacePath);
    }

    public function test_corrupted_replacement_preview_is_rejected_without_clearing_existing_data(): void
    {
        $existing = Member::create([
            'record_number' => 999,
            'member_id' => 'KEEP-CORRUPTED-REPLACE',
            'name' => 'Existing Member',
            'status' => 'MIGS',
        ]);
        $attendance = AttendanceRecord::create([
            'attendance_session_id' => $this->activeSession->id,
            'member_id' => $existing->id,
            'attendance_status' => 'present',
        ]);
        $this->inspectWorkbook($this->makeWorkbook([
            ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
            [1, 'CORRUPT-REPLACE', 'Replacement Member', 'MIGS', null, null],
        ]), 'replace')->assertRedirect(route('dashboard'));
        $preview = session('member_import_preview');
        $this->previewTokensToClean[] = $preview['token'];
        $path = storage_path('app/private/member-imports/'.$preview['token'].'.jsonl');
        $row = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        unset($row['record']);
        $this->assertNotFalse(file_put_contents($path, json_encode($row, JSON_THROW_ON_ERROR).PHP_EOL));
        $preview['hash'] = hash_file('sha256', $path);
        session()->put('member_import_preview', $preview);

        $this->post(route('imports.replacement.confirm'), ['token' => $preview['token']])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('import_preview_expired', true);
        $this->assertSame('Existing Member', $existing->fresh()->name);
        $this->assertSame('present', $attendance->fresh()->attendance_status);
        $this->assertFileDoesNotExist($path);
    }

    public function test_duplicate_review_recovers_from_a_corrupted_preview(): void
    {
        $existing = Member::create([
            'record_number' => 1,
            'member_id' => 'CORRUPT-DUPLICATE-REVIEW',
            'name' => 'Existing Member',
            'status' => 'MIGS',
        ]);
        $this->inspectWorkbook($this->makeWorkbook([
            ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
            [2, 'CORRUPT-DUPLICATE-REVIEW', 'Incoming Member', 'Non-MIGS', null, null],
        ]))->assertRedirect(route('dashboard'));
        $preview = session('member_import_preview');
        $this->previewTokensToClean[] = $preview['token'];
        $path = storage_path('app/private/member-imports/'.$preview['token'].'.jsonl');
        $this->assertNotFalse(file_put_contents($path, '{invalid-json'.PHP_EOL));
        $preview['hash'] = hash_file('sha256', $path);
        session()->put('member_import_preview', $preview);

        $this->get(route('imports.duplicates'))
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('import_preview_expired', true);
        $this->assertNull(session('member_import_preview'));
        $this->assertSame('Existing Member', $existing->fresh()->name);
        $this->assertFileDoesNotExist($path);
    }

    public function test_expired_previews_cannot_be_appended_reviewed_or_replaced(): void
    {
        foreach ([
            ['imports.append', []],
            ['imports.append_all', ['confirmed' => '1']],
        ] as $index => [$route, $extra]) {
            $memberId = 'EXPIRED-APPEND-'.$index;
            $this->inspectWorkbook($this->makeWorkbook([
                ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
                [1, $memberId, 'Preview Member', 'MIGS', null, null],
            ]))->assertRedirect(route('dashboard'));
            $preview = session('member_import_preview');
            $this->previewTokensToClean[] = $preview['token'];
            $appendPath = storage_path('app/private/member-imports/'.$preview['token'].'.jsonl');
            $this->assertTrue(touch($appendPath, time() - 7201));
            $this->post(route($route), array_merge(['token' => $preview['token']], $extra))
                ->assertRedirect(route('dashboard'))
                ->assertSessionHas('import_preview_expired', true);
            $this->assertSame(0, Member::where('member_id', $memberId)->count());
        }
        $this->assertSame(0, Member::count());

        $existing = Member::create([
            'record_number' => 1,
            'member_id' => 'EXPIRED-DUPLICATE',
            'name' => 'Existing Member',
            'status' => 'MIGS',
        ]);
        $this->inspectWorkbook($this->makeWorkbook([
            ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
            [2, 'EXPIRED-DUPLICATE', 'Incoming Member', 'MIGS', null, null],
        ]))->assertRedirect(route('dashboard'));
        $preview = session('member_import_preview');
        $this->previewTokensToClean[] = $preview['token'];
        $duplicatePath = storage_path('app/private/member-imports/'.$preview['token'].'.jsonl');
        $this->assertTrue(touch($duplicatePath, time() - 7201));
        $this->get(route('imports.duplicates'))
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('import_preview_expired', true);
        $this->assertSame('Existing Member', $existing->fresh()->name);

        $this->inspectWorkbook($this->makeWorkbook([
            ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
            [2, 'EXPIRED-DUPLICATE', 'Incoming Member', 'MIGS', null, null],
        ]))->assertRedirect(route('dashboard'));
        $preview = session('member_import_preview');
        $this->previewTokensToClean[] = $preview['token'];
        $duplicatePostPath = storage_path('app/private/member-imports/'.$preview['token'].'.jsonl');
        $this->assertTrue(touch($duplicatePostPath, time() - 7201));
        $this->post(route('imports.duplicates.resolve'), [
            'token' => $preview['token'],
            'member_id' => 'EXPIRED-DUPLICATE',
            'decision' => 'incoming',
            'index' => 0,
        ])->assertRedirect(route('dashboard'))
            ->assertSessionHas('import_preview_expired', true);
        $this->assertSame('Existing Member', $existing->fresh()->name);

        $attendance = AttendanceRecord::create([
            'attendance_session_id' => $this->activeSession->id,
            'member_id' => $existing->id,
            'attendance_status' => 'present',
        ]);
        $this->inspectWorkbook($this->makeWorkbook([
            ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
            [3, 'EXPIRED-REPLACE', 'Replacement Member', 'MIGS', null, null],
        ]), 'replace')->assertRedirect(route('dashboard'));
        $preview = session('member_import_preview');
        $this->previewTokensToClean[] = $preview['token'];
        $replacePath = storage_path('app/private/member-imports/'.$preview['token'].'.jsonl');
        $this->assertTrue(touch($replacePath, time() - 7201));
        $this->post(route('imports.replacement.confirm'), ['token' => $preview['token']])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('import_preview_expired', true);
        $this->assertSame(1, Member::count());
        $this->assertSame('present', $attendance->fresh()->attendance_status);
    }

    public function test_expired_staged_workbook_is_rejected_but_recent_preview_remains_actionable(): void
    {
        $this->inspectWorkbook($this->makeWorkbookWithSheets([
            'Roster A' => [
                ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
                [1, 'STAGED-EXPIRED-A', 'First', 'MIGS', null, null],
            ],
            'Roster B' => [
                ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
                [2, 'STAGED-EXPIRED-B', 'Second', 'MIGS', null, null],
            ],
        ]))->assertRedirect(route('dashboard'));
        $discovery = session('member_import_discovery');
        $this->stagedTokensToClean[] = $discovery['upload_token'];
        $stagedPath = storage_path('app/private/member-imports/'.$discovery['upload_token'].'.xlsx');
        $this->assertTrue(touch($stagedPath, time() - 7201));
        $this->post(route('imports.worksheets.select'), ['candidate' => 0])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('import_preview_expired', true);
        $this->assertNull(session('member_import_discovery'));
        $this->assertSame(0, Member::count());

        $this->inspectWorkbook($this->makeWorkbook([
            ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
            [1, 'RECENT-PREVIEW', 'Recent Member', 'MIGS', null, null],
        ]))->assertRedirect(route('dashboard'));
        $preview = session('member_import_preview');
        $path = storage_path('app/private/member-imports/'.$preview['token'].'.jsonl');
        $this->assertTrue(touch($path, time() - 3600));
        $this->post(route('imports.append'), ['token' => $preview['token']])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('success', 'Append Validated Records completed.');
        $this->assertSame(1, Member::where('member_id', 'RECENT-PREVIEW')->count());
    }

    public function test_strict_status_and_room_and_header_validation(): void
    {
        $badStatus = $this->inspectWorkbook($this->makeWorkbook([
            ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
            [1, 'A001', 'Member', 'Other', '', 'Updated'],
        ]));
        $badStatus->assertRedirect(route('dashboard'));
        $this->assertSame(1, session('member_import_preview')['invalid_records']);

        $inactiveStatus = $this->inspectWorkbook($this->makeWorkbook([
            ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
            [1, 'INACTIVE-1', 'Inactive Member', 'Inactive', '', ''],
        ]));
        $inactiveStatus->assertRedirect(route('dashboard'));
        $this->assertContains(
            'Row 2: Status must be MIGS or Non-MIGS.',
            $this->storedPreviewRows(session('member_import_preview')['token'])[0]['issues'],
        );

        $badHeaders = $this->inspectWorkbook($this->makeWorkbook([
            ['ID', 'MemberID', 'Name', 'Status', 'Room', 'Remarks'],
            [1, 'A001', 'Member', 'MIGS', '-', 'Updated'],
        ]));
        $badHeaders->assertRedirect(route('dashboard'));
        $this->assertSame([], session('member_import_discovery')['candidates']);
    }

    public function test_member_status_is_case_insensitive_and_canonical_in_both_import_modes(): void
    {
        $statusCases = [
            ['MIGS', 'MIGS'],
            ['migs', 'MIGS'],
            ['MiGs', 'MIGS'],
            ['NON-MIGS', 'Non-MIGS'],
            ['non-migs', 'Non-MIGS'],
            ['Non-MIGS', 'Non-MIGS'],
            [" \tMiGs \t", 'MIGS'],
            ['  NON-MIGS  ', 'Non-MIGS'],
        ];

        foreach (['append', 'replace'] as $mode) {
            $rows = [['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks']];
            foreach ($statusCases as $index => [$inputStatus]) {
                $number = $index + 1;
                $rows[] = [
                    $number,
                    "STATUS-{$mode}-{$number}",
                    "Status Member {$number}",
                    $inputStatus,
                    null,
                    null,
                ];
            }

            $this->inspectWorkbook($this->makeWorkbook($rows), $mode)->assertRedirect(route('dashboard'));
            $preview = session('member_import_preview');
            $previewRows = $this->storedPreviewRows($preview['token']);
            $expectedStatuses = array_column($statusCases, 1);

            $this->assertTrue($preview['can_commit']);
            $this->assertSame($expectedStatuses, array_column($previewRows, 'status'));
            $this->assertSame(
                $expectedStatuses,
                array_column(array_column($previewRows, 'record'), 'status'),
            );

            $route = $mode === 'replace' ? 'imports.replacement.confirm' : 'imports.append';
            $this->post(route($route), ['token' => $preview['token']])
                ->assertRedirect(route('dashboard'));

            $this->assertSame(
                $expectedStatuses,
                Member::query()->orderBy('record_number')->pluck('status')->all(),
            );
        }
    }

    public function test_inactive_blank_and_unsupported_member_statuses_remain_invalid(): void
    {
        $statuses = ['Inactive', '', 'On Leave'];
        $rows = [['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks']];
        foreach ($statuses as $index => $status) {
            $number = $index + 1;
            $rows[] = [
                $number,
                "BAD-STATUS-{$number}",
                "Invalid Status Member {$number}",
                $status,
                null,
                null,
            ];
        }

        $this->inspectWorkbook($this->makeWorkbook($rows))->assertRedirect(route('dashboard'));
        $preview = session('member_import_preview');
        $previewRows = $this->storedPreviewRows($preview['token']);

        $this->assertFalse($preview['can_commit']);
        $this->assertSame(3, $preview['invalid_records']);
        foreach ($previewRows as $row) {
            $this->assertContains(
                "Row {$row['excel_row']}: Status must be MIGS or Non-MIGS.",
                $row['issues'],
            );
        }
        $this->assertSame(0, Member::count());
    }

    public function test_replacement_preview_and_confirm_resets_attendance_transactionally(): void
    {
        $member = Member::create([
            'record_number' => 1,
            'member_id' => 'OLD',
            'name' => 'Old Member',
            'status' => 'MIGS',
            'room_number' => null,
            'remarks' => null,
        ]);
        AttendanceRecord::create([
            'attendance_session_id' => $this->activeSession->id,
            'member_id' => $member->id,
            'attendance_status' => 'present',
        ]);
        $historicalSession = AttendanceSession::create([
            'name' => 'Historical Session',
            'is_active' => false,
        ]);
        AttendanceRecord::create([
            'attendance_session_id' => $historicalSession->id,
            'member_id' => $member->id,
            'attendance_status' => 'absent',
        ]);

        $preview = $this->inspectWorkbook($this->makeWorkbookWithSheets([
            'Other Register' => [
                ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
                [8, 'NOT-CHOSEN', 'Other Member', 'MIGS', null, null],
            ],
            'Selected Register' => [
                ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
                [7, '007', 'Dela Cruz, Juan', 'Non-MIGS', 'R1.1', 'Go to Membership Record'],
            ],
        ]), 'replace');

        $preview->assertRedirect();
        $this->assertSame(1, Member::count());
        $this->assertCount(2, session('member_import_discovery')['candidates']);
        $this->post(route('imports.worksheets.select'), ['candidate' => 1])->assertRedirect(route('dashboard'));
        $previewData = session('member_import_preview');
        $this->assertNotNull($previewData);
        $this->assertSame('Selected Register', $previewData['worksheet_name']);
        $this->assertSame(1, $previewData['existing_count']);
        $this->assertSame(1, Member::count());

        $confirmed = $this->post(route('imports.replacement.confirm'), [
            'token' => $previewData['token'],
        ]);

        $confirmed->assertRedirect(route('dashboard'));
        $this->assertSame(1, Member::count());
        $this->assertSame('007', Member::first()->member_id);
        $this->assertSame(1, Member::where('record_number', 7)->count());
        $this->assertSame(1, AttendanceSession::count());
        $this->assertSame('Default Attendance Session', AttendanceSession::first()->name);
        $this->assertNull(AttendanceRecord::first()->attendance_status);
        $this->assertSame(AttendanceSession::first()->id, AttendanceRecord::first()->attendance_session_id);
    }

    public function test_successful_replacement_confirmation_cannot_be_replayed_after_session_cleanup_is_interrupted(): void
    {
        Member::create([
            'record_number' => 999,
            'member_id' => 'OLD-BEFORE-REPLAY',
            'name' => 'Old Member',
            'status' => 'MIGS',
        ]);
        $this->inspectWorkbook($this->makeWorkbook([
            ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
            [1, 'REPLAY-REPLACEMENT', 'Replacement Member', 'MIGS', null, null],
        ]), 'replace')->assertRedirect(route('dashboard'));
        $preview = session('member_import_preview');
        $this->previewTokensToClean[] = $preview['token'];

        app(MemberImportService::class)->replaceFromPreview(
            $preview['token'],
            $preview['hash'],
            $preview['total_records'],
        );
        $replacement = Member::where('member_id', 'REPLAY-REPLACEMENT')->firstOrFail();
        $attendance = AttendanceRecord::where('member_id', $replacement->id)->firstOrFail();
        $attendance->update(['attendance_status' => 'present']);
        $this->assertSame(1, DB::table('member_import_operations')
            ->where('preview_token', $preview['token'])
            ->where('operation', 'replacement')
            ->count());

        $this->post(route('imports.replacement.confirm'), ['token' => $preview['token']])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('import_recovery_message', 'This replacement was already completed. The repeated confirmation was ignored.');

        $this->assertSame(1, Member::count());
        $this->assertSame('REPLAY-REPLACEMENT', Member::first()->member_id);
        $this->assertSame('present', $attendance->fresh()->attendance_status);
        $this->assertSame(1, AttendanceSession::count());
    }

    public function test_large_replace_streams_multiple_batches_and_preserves_leading_zero_member_ids(): void
    {
        $oldMember = Member::create([
            'record_number' => 999,
            'member_id' => 'OLD-REPLACE',
            'name' => 'Old Member',
            'status' => 'MIGS',
            'room_number' => null,
            'remarks' => null,
        ]);
        AttendanceRecord::create([
            'attendance_session_id' => $this->activeSession->id,
            'member_id' => $oldMember->id,
            'attendance_status' => 'present',
        ]);

        $rows = [['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks']];
        for ($number = 1; $number <= 501; $number++) {
            $rows[] = [
                $number,
                sprintf('%05d', $number),
                "Replacement Member {$number}",
                'MIGS',
                null,
                null,
            ];
        }

        $this->inspectWorkbook($this->makeWorkbook($rows), 'replace')
            ->assertRedirect(route('dashboard'));
        $preview = session('member_import_preview');

        $memberInsertStatements = [];
        $memberInsertBindingCounts = [];
        $attendanceInsertStatements = [];
        $memberIdLookupStatements = [];
        DB::listen(static function ($query) use (
            &$memberInsertStatements,
            &$memberInsertBindingCounts,
            &$attendanceInsertStatements,
            &$memberIdLookupStatements,
        ): void {
            $sql = strtolower($query->sql);
            if (str_starts_with($sql, 'insert into "members"')) {
                $memberInsertStatements[] = $sql;
                $memberInsertBindingCounts[] = count($query->bindings);
            }
            if (str_starts_with($sql, 'insert into "attendance_records"')) {
                $attendanceInsertStatements[] = $sql;
            }
            if (str_starts_with($sql, 'select "id", "member_id" from "members"')) {
                $memberIdLookupStatements[] = $sql;
            }
        });

        $this->post(route('imports.replacement.confirm'), ['token' => $preview['token']])
            ->assertRedirect(route('dashboard'));

        $this->assertCount(2, $memberInsertStatements);
        foreach ($memberInsertStatements as $statement) {
            $this->assertStringContainsString('returning "id", "member_id"', $statement);
        }
        $this->assertSame([4000, 8], $memberInsertBindingCounts);
        $this->assertCount(2, $attendanceInsertStatements);
        $this->assertCount(0, $memberIdLookupStatements);
        $this->assertSame(501, Member::count());
        $this->assertSame(0, Member::where('member_id', 'OLD-REPLACE')->count());
        $this->assertSame('00001', Member::where('record_number', 1)->value('member_id'));
        $this->assertSame('00501', Member::where('record_number', 501)->value('member_id'));
        $replacementSession = AttendanceSession::where('is_active', true)->firstOrFail();
        $this->assertSame(1, AttendanceSession::count());
        $this->assertSame(501, AttendanceRecord::where('attendance_session_id', $replacementSession->id)->count());
        $this->assertSame(501, AttendanceRecord::whereNull('attendance_status')->count());
        $expectedMemberIds = array_map(
            static fn (int $number): string => sprintf('%05d', $number),
            range(1, 501),
        );
        $attendanceMemberIds = AttendanceRecord::query()
            ->join('members', 'members.id', '=', 'attendance_records.member_id')
            ->where('attendance_records.attendance_session_id', $replacementSession->id)
            ->orderBy('members.record_number')
            ->pluck('members.member_id')
            ->all();
        $this->assertSame($expectedMemberIds, $attendanceMemberIds);
        $this->assertFileDoesNotExist(storage_path('app/private/member-imports/'.$preview['token'].'.jsonl'));
    }

    public function test_replace_rejects_preview_modified_before_confirmation(): void
    {
        $existingMember = Member::create([
            'record_number' => 999,
            'member_id' => 'EXISTING',
            'name' => 'Existing Member',
            'status' => 'MIGS',
        ]);
        AttendanceRecord::create([
            'attendance_session_id' => $this->activeSession->id,
            'member_id' => $existingMember->id,
            'attendance_status' => 'present',
        ]);

        $this->inspectWorkbook($this->makeWorkbook([
            ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
            [1, 'NEW-1', 'Replacement Member', 'MIGS', null, null],
        ]), 'replace')->assertRedirect(route('dashboard'));
        $preview = session('member_import_preview');
        $previewPath = storage_path('app/private/member-imports/'.$preview['token'].'.jsonl');
        $contents = file_get_contents($previewPath);
        $modifiedContents = str_replace('Replacement Member', 'Tampered Member', $contents);
        $this->assertNotSame($contents, $modifiedContents);
        $this->assertNotFalse(file_put_contents($previewPath, $modifiedContents));

        $this->post(route('imports.replacement.confirm'), ['token' => $preview['token']])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('import_preview_expired', true);

        $this->assertSame(1, Member::count());
        $this->assertSame('EXISTING', Member::first()->member_id);
        $this->assertSame('present', AttendanceRecord::first()->attendance_status);
        $this->assertFileDoesNotExist($previewPath);
    }

    public function test_replace_rejects_preview_record_count_mismatch_before_transaction(): void
    {
        $existingMember = Member::create([
            'record_number' => 999,
            'member_id' => 'EXISTING',
            'name' => 'Existing Member',
            'status' => 'MIGS',
        ]);
        AttendanceRecord::create([
            'attendance_session_id' => $this->activeSession->id,
            'member_id' => $existingMember->id,
            'attendance_status' => 'present',
        ]);

        $this->inspectWorkbook($this->makeWorkbook([
            ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
            [1, 'NEW-1', 'Replacement Member', 'MIGS', null, null],
        ]), 'replace')->assertRedirect(route('dashboard'));
        $preview = session('member_import_preview');

        try {
            app(MemberImportService::class)->replaceFromPreview(
                $preview['token'],
                $preview['hash'],
                $preview['total_records'] + 1,
            );
            $this->fail('Replace must reject a preview count mismatch.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('token', $exception->errors());
        }

        $this->assertSame(1, Member::count());
        $this->assertSame('EXISTING', Member::first()->member_id);
        $this->assertSame('present', AttendanceRecord::first()->attendance_status);
        $this->assertFileExists(storage_path('app/private/member-imports/'.$preview['token'].'.jsonl'));
    }

    public function test_replace_rechecks_preview_integrity_while_streaming_batches(): void
    {
        $existingMember = Member::create([
            'record_number' => 999,
            'member_id' => 'EXISTING',
            'name' => 'Existing Member',
            'status' => 'MIGS',
        ]);
        AttendanceRecord::create([
            'attendance_session_id' => $this->activeSession->id,
            'member_id' => $existingMember->id,
            'attendance_status' => 'present',
        ]);

        $this->inspectWorkbook($this->makeWorkbook([
            ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
            [1, 'NEW-1', 'Replacement Member', 'MIGS', null, null],
        ]), 'replace')->assertRedirect(route('dashboard'));
        $preview = session('member_import_preview');
        $previewPath = storage_path('app/private/member-imports/'.$preview['token'].'.jsonl');
        $modified = false;

        DB::listen(static function ($query) use (&$modified, $previewPath): void {
            if ($modified || ! str_contains(strtolower($query->sql), 'from "attendance_sessions"')) {
                return;
            }

            $contents = file_get_contents($previewPath);
            if (! is_string($contents)) {
                throw new \RuntimeException('Unable to read the test preview.');
            }

            $modifiedContents = str_replace('Replacement Member', 'Tampered Member', $contents);
            if ($modifiedContents === $contents || file_put_contents($previewPath, $modifiedContents) === false) {
                throw new \RuntimeException('Unable to modify the test preview.');
            }

            $modified = true;
        });

        $this->post(route('imports.replacement.confirm'), ['token' => $preview['token']])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('import_preview_expired', true);

        $this->assertTrue($modified);
        $this->assertSame(1, Member::count());
        $this->assertSame('EXISTING', Member::first()->member_id);
        $this->assertSame(1, AttendanceSession::count());
        $this->assertSame($this->activeSession->id, AttendanceSession::first()->id);
        $this->assertSame('Default Attendance Session', AttendanceSession::first()->name);
        $this->assertSame(1, AttendanceRecord::count());
        $this->assertSame($this->activeSession->id, AttendanceRecord::first()->attendance_session_id);
        $this->assertSame('present', AttendanceRecord::first()->attendance_status);
        $this->assertFileDoesNotExist($previewPath);
    }

    public function test_append_all_rolls_back_bulk_updates_when_a_later_batch_fails(): void
    {
        config(['member_import.commit_batch_size' => 1]);
        $existing = Member::create([
            'record_number' => 1,
            'member_id' => 'BULK-UPDATE',
            'name' => 'Before',
            'status' => 'MIGS',
            'room_number' => 'Old Room',
            'remarks' => 'Old Remarks',
        ]);
        $existingId = $existing->id;
        AttendanceRecord::create([
            'attendance_session_id' => $this->activeSession->id,
            'member_id' => $existing->id,
            'attendance_status' => 'present',
        ]);
        $this->inspectWorkbook($this->makeWorkbook([
            ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
            [2, 'BULK-UPDATE', 'After', 'Non-MIGS', 'New Room', 'New Remarks'],
            [3, 'BULK-FAIL', 'Will Roll Back', 'MIGS', null, null],
        ]))->assertRedirect(route('dashboard'));
        $preview = session('member_import_preview');

        DB::statement(<<<'SQL'
            CREATE TRIGGER fail_later_append_attendance
            BEFORE INSERT ON attendance_records
            WHEN (SELECT member_id FROM members WHERE id = NEW.member_id) = 'BULK-FAIL'
            BEGIN
                SELECT RAISE(ABORT, 'simulated later append batch failure');
            END
            SQL);

        $this->post(route('imports.append_all'), [
            'token' => $preview['token'],
            'confirmed' => '1',
        ])->assertRedirect(route('dashboard'))->assertSessionHasErrors('file');

        $existing->refresh();
        $this->assertSame($existingId, $existing->id);
        $this->assertSame('Before', $existing->name);
        $this->assertSame('MIGS', $existing->status);
        $this->assertSame('Old Room', $existing->room_number);
        $this->assertSame(1, Member::count());
        $this->assertSame('present', AttendanceRecord::first()->attendance_status);
        $this->assertFileExists(storage_path('app/private/member-imports/'.$preview['token'].'.jsonl'));

        DB::statement('DROP TRIGGER fail_later_append_attendance');
        $this->post(route('imports.append_all'), [
            'token' => $preview['token'],
            'confirmed' => '1',
        ])->assertRedirect(route('dashboard'));

        $existing->refresh();
        $this->assertSame($existingId, $existing->id);
        $this->assertSame('After', $existing->name);
        $this->assertSame(2, Member::count());
        $this->assertSame(2, AttendanceRecord::count());
    }

    public function test_append_rolls_back_later_batch_failure_and_preserves_preview_for_retry(): void
    {
        $rows = [['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks']];
        for ($number = 1; $number <= 251; $number++) {
            $rows[] = [
                $number,
                "BULK-{$number}",
                "Member {$number}",
                'MIGS',
                null,
                null,
            ];
        }

        $this->inspectWorkbook($this->makeWorkbook($rows))->assertRedirect(route('dashboard'));
        $preview = session('member_import_preview');

        DB::statement(<<<'SQL'
            CREATE TRIGGER fail_last_attendance_insert
            BEFORE INSERT ON attendance_records
            WHEN (SELECT member_id FROM members WHERE id = NEW.member_id) = 'BULK-251'
            BEGIN
                SELECT RAISE(ABORT, 'simulated attendance insert failure');
            END
            SQL);

        $failed = $this->post(route('imports.append'), ['token' => $preview['token']]);
        $failed->assertRedirect(route('dashboard'))->assertSessionHasErrors('file');
        $this->assertSame(0, Member::count());
        $this->assertSame(0, AttendanceRecord::count());
        $this->assertFileExists(storage_path('app/private/member-imports/'.$preview['token'].'.jsonl'));

        DB::statement('DROP TRIGGER fail_last_attendance_insert');
        $retried = $this->post(route('imports.append'), ['token' => $preview['token']]);
        $retried->assertRedirect(route('dashboard'));
        $this->assertSame(251, Member::count());
        $this->assertSame(251, AttendanceRecord::count());
        $this->assertSame(251, AttendanceRecord::whereNull('attendance_status')->count());
        $this->assertFileDoesNotExist(storage_path('app/private/member-imports/'.$preview['token'].'.jsonl'));
    }

    public function test_replace_rolls_back_old_data_when_a_later_batch_fails(): void
    {
        config(['member_import.commit_batch_size' => 250]);

        $existingMember = Member::create([
            'record_number' => 1,
            'member_id' => 'EXISTING',
            'name' => 'Existing Member',
            'status' => 'MIGS',
            'room_number' => null,
            'remarks' => null,
        ]);
        $originalMemberAttributes = $existingMember->getAttributes();
        ksort($originalMemberAttributes);
        $originalSessionAttributes = $this->activeSession->fresh()->getAttributes();
        ksort($originalSessionAttributes);
        $originalAttendanceRecord = AttendanceRecord::create([
            'attendance_session_id' => $this->activeSession->id,
            'member_id' => $existingMember->id,
            'attendance_status' => 'present',
        ]);
        $originalAttendanceRecord->refresh();
        $originalAttendanceAttributes = $originalAttendanceRecord->getAttributes();
        ksort($originalAttendanceAttributes);

        $rows = [['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks']];
        for ($number = 1; $number <= 251; $number++) {
            $rows[] = [
                $number,
                "REPLACEMENT-{$number}",
                "Replacement Member {$number}",
                'Non-MIGS',
                null,
                null,
            ];
        }
        $this->inspectWorkbook($this->makeWorkbook($rows), 'replace')->assertRedirect(route('dashboard'));
        $preview = session('member_import_preview');

        DB::statement(<<<'SQL'
            CREATE TRIGGER fail_replacement_attendance_insert
            BEFORE INSERT ON attendance_records
            WHEN (SELECT member_id FROM members WHERE id = NEW.member_id) = 'REPLACEMENT-251'
            BEGIN
                SELECT RAISE(ABORT, 'simulated replacement attendance failure');
            END
            SQL);

        $failed = $this->post(route('imports.replacement.confirm'), ['token' => $preview['token']]);

        $failed->assertRedirect(route('dashboard'))->assertSessionHasErrors('file');
        $this->assertSame(1, Member::count());
        $this->assertSame('EXISTING', Member::first()->member_id);
        $restoredMemberAttributes = $existingMember->fresh()->getAttributes();
        ksort($restoredMemberAttributes);
        $this->assertSame($originalMemberAttributes, $restoredMemberAttributes);
        $this->assertSame(1, AttendanceRecord::count());
        $this->assertSame('present', AttendanceRecord::first()->attendance_status);
        $restoredAttendanceAttributes = $originalAttendanceRecord->fresh()->getAttributes();
        ksort($restoredAttendanceAttributes);
        $this->assertSame($originalAttendanceAttributes, $restoredAttendanceAttributes);
        $this->assertSame(1, AttendanceSession::count());
        $restoredSessionAttributes = $this->activeSession->fresh()->getAttributes();
        ksort($restoredSessionAttributes);
        $this->assertSame($originalSessionAttributes, $restoredSessionAttributes);
        $this->assertSame(0, Member::where('member_id', 'like', 'REPLACEMENT-%')->count());
        $this->assertFileExists(storage_path('app/private/member-imports/'.$preview['token'].'.jsonl'));
        $this->assertSame(0, DB::table('member_import_operations')
            ->where('preview_token', $preview['token'])
            ->where('operation', 'replacement')
            ->count());

        DB::statement('DROP TRIGGER fail_replacement_attendance_insert');
        $this->post(route('imports.replacement.confirm'), ['token' => $preview['token']])
            ->assertRedirect(route('dashboard'));
        $this->assertSame(251, Member::count());
        $this->assertSame(251, AttendanceRecord::count());
        $this->assertSame(1, AttendanceSession::count());
        $this->assertSame(1, DB::table('member_import_operations')
            ->where('preview_token', $preview['token'])
            ->where('operation', 'replacement')
            ->count());
    }

    public function test_attendance_update_persists_without_affecting_other_members(): void
    {
        $first = $this->createMember('0001', 'MIGS');
        $second = $this->createMember('0002', 'Non-MIGS');

        AttendanceRecord::create([
            'attendance_session_id' => $this->activeSession->id,
            'member_id' => $first->id,
            'attendance_status' => null,
        ]);
        AttendanceRecord::create([
            'attendance_session_id' => $this->activeSession->id,
            'member_id' => $second->id,
            'attendance_status' => 'absent',
        ]);

        $response = $this->patchJson(route('attendance.update', $first), [
            'attendance_status' => 'present',
            'version' => 0,
            'session_id' => $this->activeSession->id,
        ]);

        $response->assertOk()->assertJson([
            'member_id' => '0001',
            'attendance_status' => 'present',
        ]);
        $this->assertSame('present', AttendanceRecord::where('member_id', $first->id)->value('attendance_status'));
        $this->assertSame('absent', AttendanceRecord::where('member_id', $second->id)->value('attendance_status'));
    }

    public function test_invalid_attendance_status_is_rejected(): void
    {
        $member = $this->createMember('0001', 'MIGS');

        $this->patchJson(route('attendance.update', $member), [
            'attendance_status' => 'unknown',
            'version' => 0,
            'session_id' => $this->activeSession->id,
        ])->assertUnprocessable();
    }

    public function test_dashboard_totals_and_card_filters_and_search_are_combined(): void
    {
        $presentMigs = $this->createMember('001', 'MIGS');
        $absentMigs = $this->createMember('002', 'MIGS');
        $presentNon = $this->createMember('003', 'Non-MIGS');
        $unmarked = $this->createMember('004', 'Non-MIGS');

        foreach ([
            [$presentMigs, 'present'],
            [$absentMigs, 'absent'],
            [$presentNon, 'present'],
            [$unmarked, null],
        ] as [$member, $status]) {
            AttendanceRecord::create([
                'attendance_session_id' => $this->activeSession->id,
                'member_id' => $member->id,
                'attendance_status' => $status,
            ]);
        }

        $dashboard = $this->get(route('dashboard'));
        $dashboard->assertOk();
        $dashboard->assertViewHas('stats', [
            'present' => 2,
            'absent' => 1,
            'present_migs' => 1,
            'absent_migs' => 1,
            'present_non_migs' => 1,
            'absent_non_migs' => 0,
        ]);

        $filter = $this->get(route('dashboard', [
            'card' => 'present_migs',
            'search' => '001',
        ]));
        $filter->assertOk();
        $filter->assertSee('001');
        $filter->assertDontSee('002');

        $unmarkedFilter = $this->get(route('dashboard', ['attendance' => 'unmarked']));
        $unmarkedFilter->assertOk();
        $unmarkedFilter->assertSee('004');
    }

    public function test_attendance_export_includes_all_members_and_preserves_member_ids_as_text(): void
    {
        $startedAt = Carbon::parse('2026-11-30 23:45:00', config('app.timezone'));
        $this->activeSession->update(['started_at' => $startedAt]);

        $members = [];
        for ($number = 1; $number <= 30; $number++) {
            $members[] = $this->createMember(sprintf('%05d', $number), $number % 2 ? 'MIGS' : 'Non-MIGS');
        }

        foreach ([
            [$members[0], 'present'],
            [$members[1], 'absent'],
            [$members[2], null],
        ] as [$member, $status]) {
            AttendanceRecord::create([
                'attendance_session_id' => $this->activeSession->id,
                'member_id' => $member->id,
                'attendance_status' => $status,
            ]);
        }

        $memberCount = Member::count();
        $attendanceCount = AttendanceRecord::count();
        $membersBefore = Member::query()->orderBy('id')->get()->toArray();
        $attendanceBefore = AttendanceRecord::query()->orderBy('id')->get()->toArray();
        $sessionBefore = $this->activeSession->fresh()->toArray();

        $this->get(route('dashboard', [
            'search' => 'no-such-member',
            'status' => 'Non-MIGS',
            'attendance' => 'absent',
        ]))->assertOk()->assertSee('No members found.');

        $filename = 'attendance-default-attendance-session-'.$startedAt->format('Ymd-His').'.xlsx';
        $this->get(route('attendance.export'))->assertOk()->assertDownload($filename);

        $content = Excel::raw(
            new AttendanceSessionExport($this->activeSession->fresh()),
            \Maatwebsite\Excel\Excel::XLSX,
        );
        $path = tempnam(sys_get_temp_dir(), 'attendance-export');
        $this->assertIsString($path);
        file_put_contents($path, $content);

        try {
            $spreadsheet = IOFactory::load($path);
            $sheet = $spreadsheet->getActiveSheet();

            $this->assertSame('Session name', $sheet->getCell('A1')->getValue());
            $this->assertSame('Default Attendance Session', $sheet->getCell('B1')->getValue());
            $this->assertSame('Session date/time', $sheet->getCell('A2')->getValue());
            $this->assertSame($startedAt->format('Y-m-d H:i:s T'), $sheet->getCell('B2')->getValue());
            $this->assertSame([
                'No. / Record Number',
                'MemberID',
                'Name',
                'Status',
                'Room No.',
                'Remarks',
                'Attendance',
            ], $sheet->rangeToArray('A4:G4')[0]);
            $this->assertSame('00001', $sheet->getCell('B5')->getValue());
            $this->assertSame(DataType::TYPE_STRING, $sheet->getCell('B5')->getDataType());
            $this->assertSame('Present', $sheet->getCell('G5')->getValue());
            $this->assertSame('Absent', $sheet->getCell('G6')->getValue());
            $this->assertSame('Unmarked', $sheet->getCell('G7')->getValue());
            $this->assertSame('00030', $sheet->getCell('B34')->getValue());
            $this->assertSame(34, $sheet->getHighestRow());
            $spreadsheet->disconnectWorksheets();
        } finally {
            unlink($path);
        }

        $this->assertSame($memberCount, Member::count());
        $this->assertSame($attendanceCount, AttendanceRecord::count());
        $this->assertSame(1, AttendanceSession::count());
        $this->assertSame($membersBefore, Member::query()->orderBy('id')->get()->toArray());
        $this->assertSame($attendanceBefore, AttendanceRecord::query()->orderBy('id')->get()->toArray());
        $this->assertSame($sessionBefore, $this->activeSession->fresh()->toArray());
    }

    public function test_attendance_export_failure_does_not_clear_any_records(): void
    {
        $member = $this->createMember('00001', 'MIGS');
        AttendanceRecord::create([
            'attendance_session_id' => $this->activeSession->id,
            'member_id' => $member->id,
            'attendance_status' => 'present',
        ]);

        Excel::shouldReceive('download')
            ->once()
            ->andThrow(new \RuntimeException('simulated export failure'));

        $this->get(route('attendance.export'))->assertServerError();

        $this->assertSame(1, AttendanceSession::count());
        $this->assertSame(1, Member::count());
        $this->assertSame(1, AttendanceRecord::count());
    }

    public function test_clear_requires_server_confirmation_and_deletes_all_session_data(): void
    {
        $member = $this->createMember('00001', 'MIGS');
        $historicalSession = AttendanceSession::create([
            'name' => 'Historical Session',
            'is_active' => false,
        ]);
        foreach ([$this->activeSession, $historicalSession] as $session) {
            AttendanceRecord::create([
                'attendance_session_id' => $session->id,
                'member_id' => $member->id,
                'attendance_status' => 'present',
            ]);
        }

        $dashboard = $this->get(route('dashboard'))
            ->assertOk()
            ->assertSee('The current attendance session.')
            ->assertSee('All attendance records, including historical records from other sessions.')
            ->assertSee('All existing member records.')
            ->assertSee('Download and retain the exported Excel report before proceeding.')
            ->assertSee('name="confirm_clear" value="0"', false)
            ->assertSee('name="clear_token"', false)
            ->assertSee('Cancel');
        $clearToken = $this->extractClearConfirmationToken($dashboard);

        $this->from(route('dashboard'))
            ->post(route('attendance.clear'), [
                'confirm_clear' => '0',
                'clear_token' => $clearToken,
            ])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHasErrors('confirm_clear');
        $this->assertSame(2, AttendanceSession::count());
        $this->assertSame(1, Member::count());
        $this->assertSame(2, AttendanceRecord::count());

        $this->post(route('attendance.clear'), [
            'confirm_clear' => '1',
            'clear_token' => $clearToken,
        ])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('success');

        $this->assertSame(0, AttendanceSession::count());
        $this->assertSame(0, Member::count());
        $this->assertSame(0, AttendanceRecord::count());

        $this->post(route('attendance.clear'), [
            'confirm_clear' => '1',
            'clear_token' => $clearToken,
        ])->assertRedirect(route('dashboard'))
            ->assertSessionHasErrors('clear_token');
        $this->assertSame(0, AttendanceSession::count());
        $this->assertSame(0, Member::count());
        $this->assertSame(0, AttendanceRecord::count());
    }

    public function test_failed_clear_rolls_back_sessions_members_and_attendance(): void
    {
        $member = $this->createMember('00001', 'MIGS');
        AttendanceRecord::create([
            'attendance_session_id' => $this->activeSession->id,
            'member_id' => $member->id,
            'attendance_status' => 'present',
        ]);
        $clearToken = $this->clearConfirmationToken();

        DB::statement(<<<'SQL'
            CREATE TRIGGER fail_attendance_session_clear
            BEFORE DELETE ON attendance_sessions
            BEGIN
                SELECT RAISE(ABORT, 'simulated clear failure');
            END
            SQL);

        $this->from(route('dashboard'))
            ->post(route('attendance.clear'), [
                'confirm_clear' => '1',
                'clear_token' => $clearToken,
            ])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHasErrors('confirm_clear');

        $this->assertSame(1, AttendanceSession::count());
        $this->assertSame(1, Member::count());
        $this->assertSame(1, AttendanceRecord::count());
        $this->assertSame('present', AttendanceRecord::first()->attendance_status);

        DB::statement('DROP TRIGGER fail_attendance_session_clear');

        $this->post(route('attendance.clear'), [
            'confirm_clear' => '1',
            'clear_token' => $clearToken,
        ])->assertRedirect(route('dashboard'))
            ->assertSessionHas('success');
        $this->assertSame(0, AttendanceSession::count());
        $this->assertSame(0, Member::count());
        $this->assertSame(0, AttendanceRecord::count());
    }

    public function test_cleared_dashboard_stays_empty_until_valid_worksheet_import_creates_a_fresh_session(): void
    {
        $this->post(route('attendance.clear'), [
            'confirm_clear' => '1',
            'clear_token' => $this->clearConfirmationToken(),
        ])
            ->assertRedirect(route('dashboard'));

        $this->assertSame(0, AttendanceSession::count());
        $this->assertSame(0, Member::count());
        $this->assertSame(0, AttendanceRecord::count());

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertSee('There is no active attendance session.')
            ->assertSee('No members found.')
            ->assertDontSee('attendance-controls')
            ->assertDontSee('name="attendance"', false)
            ->assertDontSee('<a class="stat-card', false);
        $this->assertNull(AttendanceSession::where('is_active', true)->first());

        $response = $this->importWorkbook($this->makeWorkbook([
            ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
            [1, '00042', 'New Member', 'MIGS', 'R1', ''],
        ]));

        $response->assertRedirect(route('dashboard'));
        $session = AttendanceSession::where('is_active', true)->first();
        $this->assertNotNull($session);
        $this->assertSame('Default Attendance Session', $session->name);
        $this->assertNotNull($session->started_at);
        $this->assertSame(1, Member::count());
        $this->assertSame(1, AttendanceRecord::count());
        $this->assertNull(AttendanceRecord::first()->attendance_status);
    }

    public function test_old_clear_confirmation_is_rejected_after_an_import(): void
    {
        $existing = $this->createMember('EXISTING', 'MIGS');
        AttendanceRecord::create([
            'attendance_session_id' => $this->activeSession->id,
            'member_id' => $existing->id,
            'attendance_status' => 'present',
        ]);
        $clearToken = $this->clearConfirmationToken();

        $this->importWorkbook($this->makeWorkbook([
            ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
            [2, 'IMPORTED', 'Imported Member', 'Non-MIGS', 'R2', ''],
        ]))->assertRedirect(route('dashboard'));

        $this->post(route('attendance.clear'), [
            'confirm_clear' => '1',
            'clear_token' => $clearToken,
        ])->assertRedirect(route('dashboard'))
            ->assertSessionHasErrors('clear_token');

        $this->assertSame(2, Member::count());
        $this->assertSame(2, AttendanceRecord::count());
        $this->assertSame(1, AttendanceSession::count());
    }

    public function test_old_clear_confirmation_is_rejected_after_attendance_changes(): void
    {
        $member = $this->createMember('00001', 'MIGS');
        $record = AttendanceRecord::create([
            'attendance_session_id' => $this->activeSession->id,
            'member_id' => $member->id,
            'attendance_status' => null,
        ]);
        $clearToken = $this->clearConfirmationToken();

        $this->patch(route('attendance.update', $member), [
            'attendance_status' => 'absent',
            'version' => 0,
            'session_id' => $this->activeSession->id,
        ])->assertOk();

        $this->post(route('attendance.clear'), [
            'confirm_clear' => '1',
            'clear_token' => $clearToken,
        ])->assertRedirect(route('dashboard'))
            ->assertSessionHasErrors('clear_token');

        $this->assertSame(1, Member::count());
        $this->assertSame(1, AttendanceRecord::count());
        $this->assertSame('absent', $record->fresh()->attendance_status);
        $this->assertSame(1, AttendanceSession::count());
    }

    public function test_new_clear_confirmation_works_after_a_successful_clear(): void
    {
        $member = $this->createMember('FIRST', 'MIGS');
        AttendanceRecord::create([
            'attendance_session_id' => $this->activeSession->id,
            'member_id' => $member->id,
            'attendance_status' => 'present',
        ]);

        $this->post(route('attendance.clear'), [
            'confirm_clear' => '1',
            'clear_token' => $this->clearConfirmationToken(),
        ])->assertRedirect(route('dashboard'))
            ->assertSessionHas('success');

        $this->importWorkbook($this->makeWorkbook([
            ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
            [1, 'SECOND', 'Second Member', 'MIGS', 'R1', ''],
        ]))->assertRedirect(route('dashboard'));

        $this->post(route('attendance.clear'), [
            'confirm_clear' => '1',
            'clear_token' => $this->clearConfirmationToken(),
        ])->assertRedirect(route('dashboard'))
            ->assertSessionHas('success');

        $this->assertSame(0, AttendanceSession::count());
        $this->assertSame(0, Member::count());
        $this->assertSame(0, AttendanceRecord::count());
    }

    public function test_clearing_an_empty_register_is_safe(): void
    {
        $this->post(route('attendance.clear'), [
            'confirm_clear' => '1',
            'clear_token' => $this->clearConfirmationToken(),
        ])->assertRedirect(route('dashboard'))
            ->assertSessionHas('success');

        $this->assertSame(0, AttendanceSession::count());
        $this->assertSame(0, Member::count());
        $this->assertSame(0, AttendanceRecord::count());
    }

    public function test_attendance_session_seeder_invalidates_clear_confirmation_when_sessions_change(): void
    {
        $historicalSession = AttendanceSession::create([
            'name' => 'Historical Session',
            'is_active' => true,
        ]);
        $clearToken = $this->clearConfirmationToken();

        $this->seed(AttendanceSessionSeeder::class);

        $this->assertFalse($historicalSession->fresh()->is_active);
        $this->assertTrue($this->activeSession->fresh()->is_active);
        $this->assertSame(1, AttendanceSession::where('is_active', true)->count());

        $this->post(route('attendance.clear'), [
            'confirm_clear' => '1',
            'clear_token' => $clearToken,
        ])->assertRedirect(route('dashboard'))
            ->assertSessionHasErrors('clear_token');

        $this->assertSame(2, AttendanceSession::count());
    }

    public function test_attendance_session_seeder_does_not_invalidate_confirmation_when_nothing_changes(): void
    {
        $clearToken = $this->clearConfirmationToken();

        $this->seed(AttendanceSessionSeeder::class);

        $this->post(route('attendance.clear'), [
            'confirm_clear' => '1',
            'clear_token' => $clearToken,
        ])->assertRedirect(route('dashboard'))
            ->assertSessionHas('success');

        $this->assertSame(0, AttendanceSession::count());
        $this->assertSame(0, Member::count());
        $this->assertSame(0, AttendanceRecord::count());
    }

    public function test_overlapping_clear_submission_cannot_reuse_confirmation(): void
    {
        $member = $this->createMember('00001', 'MIGS');
        AttendanceRecord::create([
            'attendance_session_id' => $this->activeSession->id,
            'member_id' => $member->id,
            'attendance_status' => 'present',
        ]);
        $clearToken = $this->clearConfirmationToken();
        $overlappingResponse = null;
        $overlappingRejected = false;
        $submittedOverlappingRequest = false;

        DB::listen(function ($query) use (
            &$overlappingResponse,
            &$overlappingRejected,
            &$submittedOverlappingRequest,
            $clearToken,
        ): void {
            if ($submittedOverlappingRequest
                || ! preg_match('/^\s*delete\b/i', $query->sql)
                || ! str_contains($query->sql, 'attendance_records')) {
                return;
            }

            $submittedOverlappingRequest = true;
            $overlappingResponse = $this->post(route('attendance.clear'), [
                'confirm_clear' => '1',
                'clear_token' => $clearToken,
            ]);
            $overlappingResponse->assertRedirect(route('dashboard'))
                ->assertSessionHasErrors('clear_token');
            $overlappingRejected = true;
        });

        $this->post(route('attendance.clear'), [
            'confirm_clear' => '1',
            'clear_token' => $clearToken,
        ])->assertRedirect(route('dashboard'))
            ->assertSessionHas('success');

        $this->assertTrue($submittedOverlappingRequest);
        $this->assertTrue($overlappingRejected);
        $this->assertNotNull($overlappingResponse);
        $this->assertSame(0, AttendanceSession::count());
        $this->assertSame(0, Member::count());
        $this->assertSame(0, AttendanceRecord::count());
    }

    public function test_overlapping_workbook_inspection_is_rejected_and_preserves_the_existing_preview(): void
    {
        $rows = [
            ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
            [1, '00001', 'Existing Member', 'MIGS', null, 'Updated'],
        ];

        $this->inspectWorkbook($this->makeWorkbook($rows))->assertRedirect(route('dashboard'));
        $existingPreview = session('member_import_preview');
        $this->assertIsArray($existingPreview);

        $this->assertInspectionLockIsAvailable();

        $inspection = app(MemberImportInspectionLock::class);
        $this->assertTrue($inspection->acquire());

        try {
            $this->post(route('imports.inspect'), [
                'file' => $this->makeWorkbook($rows),
                'mode' => 'append',
            ])->assertRedirect()
                ->assertSessionHasErrors('file');

            $this->assertSame($existingPreview['token'], session('member_import_preview')['token']);
        } finally {
            $inspection->release();
        }

        $this->assertInspectionLockIsAvailable();
        $this->inspectWorkbook($this->makeWorkbook($rows))->assertRedirect(route('dashboard'));
        $this->assertNotSame($existingPreview['token'], session('member_import_preview')['token']);
        $this->assertInspectionLockIsAvailable();
    }

    public function test_inspection_lock_is_released_after_a_failure_and_a_later_inspection_succeeds(): void
    {
        $rows = [
            ['No.', 'MemberID', 'Name', 'Status', 'Room No.', 'Remarks'],
            [1, '00001', 'Existing Member', 'MIGS', null, 'Updated'],
        ];
        $realImports = app(MemberImportService::class);
        $inspectionAttempt = 0;
        $failingImports = \Mockery::mock(MemberImportService::class);
        $failingImports->shouldReceive('discoverWorksheets')
            ->twice()
            ->andReturnUsing(function ($file) use ($realImports, &$inspectionAttempt): array {
                if ($inspectionAttempt++ === 0) {
                    throw new \RuntimeException('Simulated workbook inspection failure.');
                }

                return $realImports->discoverWorksheets($file);
            });
        $failingImports->shouldReceive('previewWorksheet')
            ->once()
            ->andReturnUsing(function (...$arguments) use ($realImports): array {
                return $realImports->previewWorksheet(...$arguments);
            });
        $this->app->instance(MemberImportService::class, $failingImports);

        $this->post(route('imports.inspect'), [
            'file' => $this->makeWorkbook($rows),
            'mode' => 'append',
        ])->assertStatus(500);

        $this->assertInspectionLockIsAvailable();

        $this->inspectWorkbook($this->makeWorkbook($rows))->assertRedirect(route('dashboard'));
        $this->assertIsArray(session('member_import_preview'));
        $this->assertInspectionLockIsAvailable();
    }

    private function assertInspectionLockIsAvailable(): void
    {
        $inspection = app(MemberImportInspectionLock::class);
        $acquired = $inspection->acquire();
        if ($acquired) {
            $inspection->release();
        }

        $this->assertTrue($acquired);
    }

    private function clearConfirmationToken(): string
    {
        return $this->extractClearConfirmationToken($this->get(route('dashboard'))->assertOk());
    }

    private function extractClearConfirmationToken($response): string
    {
        $matches = [];
        $this->assertSame(
            1,
            preg_match('/name="clear_token" value="([a-f0-9-]{36})"/i', $response->getContent(), $matches),
        );

        return $matches[1];
    }

    private function createMember(string $memberId, string $status): Member
    {
        return Member::create([
            'record_number' => Member::count() + 1,
            'member_id' => $memberId,
            'name' => "Member {$memberId}",
            'status' => $status,
            'room_number' => null,
            'remarks' => null,
        ]);
    }

    private function inspectWorkbook(UploadedFile $file, string $mode = 'append')
    {
        $response = $this->post(route('imports.inspect'), [
            'file' => $file,
            'mode' => $mode,
        ]);

        $preview = session('member_import_preview');
        if (is_array($preview) && isset($preview['token'])) {
            $this->previewTokensToClean[] = $preview['token'];
        }

        $discovery = session('member_import_discovery');
        if (is_array($discovery) && isset($discovery['upload_token'])) {
            $this->stagedTokensToClean[] = $discovery['upload_token'];
        }

        return $response;
    }

    private function importWorkbook(UploadedFile $file, string $mode = 'append')
    {
        $response = $this->inspectWorkbook($file, $mode);
        $preview = session('member_import_preview');

        if (! is_array($preview) || ! $preview['can_commit']) {
            return $response;
        }

        $route = $mode === 'replace' ? 'imports.replacement.confirm' : 'imports.append';

        return $this->post(route($route), ['token' => $preview['token']]);
    }

    private function storedPreviewRows(string $token): array
    {
        $path = storage_path('app/private/member-imports/'.$token.'.jsonl');
        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

        return array_map(
            static fn (string $line): array => json_decode($line, true, 512, JSON_THROW_ON_ERROR),
            $lines,
        );
    }

    private function previewWriterRow(int $excelRow, string $memberId, array $issues = []): array
    {
        return [
            'excel_row' => $excelRow,
            'member_id' => $memberId,
            'issues' => $issues,
            'record' => [],
        ];
    }

    private function makeWorkbook(
        array $rows,
        array $formulas = [],
        bool $preCalculateFormulas = true,
        string $worksheetName = 'Members',
        int $startRow = 1,
    ): UploadedFile {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle($worksheetName);
        $sheet->fromArray($rows, null, 'A'.$startRow);

        foreach ($formulas as $coordinate => $formula) {
            $sheet->setCellValue($coordinate, $formula);
        }

        return $this->saveWorkbook($spreadsheet, $preCalculateFormulas);
    }

    private function makeWorkbookWithSheets(array $worksheets): UploadedFile
    {
        $spreadsheet = new Spreadsheet;
        $firstWorksheet = true;

        foreach ($worksheets as $worksheetName => $rows) {
            $sheet = $firstWorksheet ? $spreadsheet->getActiveSheet() : $spreadsheet->createSheet();
            $sheet->setTitle($worksheetName);
            $sheet->fromArray($rows, null, 'A1');
            $firstWorksheet = false;
        }

        return $this->saveWorkbook($spreadsheet);
    }

    private function saveWorkbook(Spreadsheet $spreadsheet, bool $preCalculateFormulas = true): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'vrams') ?: sys_get_temp_dir().'/vrams.xlsx';
        $writer = new Xlsx($spreadsheet);
        $writer->setPreCalculateFormulas($preCalculateFormulas);
        $writer->save($path);
        $spreadsheet->disconnectWorksheets();

        return new UploadedFile($path, 'members.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }

    private function setCachedFormulaValue(UploadedFile $file, string $coordinate, string $value): void
    {
        $archive = new \ZipArchive;
        $this->assertSame(true, $archive->open($file->getRealPath()));

        $entry = 'xl/worksheets/sheet1.xml';
        $xml = $archive->getFromName($entry);
        $this->assertIsString($xml);

        $pattern = '/(<c\b(?=[^>]*\br="'.preg_quote($coordinate, '/').'")[^>]*>)(.*?)(<\/c>)/s';
        $updatedXml = preg_replace_callback($pattern, static function (array $matches) use ($value): string {
            $cellContent = preg_replace('/<v(?:\s[^>]*)?>.*?<\/v>|<v\s*\/>/s', '', $matches[2]);

            return $matches[1].$cellContent.'<v>'.$value.'</v>'.$matches[3];
        }, $xml, 1, $count);

        $this->assertSame(1, $count);
        $this->assertIsString($updatedXml);
        $this->assertSame(true, $archive->addFromString($entry, $updatedXml));
        $archive->close();
    }
}
