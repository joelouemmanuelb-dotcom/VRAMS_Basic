<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>VRAMS Basic - Duplicate Review</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body>
<main class="dashboard">
    <header class="topbar">
        <div>
            <p class="eyebrow">Append Import</p>
            <h1>Duplicate Review</h1>
        </div>
        <div class="topbar-actions">
    <button type="button" class="button secondary" data-theme-toggle>
        🌙 Dark mode
    </button>
    <a class="button secondary" href="{{ route('dashboard', ['preview_page' => session('member_import_preview_page', 1)]) }}">
        Back to preview
    </a>
</div>
    </header>

    <section class="duplicate-review-panel">
        <div class="duplicate-review-header">
            <strong>{{ $index + 1 }} of {{ $count }}</strong>
            <span>{{ $resolvedCount }} of {{ $count }} unresolved duplicates resolved</span>
        </div>
        <div class="duplicate-meta">
            <span><strong>Excel row:</strong> {{ $duplicate['excel_row'] }}</span>
            <span><strong>MemberID:</strong> {{ $duplicate['record']['member_id'] }}</span>
        </div>

        <div class="duplicate-change-summary">
            @if(count($duplicate['changed_fields']) === 1)
                {{ match ($duplicate['changed_fields'][0]) {
                    'room_number' => 'Room assignment changed',
                    'status' => 'Status changed',
                    'remarks' => 'Remarks changed',
                    'record_number' => 'No. changed',
                    default => 'Other imported field changed',
                } }}
            @elseif(count($duplicate['changed_fields']) > 1)
                Multiple fields changed
            @endif
        </div>

        <div class="duplicate-comparison">
            <table>
                <thead>
                <tr><th>Field</th><th>Existing record</th><th>Incoming Excel record</th></tr>
                </thead>
                <tbody>
                @foreach([
                    'record_number' => 'No.',
                    'member_id' => 'MemberID',
                    'name' => 'Name',
                    'status' => 'Status',
                    'room_number' => 'Room No.',
                    'remarks' => 'Remarks',
                ] as $field => $label)
                    @php
                        $existingValue = $duplicate['existing_record'][$field] ?? null;
                        $incomingValue = $duplicate['record'][$field] ?? null;
                        $different = in_array($field, $duplicate['changed_fields'], true);
                    @endphp
                    <tr class="{{ $different ? 'changed-field' : '' }}">
                        <th>{{ $label }}</th>
                        <td>{{ $existingValue ?? '-' }}</td>
                        <td>{{ $incomingValue ?? '-' }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>

        <form class="duplicate-actions" action="{{ route('imports.duplicates.resolve') }}" method="POST">
            @csrf
            <input type="hidden" name="token" value="{{ $previewToken }}">
            <input type="hidden" name="member_id" value="{{ $duplicate['record']['member_id'] }}">
            <input type="hidden" name="index" value="{{ $index }}">
            <button type="submit" name="decision" value="incoming" class="button primary">Use Incoming Record</button>
            <button type="submit" name="decision" value="existing" class="button secondary">Keep Existing Record</button>
        </form>

        <nav class="duplicate-navigation" aria-label="Duplicate navigation">
            @if($index > 0)
                <a class="button secondary" href="{{ route('imports.duplicates', ['index' => $index - 1]) }}">Previous</a>
            @endif
            @if($index < $count - 1)
                <a class="button secondary" href="{{ route('imports.duplicates', ['index' => $index + 1]) }}">Next</a>
            @endif
        </nav>
    </section>
</main>
</body>
</html>
