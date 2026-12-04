
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>VRAMS Basic - About Us</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body>
<main class="dashboard about-page">
    <header class="topbar">
        <div>
            <p class="eyebrow">Cooperative Attendance</p>
            <h1>About VRAMS Basic</h1>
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
        <p class="eyebrow">Member Register and Attendance Management</p>
        <h2>Making cooperative attendance easier to manage.</h2>


<h1>Venue Room Assignment Management System (VRAMS Basic)</h1>

<p>
    VRAMS Basic is a web-based system developed for the
    Visayan Village Tagum Rural Waterworks and Multi-Services
    Cooperative (VITRUWASCO). It aims to simplify member
    registration management, attendance monitoring, and
    venue room assignment for cooperative events and activities.
</p>


    </section>

    <section class="about-section">
        <h2>Our Purpose</h2>
        <p>
            Managing a large member register and recording attendance can be
            time-consuming. VRAMS Basic provides a centralized place to search
            member information, maintain the member register, and record
            attendance in a more organized way.
        </p>
    </section>

    <section class="about-section">
        <h2>What the System Offers</h2>

        <div class="about-feature-grid">
            <article class="about-feature">
                <h3>Member Register</h3>
                <p>
                    Keep member information organized and make it easier
                    to find individual records.
                </p>
            </article>

            <article class="about-feature">
                <h3>Excel Import</h3>
                <p>
                    Import member records from Excel workbooks, with
                    preview and review features before applying changes.
                </p>
            </article>

            <article class="about-feature">
                <h3>Attendance Monitoring</h3>
                <p>
                    Record members as Present or Absent and review
                    attendance statistics.
                </p>
            </article>

            <article class="about-feature">
                <h3>Membership Classification</h3>
                <p>
                    View member classifications, including MIGS and
                    Non-MIGS, together with their available register details.
                </p>
            </article>

            <article class="about-feature">
                <h3>Attendance Export</h3>
                <p>
                    Export attendance records for reporting and
                    administrative reference.
                </p>
            </article>

            <article class="about-feature">
                <h3>Role-Based Access</h3>
                <p>
                    Provide different levels of access for administrators,
                    staff, and guests.
                </p>
            </article>
        </div>
    </section>

    <section class="about-section">
        <h2>How It Works</h2>

        <ol class="about-steps">
            <li>
                <strong>Prepare the member register</strong>
                <p>Administrators import and review member information.</p>
            </li>
            <li>
                <strong>Look up members</strong>
                <p>Staff can search the register during cooperative activities.</p>
            </li>
            <li>
                <strong>Record attendance</strong>
                <p>Authorized staff mark members as Present or Absent.</p>
            </li>
            <li>
                <strong>Review and export</strong>
                <p>Administrators can review attendance statistics and export records.</p>
            </li>
        </ol>
    </section>


<section class="about-section">
    <h2>Project Organization and Supervision</h2>

    <div class="organization-card">
        <h3>Visayan Village Tagum Rural Waterworks and Multi-Services Cooperative</h3>
        <p class="organization-acronym">VITRUWASCO</p>
        <p>
            The organization for which VRAMS Basic was developed,
            based on its operational needs and requirements.
        </p>
    </div>

    <div class="supervisor-card">
        <h3>Project Supervisor and Requesting Representative</h3>
        <p class="supervisor-name">LordJay Bacor Horil</p>
        <p>
            Head at VITRUWASCO, who requested and supervised
            the development of VRAMS Basic.
        </p>
    </div>
</section>


<section class="about-section">
    <h2>Development Team</h2>
    <p>
        VRAMS Basic was developed as an internship project under
        Vitruwasco's internship program.
    </p>

<div class="developer-card">
    <div class="developer-avatar">JB</div>

    <div>
        <div class="developer-heading">
            <span class="developer-number">02</span>
            <h3>Joelou Emmanuel Bioc</h3>
        </div>

        <p class="developer-role">System Developer</p>
        <p class="developer-affiliation">
            Vitruwasco Internship Program<br>
            First Batch | Academic Year 2026–2027
        </p>
    </div>
</div>
        <div class="internship-team-grid">
        <div class="intern-card"><span>01</span><strong>Ameliza Albores</strong></div>
        <div class="intern-card"><span>03</span><strong>Carielyn Dejaño</strong></div>
        <div class="intern-card"><span>04</span><strong>Rochelle Grace Delan</strong></div>
        <div class="intern-card"><span>05</span><strong>Zamra Zamierre Dionaldo</strong></div>
        <div class="intern-card"><span>06</span><strong>Hera Sheba Hermosora</strong></div>
        <div class="intern-card"><span>07</span><strong>Sheena May Inso</strong></div>
        <div class="intern-card"><span>08</span><strong>Pearl Ann Paquera</strong></div>
        <div class="intern-card"><span>09</span><strong>Jhuzl Genovia</strong></div>
        <div class="intern-card"><span>10</span><strong>Ruther Kendric Gocotano</strong></div>
        <div class="intern-card"><span>11</span><strong>Joshua Emmanuel Hechanova</strong></div>
        <div class="intern-card"><span>12</span><strong>Vince Neil John Lagang</strong></div>
        <div class="intern-card"><span>13</span><strong>Laurence Perater</strong></div>
    </div>

</section>

<section class="about-section">
    <h2>Technology Stack</h2>
    <p>
        VRAMS Basic was built using the following technologies
        and development tools:
    </p>

    <div class="technology-grid">
        <div class="technology-item">
            <strong>Laravel 13</strong>
            <span>Backend Framework</span>
        </div>
        <div class="technology-item">
            <strong>PHP 8.5</strong>
            <span>Server-Side Programming</span>
        </div>
        <div class="technology-item">
            <strong>PostgreSQL</strong>
            <span>Database Management</span>
        </div>
        <div class="technology-item">
            <strong>Supabase</strong>
            <span>Database Hosting</span>
        </div>
        <div class="technology-item">
            <strong>HTML5</strong>
            <span>Page Structure</span>
        </div>
        <div class="technology-item">
            <strong>CSS3</strong>
            <span>Interface Styling</span>
        </div>
        <div class="technology-item">
            <strong>JavaScript</strong>
            <span>Interactive Functionality</span>
        </div>
        <div class="technology-item">
            <strong>Tailwind CSS 4</strong>
            <span>CSS Framework</span>
        </div>
        <div class="technology-item">
            <strong>Vite</strong>
            <span>Frontend Build Tool</span>
        </div>
        <div class="technology-item">
            <strong>Laravel Excel</strong>
            <span>Excel Import and Processing</span>
        </div>
        <div class="technology-item">
            <strong>Render</strong>
            <span>Application Deployment</span>
        </div>
    </div>
</section>


    <footer class="about-footer">
        <h2>VRAMS Basic</h2>
        <p>A simpler way to manage cooperative member records and attendance.</p>
        <a class="button primary" href="{{ route('dashboard') }}">
            Return to Dashboard
        </a>
    </footer>
</main>
</body>
</html>
