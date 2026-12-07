<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>VRAMS Basic - Change Password</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body>
<main class="dashboard about-page">
    <header class="topbar">
        <div>
            <p class="eyebrow">Account Security</p>
            <h1>Change Security Code</h1>
        </div>

        <div class="topbar-actions">
            <button type="button" class="button secondary" data-theme-toggle>
                Dark mode
            </button>

            <a class="button secondary" href="{{ route('dashboard') }}">
                Back to Dashboard
            </a>
        </div>
    </header>

    <section class="about-hero">
        <p class="eyebrow">VRAMS Basic Security</p>
        <h2>Keep your access code secure.</h2>
        <p>
            You can update your Admin or Staff security code here.
            For your protection, you must first verify your current code
            before setting a new one.
        </p>
    </section>

    <section class="about-section">
        <h2>Update Your Security Code</h2>

        @if (session('success'))
            <div class="alert success" role="status">
                {{ session('success') }}
            </div>
        @endif

        @if ($errors->any())
            <div class="alert error" role="alert">
                @foreach ($errors->all() as $error)
                    <p>{{ $error }}</p>
                @endforeach
            </div>
        @endif

        @if (!$verified)
            <div class="about-feature">
                <h3>Step 1: Verify Current Security Code</h3>

                <p>
                    Enter your existing security code to confirm
                    that you are authorized to make this change.
                </p>

                <form method="POST" action="{{ route('password.verify') }}">
                    @csrf

                    <div class="form-group">
                        <label for="current_code">Current Security Code</label>
                        <input
                            type="password"
                            id="current_code"
                            name="current_code"
                            class="form-control"
                            autocomplete="current-password"
                            required
                        >
                    </div>

                    <button type="submit" class="button primary">
                        Verify Current Code
                    </button>
                </form>
            </div>
        @else
            <div class="about-feature">
                <h3>Step 1: Verification Successful</h3>
                <p>
                    Your current security code has been verified.
                    You can now enter your new security code.
                </p>
            </div>

            <div class="about-feature">
                <h3>Step 2: Set New Security Code</h3>

                <p>
                    Your new code must contain at least 8 characters.
                    Make sure both entries match.
                </p>

                <form method="POST" action="{{ route('password.update') }}">
                    @csrf

                    <div class="form-group">
                        <label for="new_code">New Security Code</label>
                        <input
                            type="password"
                            id="new_code"
                            name="new_code"
                            class="form-control"
                            autocomplete="new-password"
                            minlength="8"
                            required
                        >
                    </div>

                    <div class="form-group">
                        <label for="new_code_confirmation">
                            Confirm New Security Code
                        </label>
                        <input
                            type="password"
                            id="new_code_confirmation"
                            name="new_code_confirmation"
                            class="form-control"
                            autocomplete="new-password"
                            minlength="8"
                            required
                        >
                    </div>

                    <button type="submit" class="button primary">
                        Save New Security Code
                    </button>
                </form>

                <p class="text-muted">
                    For security, verification expires after five minutes.
                    After successfully changing your code, you will need
                    to log in again.
                </p>
            </div>
        @endif
    </section>

    <footer class="about-footer">
        <h2>VRAMS Basic</h2>
        <p>Protect your access to cooperative member records and attendance.</p>

        <a class="button secondary" href="{{ route('dashboard') }}">
            Return to Dashboard
        </a>
    </footer>
</main>
</body>
</html>
