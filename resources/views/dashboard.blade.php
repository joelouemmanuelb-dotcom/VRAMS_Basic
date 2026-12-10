
@php
    $isGuest = ($accessRole ?? null) === 'guest';
@endphp

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>VRAMS Basic</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body>
<main class="dashboard">

<header class="topbar">
    <div>
        <p class="eyebrow">Cooperative Attendance</p>
        <h1>VRAMS Basic</h1>
    </div>

    <div class="access-indicator">
        <button type="button" class="button secondary" data-theme-toggle>
            🌙 Dark mode
        </button>

        <a class="button secondary" href="{{ route('about') }}">
            About Us
        </a>

        @if (in_array($accessRole, ['admin', 'staff'], true))
            <a class="button secondary" href="{{ route('password.change') }}">
                Change Password
            </a>
        @endif

        <span class="access-role">{{ ucfirst($accessRole) }} mode</span>

        <form action="{{ route('access.leave') }}" method="POST">
            @csrf
            <button type="submit" class="button secondary">Log Out</button>
        </form>
    </div>
</header>


    @if(session('success'))
        <div class="alert success">{{ session('success') }}</div>
    @endif
    @if($isAdmin)
    @if($appendSummary = session('append_summary'))
        <section class="preview-panel" aria-label="Append result summary">
            <h2>Append result summary</h2>
            <dl class="preview-summary">
                <div><dt>New members added</dt><dd>{{ $appendSummary['new_members_added'] }}</dd></div>
                <div><dt>Identical records skipped</dt><dd>{{ $appendSummary['identical_records_skipped'] }}</dd></div>
                <div><dt>Changed duplicates skipped</dt><dd>{{ $appendSummary['changed_duplicates_skipped'] }}</dd></div>
                <div><dt>Invalid records skipped</dt><dd>{{ $appendSummary['invalid_records_skipped'] }}</dd></div>
                <div><dt>Conflicting worksheet duplicates skipped</dt><dd>{{ $appendSummary['worksheet_duplicates_skipped'] }}</dd></div>
            </dl>
            @if($importPreview && $duplicateReviewCount > 0 && $previewAvailable)
                <a class="button secondary" href="{{ route('imports.duplicates', ['index' => 0]) }}">Continue Duplicate Review ({{ $duplicateReviewCount }})</a>
            @endif
        </section>
    @endif

    @if($errors->any())
        <div class="alert error">
            @foreach($errors->all() as $error)
                <div>{{ $error }}</div>
            @endforeach
        </div>
    @endif
    @if(($importPreviewExpired ?? false) || session('import_preview_expired') || session('import_recovery_message'))
        <div class="alert error" role="alert">
            <p>{{ session('import_recovery_message', 'The temporary import preview or staged workbook is no longer available. Upload the original Excel workbook again to restart the import.') }}</p>
            <a class="button secondary" href="#import-workbooks">Return to import</a>
        </div>
    @endif

    <section class="session-actions" aria-label="Attendance session actions">
        @if($activeSession)
            <div>
                <strong>Active session:</strong> {{ $activeSession->name }}
            </div>
            <a class="button primary" href="{{ route('attendance.export') }}">Export Data</a>
        @endif
        <form id="clear-session-form" action="{{ route('attendance.clear') }}" method="POST">
            @csrf
            <input type="hidden" name="confirm_clear" value="0">
            <input type="hidden" name="clear_token" value="{{ $clearConfirmationToken }}">
            <button type="submit" class="button danger">Clear Data</button>
        </form>
    </section>

    <dialog id="clear-session-confirmation" class="confirmation-dialog" aria-labelledby="clear-session-title">
        <h2 id="clear-session-title">Permanently Clear Attendance and Member Register?</h2>
        <p class="destructive-warning">This action permanently deletes:</p>
        <ul>
            <li>The current attendance session.</li>
            <li>All attendance records, including historical records from other sessions.</li>
            <li>All existing member records.</li>
        </ul>
        <p><strong>Download and retain the exported Excel report before proceeding.</strong></p>
        <p>You may upload a new member worksheet afterward, or leave the register empty and upload later.</p>
        <div class="confirmation-dialog-actions">
            <button type="button" class="button secondary" data-cancel-clear>Cancel</button>
            <button type="button" class="button danger" data-confirm-clear>Confirm and permanently clear</button>
        </div>
    </dialog>

    <section id="import-workbooks" class="import-grid" aria-label="Excel imports">
        <form class="import-card" data-inspect-form action="{{ route('imports.inspect') }}" method="POST" enctype="multipart/form-data">
            @csrf
            <h2>Append Members</h2>
            <p>Inspect and validate the selected worksheet before appending members.</p>
            <input type="hidden" name="mode" value="append">
            <input type="file" name="file" accept=".xlsx" required>
            <button type="submit" class="button primary" data-inspect-submit>View File</button>
            <p class="muted" data-inspect-status hidden role="status">Inspecting the workbook. Please wait and keep this page open.</p>
        </form>

        <form class="import-card" data-inspect-form action="{{ route('imports.inspect') }}" method="POST" enctype="multipart/form-data">
            @csrf
            <h2>Replace Members</h2>
            <p>Inspect and validate the selected worksheet before confirming replacement.</p>
            <input type="hidden" name="mode" value="replace">
            <input type="file" name="file" accept=".xlsx" required>
            <button type="submit" class="button primary" data-inspect-submit>View File</button>
            <p class="muted" data-inspect-status hidden role="status">Inspecting the workbook. Please wait and keep this page open.</p>
        </form>
    </section>

    @if($importDiscovery)
        <section class="preview-panel">
            <h2>Select a worksheet</h2>
            @if($importDiscovery['message'])
                <p class="validation-message">{{ $importDiscovery['message'] }}</p>
            @elseif(count($importDiscovery['candidates']) > 1)
                <p>Several worksheets contain the required headers. Choose the worksheet you intend to import.</p>
                <form action="{{ route('imports.worksheets.select') }}" method="POST">
                    @csrf
                    <div class="worksheet-options">
                        @foreach($importDiscovery['candidates'] as $index => $candidate)
                            <label class="worksheet-option">
                                <input type="radio" name="candidate" value="{{ $index }}" required>
                                <span>
                                    <strong>{{ $candidate['worksheet_name'] }}</strong>
                                    <span>Header row {{ $candidate['header_row'] }} · about {{ $candidate['estimated_records'] }} data records · {{ $candidate['required_columns_detected'] }} required columns</span>
                                    @foreach($candidate['warnings'] as $warning)
                                        <span class="validation-message">{{ $warning }}</span>
                                    @endforeach
                                </span>
                            </label>
                        @endforeach
                    </div>
                    <button type="submit" class="button primary">Preview selected worksheet</button>
                </form>
            @endif

            @if($importDiscovery['worksheets'])
                <details class="worksheet-diagnostics">
                    <summary>Worksheet scan details</summary>
                    @foreach($importDiscovery['worksheets'] as $worksheet)
                        <div>
                            <strong>{{ $worksheet['worksheet_name'] }}</strong>
                            <span>{{ $worksheet['required_columns_detected'] }} required columns detected</span>
                            @if($worksheet['header_row'])
                                <span>Header row {{ $worksheet['header_row'] }} · estimated {{ $worksheet['estimated_records'] }} records</span>
                            @endif
                            @foreach($worksheet['warnings'] as $warning)
                                <span class="validation-message">{{ $warning }}</span>
                            @endforeach
                        </div>
                    @endforeach
                </details>
            @endif

            <form action="{{ route('imports.cancel') }}" method="POST">
                @csrf
                <button type="submit" class="button secondary">Cancel import</button>
            </form>
        </section>
    @endif

    @if($importPreview)
        <section class="preview-panel">
            <h2>{{ $importPreview['mode'] === 'replace' ? 'Replacement Preview' : 'Append Preview' }}</h2>
            <dl class="preview-summary">
                <div><dt>Worksheet</dt><dd>{{ $importPreview['worksheet_name'] }}</dd></div>
                <div><dt>Header row</dt><dd>{{ $importPreview['header_row'] }}</dd></div>
                <div><dt>Total detected records</dt><dd>{{ $importPreview['total_records'] }}</dd></div>
                <div><dt>Valid records</dt><dd>{{ $importPreview['valid_records'] }}</dd></div>
                <div><dt>Invalid records</dt><dd>{{ $importPreview['invalid_records'] }}</dd></div>
                @if($importPreview['mode'] === 'replace')
                    <div><dt>Current members to replace</dt><dd>{{ $importPreview['existing_count'] }}</dd></div>
                @else
                    <div><dt>New MemberIDs</dt><dd>{{ $importPreview['new_member_count'] ?? 0 }}</dd></div>
                    <div><dt>Existing identical</dt><dd>{{ $importPreview['identical_existing_count'] ?? 0 }}</dd></div>
                    <div><dt>Existing changed</dt><dd>{{ $importPreview['changed_existing_count'] ?? 0 }}</dd></div>
                @endif
            </dl>

            @if($importPreview['duplicate_member_id_count'] > 0)
                <p class="validation-message">
                    Duplicate MemberIDs: {{ $importPreview['duplicate_member_id_count'] }} distinct IDs across {{ $importPreview['duplicate_records'] }} rows.
                </p>
            @endif
            @foreach($importPreview['errors'] as $error)
                <p class="validation-message">{{ $error }}</p>
            @endforeach

            <form class="preview-search" action="{{ route('imports.preview.search') }}" method="POST">
                @csrf
                <label for="preview-search">Search all preview records</label>
                <input id="preview-search" type="search" name="search" value="{{ session('member_import_preview_search', '') }}" placeholder="Excel row, MemberID, name, status, or validation issue">
                <button type="submit" class="button secondary">Search preview</button>
                <button type="submit" name="clear_search" value="1" class="button secondary">Clear search</button>
                @if($importPreview['mode'] === 'append' && $duplicateReviewCount > 0)
                    <a class="button secondary" href="{{ route('imports.duplicates', ['index' => 0]) }}">
                        Review Duplicates ({{ $duplicateReviewCount }})
                    </a>
                @endif
            </form>

            @if(!$previewAvailable)
                <p class="validation-message">The temporary preview expired. Inspect the workbook again before committing.</p>
            @elseif($previewRows->total() > 0)
                <p class="muted">
                    Showing {{ $previewRows->firstItem() }}–{{ $previewRows->lastItem() }}
                    of {{ $previewRows->total() }} matching records · 50 per page
                </p>
            @else
                <p class="muted">No preview records match this search.</p>
            @endif

            <div class="preview-table">
                <table>
                    <thead>
                    <tr>
                        <th>Excel row</th><th>No.</th><th>MemberID</th><th>Name</th><th>Status</th>
                        <th>Room No.</th><th>Remarks</th><th>Validation</th>
                    </tr>
                    </thead>
                    <tbody>
                    @forelse($previewRows as $row)
                        <tr class="{{ $row['issues'] ? 'invalid-preview-row' : 'valid-preview-row' }}">
                            <td>{{ $row['excel_row'] }}</td>
                            <td>{{ $row['record_number'] }}</td>
                            <td>{{ $row['member_id'] }}</td>
                            <td>{{ $row['name'] }}</td>
                            <td>{{ $row['status'] }}</td>
                            <td>{{ $row['room_number'] ?? '-' }}</td>
                            <td>{{ $row['remarks'] ?? '-' }}</td>
                            <td>
                                @forelse($row['issues'] as $issue)
                                    <div class="validation-message">{{ $issue }}</div>
                                @empty
                                    @if(($row['classification'] ?? null) === 'identical')
                                        <span class="valid-message">Valid · Identical existing record</span>
                                    @elseif(($row['classification'] ?? null) === 'changed')
                                        <span class="validation-message">Changed existing record · Review required</span>
                                    @elseif(($row['classification'] ?? null) === 'new')
                                        <span class="valid-message">Valid · New member</span>
                                    @else
                                        <span class="valid-message">Valid</span>
                                    @endif
                                @endforelse
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="8" class="empty">No records to display.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>

            {{ $previewRows->links() }}

            @if(($importPreview['mode'] === 'append' && ($importPreview['append_validated_completed'] ?? false)) && $previewAvailable)
                <p class="valid-message">Validated records from this preview have already been appended. You can continue reviewing changed existing records below.</p>
                @if($importPreview['invalid_records'] === 0)
                    <form class="append-action-form" action="{{ route('imports.append_all') }}" method="POST"
                          onsubmit="return confirm('Append All will insert {{ $importPreview['new_member_count'] ?? 0 }} new members, update {{ $importPreview['changed_existing_count'] ?? 0 }} existing members, and skip {{ $importPreview['identical_existing_count'] ?? 0 }} identical records. Confirm?');">
                        @csrf
                        <input type="hidden" name="token" value="{{ $importPreview['token'] }}">
                        <input type="hidden" name="confirmed" value="1">
                        <button type="submit" class="button primary">Append All</button>
                    </form>
                @endif
            @elseif((($importPreview['mode'] === 'replace' && $importPreview['can_commit']) || ($importPreview['mode'] === 'append' && $appendAvailable)) && $previewAvailable)
                @if($importPreview['mode'] === 'replace')
                    <p class="muted">The database remains unchanged until replacement is explicitly confirmed.</p>
                    <form action="{{ route('imports.replacement.confirm') }}" method="POST" onsubmit="return confirm('Replace all existing members and reset their attendance?');">
                        @csrf
                        <input type="hidden" name="token" value="{{ $importPreview['token'] }}">
                        <button type="submit" class="button danger">Confirm replacement</button>
                    </form>
                @else
                    @if($duplicateUnresolvedCount > 0)
                        <p class="validation-message">{{ $duplicateUnresolvedCount }} changed duplicate records will be skipped and remain available in Duplicate Review.</p>
                    @endif
                    <div class="append-actions">
                        <form id="append-validated-form" class="append-action-form" action="{{ route('imports.append') }}" method="POST">
                            @csrf
                            <input type="hidden" name="token" value="{{ $importPreview['token'] }}">
                            <button type="submit" class="button primary">Append validated records</button>
                        </form>
                        @if($importPreview['invalid_records'] === 0)
                            <form class="append-action-form" action="{{ route('imports.append_all') }}" method="POST"
                                  onsubmit="return confirm('Append All will insert {{ $importPreview['new_member_count'] ?? 0 }} new members, update {{ $importPreview['changed_existing_count'] ?? 0 }} existing members, and skip {{ $importPreview['identical_existing_count'] ?? 0 }} identical records. Confirm?');">
                                @csrf
                                <input type="hidden" name="token" value="{{ $importPreview['token'] }}">
                                <input type="hidden" name="confirmed" value="1">
                                <button type="submit" class="button primary">Append All</button>
                            </form>
                        @else
                            <p class="validation-message">Append All is blocked: {{ $importPreview['invalid_records'] }} invalid or conflicting records must be resolved or excluded before proceeding.</p>
                        @endif
                    </div>
                @endif
            @else
                <p class="validation-message">This preview is not eligible for an import operation. Inspect the workbook again if it is empty or unavailable.</p>
            @endif

            @if($importPreview['mode'] === 'append' && $appendAvailable)
                <dialog id="append-validated-confirmation" class="confirmation-dialog" aria-labelledby="append-confirmation-title">
                    <h2 id="append-confirmation-title">Confirm Append Validated Records</h2>
                    <p>You are about to append only eligible new members from this worksheet.</p>
                    <p>Please remember:</p>
                    <ul>
                        <li>New MemberIDs will be added.</li>
                        <li>Identical existing records will be skipped.</li>
                        <li>Changed existing records will be skipped and remain available in Duplicate Review.</li>
                        <li>Invalid records will not be imported.</li>
                        <li>Existing member information and attendance history will remain unchanged.</li>
                    </ul>
                    <div class="confirmation-dialog-actions">
                        <button type="button" class="button secondary" data-cancel-append>Cancel</button>
                        <button type="button" class="button primary" data-confirm-append>Confirm Append</button>
                    </div>
                </dialog>
            @endif

            <form action="{{ route('imports.cancel') }}" method="POST">
                @csrf
                <button type="submit" class="button secondary">Discard preview</button>
            </form>
        </section>
    @endif

    @endif

    @if($canManageAttendance)
    <section class="stats-grid" aria-label="Attendance statistics">
        @php
            $cards = [
                ['present', 'Overall Total Present', $stats['present']],
                ['absent', 'Overall Total Absent', $stats['absent']],
                ['present_migs', 'Total Present MIGS', $stats['present_migs']],
                ['absent_migs', 'Total Absent MIGS', $stats['absent_migs']],
                ['present_non_migs', 'Total Present Non-MIGS', $stats['present_non_migs']],
                ['absent_non_migs', 'Total Absent Non-MIGS', $stats['absent_non_migs']],
            ];
        @endphp
        @foreach($cards as [$card, $label, $value])
            @if($activeSession)
                <a class="stat-card {{ $activeCard === $card ? 'active' : '' }}"
                   href="{{ route('dashboard', array_filter(array_merge(request()->except(['page', 'card']), ['card' => $card]))) }}">
                    <span>{{ $label }}</span>
                    <strong>{{ $value }}</strong>
                </a>
            @else
                <div class="stat-card" aria-disabled="true">
                    <span>{{ $label }}</span>
                    <strong>{{ $value }}</strong>
                </div>
            @endif
        @endforeach
    </section>
    @endif

    <section class="table-section">
        @if(!$activeSession && !$isGuest)
            <p class="empty-state">There is no active attendance session. Import a valid member worksheet to create a new default session with Unmarked attendance.</p>
        @endif
        <form class="filters" method="GET" action="{{ route('dashboard') }}">
            <label>
                Search
                <input type="search" name="search" value="{{ request('search') }}" placeholder="MemberID or name">
            </label>
            <label>
                Status
                <select name="status">
                    <option value="">All statuses</option>
                    <option value="MIGS" @selected(request('status') === 'MIGS')>MIGS</option>
                    <option value="Non-MIGS" @selected(request('status') === 'Non-MIGS')>Non-MIGS</option>
                </select>
            </label>
            @if($activeSession && $canManageAttendance)
                <label>
                    Attendance
                    <select name="attendance">
                        <option value="">All attendance</option>
                        <option value="present" @selected(request('attendance') === 'present')>Present</option>
                        <option value="absent" @selected(request('attendance') === 'absent')>Absent</option>
                        <option value="unmarked" @selected(request('attendance') === 'unmarked')>Unmarked</option>
                    </select>
                </label>
            @endif
            @if($activeSession && request('card'))
                <input type="hidden" name="card" value="{{ request('card') }}">
            @endif
            <button type="submit" class="button primary">Apply filters</button>
            <a class="button secondary" href="{{ route('dashboard') }}">Clear filters</a>
        </form>

        <div class="table-wrap">
            <table>
                <thead>
                <tr>
                    @if(!$isGuest)<th>No.</th>@endif
                    <th>MemberID</th>
                    <th>Name</th>
                    <th>Status</th>
                    <th>Room No.</th>
                    <th>Remarks</th>
                    @if(!$isGuest)<th>Attendance</th>@endif
                </tr>
                </thead>
                <tbody>
                @forelse($members as $member)
                    <tr>
                        @if(!$isGuest)<td>{{ $member->record_number }}</td>@endif
                        <td>{{ $member->member_id }}</td>
                        <td>{{ $member->name }}</td>
                        <td><span class="status {{ $member->status === 'MIGS' ? 'migs' : 'non-migs' }}">{{ $member->status }}</span></td>
                        <td>{{ $member->room_number ?? '-' }}</td>
                        <td>{{ $member->remarks ?? '-' }}</td>
                        @if(!$isGuest)
                        <td>
                            @if($activeSession)
                                <div class="attendance-controls" data-member-id="{{ $member->id }}" data-member-key="{{ $member->member_id }}" data-member-name="{{ $member->name }}" data-version="{{ $member->attendance_version ?? 0 }}">
                                    <button type="button" class="attendance-button {{ $member->attendance_status === 'present' ? 'selected present' : '' }}" data-status="present">Present</button>
                                    <button type="button" class="attendance-button {{ $member->attendance_status === 'absent' ? 'selected absent' : '' }}" data-status="absent">Absent</button>
                                </div>
                            @else
                                <span class="muted">No active session</span>
                            @endif
                        </td>
                        @endif
                    </tr>
                @empty
                    <tr><td colspan="{{ $isGuest ? 5 : 7 }}" class="empty">No members found.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>

        {{ $members->links() }}
    </section>
    @if($canManageAttendance && $activeSession)
        <p class="sync-indicator" data-attendance-sync role="status" aria-live="polite" data-cursor="{{ $attendanceSyncCursor }}">Synced just now</p>
        <dialog class="attendance-conflict" data-attendance-conflict data-session-id="{{ $activeSession->id }}" aria-labelledby="attendance-conflict-title">
            <h2 id="attendance-conflict-title">Attendance changed on another device</h2>
            <p data-conflict-member></p>
            <p>The latest saved status is <strong data-conflict-latest></strong>. You tried to mark this member <strong data-conflict-attempted></strong>.</p>
            <p>Review the latest status before confirming your correction. This prompt closes in <strong data-conflict-countdown>15</strong> seconds.</p>
            <div class="conflict-actions">
                <button type="button" class="button secondary" data-conflict-keep>Keep latest status</button>
                <button type="button" class="button" data-conflict-confirm>Confirm my change</button>
            </div>
        </dialog>
    @endif
</main>
</body>
</html>
