<?php

namespace App\Http\Controllers;

use App\Models\Member;
use App\Services\MemberImportPreviewStore;
use App\Services\MemberImportService;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class MemberImportController extends Controller
{
    private const DISCOVERY_SESSION_KEY = 'member_import_discovery';

    private const PREVIEW_SESSION_KEY = 'member_import_preview';

    private const PREVIEW_SEARCH_SESSION_KEY = 'member_import_preview_search';

    private const DUPLICATE_DECISIONS_SESSION_KEY = 'member_import_duplicate_decisions';

    private const DUPLICATE_INDEX_SESSION_KEY = 'member_import_duplicate_index';

    private const STAGING_DIRECTORY = 'app/private/member-imports';

    public function __construct(
        private MemberImportService $imports,
        private MemberImportPreviewStore $previewStore,
    ) {}

    public function inspect(Request $request)
    {
        $validated = $request->validate([
            'file' => ['required', 'file', 'mimes:xlsx', 'max:10240'],
            'mode' => ['required', 'in:append,replace'],
        ], [
            'file.max' => 'The Excel file must not exceed 10 MB.',
            'file.mimes' => 'Only .xlsx Excel files are accepted.',
        ]);

        $this->clearDiscovery($request);
        $this->clearPreview($request);
        $request->session()->forget(self::PREVIEW_SEARCH_SESSION_KEY);
        $request->session()->forget(self::DUPLICATE_DECISIONS_SESSION_KEY);
        $request->session()->forget(self::DUPLICATE_INDEX_SESSION_KEY);
        $this->previewStore->cleanupExpired();

        $discovery = $this->imports->discoverWorksheets($request->file('file'));
        if (count($discovery['candidates']) === 1) {
            $preview = $this->imports->previewWorksheet(
                $request->file('file'),
                $discovery['candidates'][0],
                $validated['mode'],
            );
            $this->storePreview($request, $preview);

            return redirect()->route('dashboard');
        }

        $state = [
            'mode' => $validated['mode'],
            'candidates' => $discovery['candidates'],
            'worksheets' => $discovery['worksheets'],
            'message' => $discovery['candidates'] === []
                ? 'No worksheet contains all six required headers exactly once.'
                : null,
        ];

        if (count($discovery['candidates']) > 1) {
            $token = (string) Str::uuid();
            $directory = storage_path(self::STAGING_DIRECTORY);
            File::ensureDirectoryExists($directory);
            $request->file('file')->move($directory, $token.'.xlsx');
            $state['upload_token'] = $token;
        }

        $request->session()->put(self::DISCOVERY_SESSION_KEY, $state);

        return redirect()->route('dashboard');
    }

    public function selectWorksheet(Request $request)
    {
        $correlationId = (string) Str::uuid();
        $timingContext = ['correlation_id' => $correlationId];
        $controllerStartedAt = hrtime(true);
        $requestStartedAt = $request->server('REQUEST_TIME_FLOAT');
        try {
            $selectionStartedAt = hrtime(true);
            $state = $request->session()->get(self::DISCOVERY_SESSION_KEY);
            if (! is_array($state) || ! isset($state['upload_token'], $state['candidates'])) {
                throw ValidationException::withMessages([
                    'file' => 'The worksheet selection expired. Please upload the workbook again.',
                ]);
            }

            $validated = $request->validate([
                'candidate' => ['required', 'integer', 'min:0'],
            ]);
            $candidate = $state['candidates'][$validated['candidate']] ?? null;
            if (! is_array($candidate)) {
                throw ValidationException::withMessages([
                    'file' => 'The selected worksheet is not one of the detected candidates.',
                ]);
            }

            $token = $state['upload_token'];
            $path = $this->stagedPath($token);
            if (! is_file($path)) {
                $request->session()->forget(self::DISCOVERY_SESSION_KEY);
                throw ValidationException::withMessages([
                    'file' => 'The staged workbook expired. Please upload it again.',
                ]);
            }

            if (is_string($state['mode'] ?? null) && in_array($state['mode'], ['append', 'replace'], true)) {
                $timingContext['mode'] = $state['mode'];
            }

            Log::info('member_import.worksheet_select_timing', array_merge($timingContext, [
                'stage' => 'staged_workbook_and_selection_retrieval',
                'event' => 'complete',
                'elapsed_ms' => round((hrtime(true) - $selectionStartedAt) / 1_000_000, 3),
            ]));

            try {
                $preview = $this->imports->previewWorksheet(
                    $path,
                    $candidate,
                    $state['mode'],
                    measurePerformance: true,
                    timingCorrelationId: $correlationId,
                );
            } finally {
                $this->removeStagedUpload($token);
                $request->session()->forget(self::DISCOVERY_SESSION_KEY);
            }

            $this->storePreview($request, $preview);

            return redirect()->route('dashboard');
        } finally {
            $requestElapsedMs = is_numeric($requestStartedAt)
                ? (microtime(true) - (float) $requestStartedAt) * 1000
                : (hrtime(true) - $controllerStartedAt) / 1_000_000;

            Log::info('member_import.worksheet_select_timing', array_merge($timingContext, [
                'stage' => 'total_request_processing',
                'elapsed_ms' => round($requestElapsedMs, 3),
                'timing_scope' => is_numeric($requestStartedAt) ? 'php_request' : 'controller_action',
            ]));
        }
    }

    public function confirmAppend(Request $request)
    {
        $preview = $this->previewForCommit($request, 'append', true);
        if (($preview['append_validated_completed'] ?? false) === true) {
            throw ValidationException::withMessages([
                'token' => 'Validated records from this preview have already been appended.',
            ]);
        }
        $hasReviewDuplicates = $this->previewStore->duplicateCount($preview['token']) > 0;
        try {
            $summary = $this->imports->appendValidatedFromPreview(
                $preview['token'],
                $preview['hash'],
                $preview['total_records'],
            );
        } catch (QueryException $exception) {
            report($exception);
            throw ValidationException::withMessages([
                'file' => 'The database rejected an import batch. No records were committed, and the preview is available to retry.',
            ]);
        }
        if ($hasReviewDuplicates) {
            $preview['append_validated_completed'] = true;
            $preview['append_validated_summary'] = $summary;
            $request->session()->put(self::PREVIEW_SESSION_KEY, $preview);
        } else {
            $this->clearPreview($request);
        }

        return redirect()->route('dashboard')
            ->with('success', 'Append Validated Records completed.')
            ->with('append_summary', $summary);
    }

    public function confirmAppendAll(Request $request)
    {
        $validated = $request->validate([
            'token' => ['required', 'string'],
            'confirmed' => ['required', 'in:1'],
        ]);
        $preview = $this->previewForCommit($request, 'append');
        if (($preview['invalid_records'] ?? 0) > 0) {
            throw ValidationException::withMessages([
                'file' => 'Append All is blocked because invalid records or duplicate workbook MemberIDs must be resolved or excluded before this operation can proceed.',
            ]);
        }

        try {
            $recordCount = $this->imports->appendFromPreview(
                $preview['token'],
                $preview['hash'],
                $preview['total_records'],
                [],
                true,
            );
        } catch (QueryException $exception) {
            report($exception);
            throw ValidationException::withMessages([
                'file' => 'The database rejected an import batch. No records were committed, and the preview is available to retry.',
            ]);
        }
        $this->clearPreview($request);

        return redirect()->route('dashboard')->with('success', $recordCount.' valid member records processed successfully.');
    }

    public function duplicateReview(Request $request)
    {
        $preview = $request->session()->get(self::PREVIEW_SESSION_KEY);
        if (! is_array($preview)
            || ($preview['mode'] ?? null) !== 'append'
            || ($preview['complete'] ?? false) !== true) {
            throw ValidationException::withMessages([
                'token' => 'The duplicate review preview is invalid or expired.',
            ]);
        }

        $count = $this->previewStore->duplicateCount($preview['token']);
        $decisions = $request->session()->get(self::DUPLICATE_DECISIONS_SESSION_KEY, []);
        $resolvedCount = is_array($decisions)
            ? count(array_filter($decisions, static fn ($decision): bool => in_array($decision, ['incoming', 'existing'], true)))
            : 0;

        if ($count === 0 || $resolvedCount >= $count) {
            return redirect()->route('dashboard');
        }

        $index = max(0, min($count - 1, (int) $request->query('index', $request->session()->get(self::DUPLICATE_INDEX_SESSION_KEY, 0))));
        $request->session()->put(self::DUPLICATE_INDEX_SESSION_KEY, $index);
        $duplicate = $this->previewStore->duplicateAt($preview['token'], $index);
        if (! is_array($duplicate)) {
            throw ValidationException::withMessages([
                'token' => 'The duplicate review record could not be loaded.',
            ]);
        }

        return response()->view('duplicate-review', [
            'duplicate' => $duplicate,
            'index' => $index,
            'count' => $count,
            'resolvedCount' => $resolvedCount,
            'previewToken' => $preview['token'],
            'decisions' => is_array($decisions) ? $decisions : [],
        ]);
    }

    public function resolveDuplicate(Request $request)
    {
        $validated = $request->validate([
            'token' => ['required', 'string'],
            'member_id' => ['required', 'string'],
            'decision' => ['required', 'in:incoming,existing'],
            'index' => ['required', 'integer', 'min:0'],
        ]);

        $preview = $this->previewForCommit($request, 'append', true);
        if (! hash_equals((string) $preview['token'], $validated['token'])) {
            throw ValidationException::withMessages([
                'token' => 'The duplicate review preview changed. Please inspect the workbook again.',
            ]);
        }

        $duplicate = $this->previewStore->duplicateAt($preview['token'], $validated['index']);
        if (! is_array($duplicate)
            || ($duplicate['record']['member_id'] ?? null) !== $validated['member_id']) {
            throw ValidationException::withMessages([
                'token' => 'The duplicate review record changed. Please refresh the review and try again.',
            ]);
        }

        if ($validated['decision'] === 'incoming') {
            $record = $duplicate['record'];
            try {
                DB::transaction(function () use ($record): void {
                    $member = Member::query()
                        ->where('member_id', $record['member_id'])
                        ->lockForUpdate()
                        ->first();
                    if ($member === null) {
                        throw ValidationException::withMessages([
                            'file' => "MemberID '{$record['member_id']}' no longer exists. Refresh the preview before resolving this duplicate.",
                        ]);
                    }

                    $member->fill([
                        'record_number' => $record['record_number'],
                        'member_id' => $record['member_id'],
                        'name' => $record['name'],
                        'status' => $record['status'],
                        'room_number' => $record['room_number'],
                        'remarks' => $record['remarks'],
                    ])->save();
                });
            } catch (QueryException $exception) {
                report($exception);
                throw ValidationException::withMessages([
                    'file' => 'The database could not update this reviewed member. No changes were saved.',
                ]);
            }
        }

        $decisions = $request->session()->get(self::DUPLICATE_DECISIONS_SESSION_KEY, []);
        $decisions = is_array($decisions) ? $decisions : [];
        $decisions[$validated['member_id']] = $validated['decision'];
        $request->session()->put(self::DUPLICATE_DECISIONS_SESSION_KEY, $decisions);
        $request->session()->put(self::DUPLICATE_INDEX_SESSION_KEY, $validated['index']);

        $count = $this->previewStore->duplicateCount($preview['token']);
        $resolvedCount = count(array_filter(
            $decisions,
            static fn ($decision): bool => in_array($decision, ['incoming', 'existing'], true),
        ));
        if ($count === 0 || $resolvedCount >= $count) {
            return redirect()->route('dashboard');
        }

        $nextIndex = min($count - 1, $validated['index'] + 1);

        return redirect()->route('imports.duplicates', ['index' => $nextIndex]);
    }

    public function confirmReplacement(Request $request)
    {
        $preview = $this->previewForCommit($request, 'replace', verifyFileHash: false);
        try {
            $recordCount = $this->imports->replaceFromPreview(
                $preview['token'],
                $preview['hash'],
                $preview['total_records'],
            );
        } catch (QueryException $exception) {
            report($exception);
            throw ValidationException::withMessages([
                'file' => 'The database rejected an import batch. No records were committed, and the preview is available to retry.',
            ]);
        }
        $this->clearPreview($request);

        return redirect()->route('dashboard')->with(
            'success',
            $recordCount.' members replaced successfully.',
        );
    }

    public function cancel(Request $request)
    {
        $this->clearDiscovery($request);
        $this->clearPreview($request);
        $request->session()->forget(self::PREVIEW_SEARCH_SESSION_KEY);

        return redirect()->route('dashboard');
    }

    public function searchPreview(Request $request)
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'clear_search' => ['sometimes', 'in:1'],
        ]);

        if (isset($validated['clear_search'])) {
            $request->session()->forget(self::PREVIEW_SEARCH_SESSION_KEY);
        } else {
            $request->session()->put(
                self::PREVIEW_SEARCH_SESSION_KEY,
                trim((string) ($validated['search'] ?? '')),
            );
        }

        return redirect()->route('dashboard');
    }

    /**
     * @param  array<string, mixed>  $preview
     */
    private function storePreview(Request $request, array $preview): void
    {
        if (($preview['complete'] ?? false) !== true
            || ! is_string($preview['token'] ?? null)
            || ! is_string($preview['hash'] ?? null)) {
            throw ValidationException::withMessages([
                'file' => 'The workbook preview did not complete. Please inspect the workbook again.',
            ]);
        }

        try {
            $preview['existing_count'] = $preview['mode'] === 'replace' ? Member::count() : null;
            $request->session()->put(self::PREVIEW_SESSION_KEY, $preview);
        } catch (\Throwable $exception) {
            $this->previewStore->delete($preview['token']);
            throw $exception;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function previewForCommit(
        Request $request,
        string $mode,
        bool $allowInvalidAppend = false,
        bool $verifyFileHash = true,
    ): array {
        $request->validate([
            'token' => ['required', 'string'],
        ]);

        $preview = $request->session()->get(self::PREVIEW_SESSION_KEY);
        if (! is_array($preview)
            || ! hash_equals((string) ($preview['token'] ?? ''), (string) $request->input('token'))
            || ($preview['mode'] ?? null) !== $mode
            || ($preview['complete'] ?? false) !== true
            || ! is_int($preview['total_records'] ?? null)) {
            throw ValidationException::withMessages([
                'token' => 'The import preview is invalid or expired. Please inspect the workbook again.',
            ]);
        }

        if (! is_string($preview['hash'] ?? null)) {
            throw ValidationException::withMessages([
                'token' => 'The import preview changed. Please inspect the workbook again.',
            ]);
        }

        if ($verifyFileHash) {
            $hash = $this->previewStore->hash($preview['token']);
            if (! is_string($hash) || ! hash_equals($preview['hash'], $hash)) {
                throw ValidationException::withMessages([
                    'token' => 'The import preview changed. Please inspect the workbook again.',
                ]);
            }
        }

        $canSkipInvalidAppendRows = $allowInvalidAppend
            && $mode === 'append'
            && $preview['total_records'] > 0
            && $preview['errors'] === [];
        if (! $preview['can_commit'] && ! $canSkipInvalidAppendRows) {
            throw ValidationException::withMessages($preview['errors'] !== []
                ? ['file' => $preview['errors']]
                : ['file' => 'Resolve all validation problems before committing this import.']);
        }

        return $preview;
    }

    private function clearDiscovery(Request $request): void
    {
        $state = $request->session()->get(self::DISCOVERY_SESSION_KEY);
        if (is_array($state) && isset($state['upload_token'])) {
            $this->removeStagedUpload($state['upload_token']);
        }

        $request->session()->forget(self::DISCOVERY_SESSION_KEY);
    }

    private function clearPreview(Request $request): void
    {
        $preview = $request->session()->get(self::PREVIEW_SESSION_KEY);
        if (is_array($preview) && isset($preview['token'])) {
            $this->previewStore->delete($preview['token']);
        }

        $request->session()->forget(self::PREVIEW_SESSION_KEY);
        $request->session()->forget(self::PREVIEW_SEARCH_SESSION_KEY);
        $request->session()->forget(self::DUPLICATE_DECISIONS_SESSION_KEY);
        $request->session()->forget(self::DUPLICATE_INDEX_SESSION_KEY);
    }

    private function stagedPath(string $token): string
    {
        return storage_path(self::STAGING_DIRECTORY.'/'.$token.'.xlsx');
    }

    private function removeStagedUpload(string $token): void
    {
        if (! preg_match('/^[a-f0-9-]{36}$/i', $token)) {
            return;
        }

        $path = $this->stagedPath($token);
        if (is_file($path) && ! File::delete($path)) {
            throw new RuntimeException('Unable to remove a temporary member-import workbook.');
        }
    }
}
