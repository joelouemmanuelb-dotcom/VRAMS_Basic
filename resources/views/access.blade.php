<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>VRAMS Basic - Choose Access</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body>
<main class="access-page">
    <section class="access-panel">
        <header class="access-heading">
            <p class="eyebrow">Cooperative Attendance</p>
            <h1>VRAMS Basic</h1>
            <p class="muted">Choose how you want to access the member register.</p>
            <button type="button" class="button secondary" data-theme-toggle>
          🌙 Dark mode
            </button>
        </header>

        @if(session('success'))
            <div class="alert success">{{ session('success') }}</div>
        @endif
        @if($errors->any())
            <div class="alert error" role="alert">
                @foreach($errors->all() as $error)
                    <div>{{ $error }}</div>
                @endforeach
            </div>
        @endif

        <div class="access-options">
            <form class="access-card" action="{{ route('access.authenticate') }}" method="POST">
                @csrf
                <input type="hidden" name="role" value="admin">
                <h2>Admin Access</h2>
                <p>Manage member imports, attendance sessions, exports, and attendance.</p>
                <label for="admin-code">Admin security code</label>
                <input id="admin-code" type="password" name="code" autocomplete="off" required>
                <button class="button primary" type="submit">Enter as Admin</button>
            </form>

            <form class="access-card" action="{{ route('access.authenticate') }}" method="POST">
                @csrf
                <input type="hidden" name="role" value="staff">
                <h2>Staff Access</h2>
                <p>View the register and mark members Present or Absent.</p>
                <label for="staff-code">Staff security code</label>
                <input id="staff-code" type="password" name="code" autocomplete="off" required>
                <button class="button primary" type="submit">Enter as Staff</button>
            </form>

            <form class="access-card guest-access" action="{{ route('access.guest') }}" method="POST">
                @csrf
                <h2>Guest Access</h2>
                <p>Look up member names, membership status, room numbers, and remarks. View-only access.</p>
                <button class="button secondary" type="submit">Continue as Guest</button>
            </form>
        </div>
    </section>
</main>
</body>
</html>
