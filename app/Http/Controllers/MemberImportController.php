<?php

namespace App\Http\Controllers;

use App\Exceptions\DuplicateReviewConflict;
use App\Exceptions\ImportOperationAlreadyCompleted;
use App\Exceptions\InvalidMemberImportPreview;
use App\Models\Member;
use App\Services\MemberImportInspectionLock;
use App\Services\MemberImportOperationStore;
use App\Services\MemberImportPreviewStore;
use App\Services\MemberImportService;
use Illuminate\Database\QueryException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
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
        private MemberImportOperationStore $operationStore,
        private MemberImportInspectionLock $inspectionLock,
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

        if (! $this->inspectionLock->acquire()) {
            throw ValidationException::withMessages([
                'file' => 'A workbook inspection is already running. Wait for it to finish before inspecting again.',
            ]);
        }

        try {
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
                $uploadHash = hash_file('sha256', $this->stagedPath($token));
                if (! is_string($uploadHash)) {
                    $this->removeStagedUpload($token);
                    throw new RuntimeException('Unable to verify the staged member-import workbook.');
                }
                $state['upload_token'] = $token;
                $state['upload_hash'] = $uploadHash;
            }

            $request->session()->put(self::DISCOVERY_SESSION_KEY, $state);

            return redirect()->route('dashboard');
        } finally {
            $this->inspectionLock->release();
        }
    }

    public function selectWorksheet(Request $request)
    {
        $state = $request->session()->get(self::DISCOVERY_SESSION_KEY);
        if (! is_array($state)
            || ! is_string($state['upload_token'] ?? null)
            || ! is_string($state['upload_hash'] ?? null)
            || ! is_array($state['candidates'] ?? null)
            || ! array_is_list($state['candidates'])
            || ! in_array($state['mode'] ?? null, ['append', 'replace'], true)) {
            $this->clearDiscovery($request);

            return redirect()->route('dashboard')->with('import_preview_expired', true);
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
        try {
            $this->previewStore->validateStagedWorkbook($token, $state['upload_hash']);
        } catch (InvalidMemberImportPreview) {
            $this->clearDiscovery($request);

            return redirect()->route('dashboard')->with('import_preview_expired', true);
        }
        $path = $this->stagedPath($token);

        try {
            $preview = $this->imports->previewWorksheet(
                $path,
                $candidate,
                $state['mode'],
            );
        } finally {
            $this->removeStagedUpload($token);
            $request->session()->forget(self::DISCOVERY_SESSION_KEY);
        }

        $this->storePreview($request, $preview);

        return redirect()->route('dashboard');
    }

    public function confirmAppend(Request $request)
    {
        $preview = $this->previewForCommit($request, 'append', true);
        if (($preview['append_validated_completed'] ?? false) === true) {
            throw ValidationException::withMessages([
                'token' => 'Validated records from this preview have already been appended.',
            ]);
        }
        try {
            $hasReviewDuplicates = $this->previewStore->duplicateCount($preview['token']) > 0;
            $summary = $this->imports->appendValidatedFromPreview(
                $preview['token'],
                $preview['hash'],
                $preview['total_records'],
            );
        } catch (InvalidMemberImportPreview) {
            $this->redirectForUnavailablePreview($request);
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
        } catch (InvalidMemberImportPreview) {
            $this->redirectForUnavailablePreview($request);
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
        if (! is_array($preview)) {
            return redirect()->route('dashboard');
        }

        try {
            $this->previewStore->validatePreview($preview, 'append');
            $previewToken = $preview['token'];
            $count = $this->previewStore->duplicateCount($previewToken);
            $decisions = $this->duplicateDecisions($request, $previewToken);
        } catch (InvalidMemberImportPreview) {
            $this->redirectForUnavailablePreview($request);
        }
        $resolvedCount = count($decisions);

        if ($count === 0 || $resolvedCount >= $count) {
            return redirect()->route('dashboard');
        }
        $index = max(0, min($count - 1, (int) $request->query('index', $request->session()->get(self::DUPLICATE_INDEX_SESSION_KEY, 0))));
        $request->session()->put(self::DUPLICATE_INDEX_SESSION_KEY, $index);
        try {
            $duplicate = $this->previewStore->duplicateAt($preview['token'], $index);
        } catch (InvalidMemberImportPreview) {
            $this->redirectForUnavailablePreview($request);
        }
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

        try {
            $duplicate = $this->previewStore->duplicateAt($preview['token'], $validated['index']);
        } catch (InvalidMemberImportPreview) {
            $this->redirectForUnavailablePreview($request);
        }
        if (! is_array($duplicate)
            || ($duplicate['record']['member_id'] ?? null) !== $validated['member_id']) {
            throw ValidationException::withMessages([
                'token' => 'The duplicate review record changed. Please refresh the review and try again.',
            ]);
        }

        $decisions = $this->duplicateDecisions($request, $preview['token']);
        if (array_key_exists($validated['member_id'], $decisions)) {
            return redirect()->route('dashboard')->with(
                'import_recovery_message',
                'This duplicate decision was already recorded. No change was applied from this submission.',
            );
        }

        try {
            $resolution = $this->imports->resolveDuplicateFromPreview(
                $preview['token'],
                $preview['hash'],
                $duplicate,
                $validated['decision'],
            );
        } catch (InvalidMemberImportPreview) {
            $this->redirectForUnavailablePreview($request);
        } catch (DuplicateReviewConflict) {
            $this->redirectForUnavailablePreview(
                $request,
                'The member changed after this preview was generated. Upload the workbook again to review the latest record.',
            );
        } catch (QueryException $exception) {
            report($exception);
            throw ValidationException::withMessages([
                'file' => 'The database could not save this duplicate decision. No changes were saved.',
            ]);
        }

        if ($resolution === 'member_missing') {
            $this->redirectForUnavailablePreview(
                $request,
                'The member changed after this preview was generated. Upload the workbook again to review the latest record.',
            );
        }

        if ($resolution === 'already_resolved') {
            $this->duplicateDecisions($request, $preview['token']);

            return redirect()->route('dashboard')->with(
                'import_recovery_message',
                'This duplicate decision was already recorded. No change was applied from this submission.',
            );
        }

        $decisions[$validated['member_id']] = $validated['decision'];
        $request->session()->put(self::DUPLICATE_DECISIONS_SESSION_KEY, $decisions);
        $request->session()->put(self::DUPLICATE_INDEX_SESSION_KEY, $validated['index']);

        try {
            $count = $this->previewStore->duplicateCount($preview['token']);
        } catch (InvalidMemberImportPreview) {
            $this->redirectForUnavailablePreview($request);
        }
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
        $preview = $this->previewForCommit($request, 'replace');
        try {
            $recordCount = $this->imports->replaceFromPreview(
                $preview['token'],
                $preview['hash'],
                $preview['total_records'],
            );
        } catch (InvalidMemberImportPreview) {
            $this->redirectForUnavailablePreview($request);
        } catch (ValidationException) {
            $this->redirectForUnavailablePreview($request);
        } catch (ImportOperationAlreadyCompleted) {
            $this->clearPreview($request);

            return redirect()->route('dashboard')->with(
                'import_recovery_message',
                'This replacement was already completed. The repeated confirmation was ignored.',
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

        $preview = $request->session()->get(self::PREVIEW_SESSION_KEY);
        if (is_array($preview)) {
            try {
                $this->previewStore->validatePreview($preview);
            } catch (InvalidMemberImportPreview) {
                $this->redirectForUnavailablePreview($request);
            }
        }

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
            || ! is_string($preview['hash'] ?? null)
            || ! in_array($preview['mode'] ?? null, ['append', 'replace'], true)) {
            throw ValidationException::withMessages([
                'file' => 'The workbook preview did not complete. Please inspect the workbook again.',
            ]);
        }

        try {
            $preview['existing_count'] = $preview['mode'] === 'replace' ? Member::count() : null;
            $this->previewStore->validatePreview($preview);
            $request->session()->put(self::PREVIEW_SESSION_KEY, $preview);
        } catch (InvalidMemberImportPreview) {
            $this->previewStore->delete($preview['token']);
            throw ValidationException::withMessages([
                'file' => 'The generated preview is incomplete. Please upload the workbook again.',
            ]);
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
    ): array {
        $request->validate([
            'token' => ['required', 'string'],
        ]);

        $preview = $request->session()->get(self::PREVIEW_SESSION_KEY);
        if (! is_array($preview)) {
            $this->redirectForUnavailablePreview($request);
        }

        try {
            $this->previewStore->validatePreview($preview);
        } catch (InvalidMemberImportPreview) {
            $this->redirectForUnavailablePreview($request);
        }

        if (! hash_equals($preview['token'], (string) $request->input('token'))
            || $preview['mode'] !== $mode) {
            throw ValidationException::withMessages([
                'token' => 'The import preview is invalid or expired. Please inspect the workbook again.',
            ]);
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
        if (is_array($state) && is_string($state['upload_token'] ?? null)) {
            $this->removeStagedUpload($state['upload_token']);
        }

        $request->session()->forget(self::DISCOVERY_SESSION_KEY);
    }

    private function clearPreview(Request $request): void
    {
        $preview = $request->session()->get(self::PREVIEW_SESSION_KEY);
        if (is_array($preview) && is_string($preview['token'] ?? null)) {
            $this->previewStore->delete($preview['token']);
        }

        $this->forgetPreviewState($request);
    }

    private function forgetPreviewState(Request $request): void
    {
        $request->session()->forget(self::PREVIEW_SESSION_KEY);
        $request->session()->forget(self::PREVIEW_SEARCH_SESSION_KEY);
        $request->session()->forget('member_import_preview_page');
        $request->session()->forget(self::DUPLICATE_DECISIONS_SESSION_KEY);
        $request->session()->forget(self::DUPLICATE_INDEX_SESSION_KEY);
    }

    private function redirectForUnavailablePreview(
        Request $request,
        ?string $message = null,
    ): never {
        $preview = $request->session()->get(self::PREVIEW_SESSION_KEY);
        if (is_array($preview) && is_string($preview['token'] ?? null)) {
            $this->previewStore->delete($preview['token']);
        }
        $this->forgetPreviewState($request);

        $response = redirect()->route('dashboard')->with('import_preview_expired', true);
        if ($message !== null) {
            $response->with('import_recovery_message', $message);
        }

        throw new HttpResponseException($response);
    }

    private function stagedPath(string $token): string
    {
        return storage_path(self::STAGING_DIRECTORY.'/'.$token.'.xlsx');
    }

    private function removeStagedUpload(string $token): void
    {
        $this->previewStore->deleteStagedWorkbook($token);
    }

    /**
     * @return array<string, string>
     */
    private function duplicateDecisions(Request $request, string $token): array
    {
        $sessionDecisions = $request->session()->get(self::DUPLICATE_DECISIONS_SESSION_KEY, []);
        $sessionDecisions = is_array($sessionDecisions)
            ? array_filter($sessionDecisions, static fn ($decision): bool => in_array($decision, ['incoming', 'existing'], true))
            : [];
        $decisions = array_merge(
            $sessionDecisions,
            $this->operationStore->duplicateDecisions($token),
        );
        $request->session()->put(self::DUPLICATE_DECISIONS_SESSION_KEY, $decisions);

        return $decisions;
    }
}
