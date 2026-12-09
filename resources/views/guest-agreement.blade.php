<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>VRAMS Basic - Guest Privacy Agreement</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body>
<main class="access-page">
    <section class="access-panel">
        <header class="access-heading">
            <p class="eyebrow">Cooperative Attendance</p>
            <h1>VRAMS Basic</h1>
            <h2>GUEST ACCESS – DATA PRIVACY AND CONFIDENTIALITY AGREEMENT</h2>
            <p class="muted">
                Please read and understand this agreement before accessing Guest Mode.
            </p>
        </header>

        <div class="agreement-content">
            <p>
                By selecting "Agree and Continue," I acknowledge that I have read,
                understood, and agreed to the following terms before accessing the
                Venue Room Assignment Management System (VRAMS Basic).
            </p>

            <h3>1. Purpose of Access</h3>
            <p>
                I understand that VRAMS Basic is a system used by
                <strong>Visayan Village Tagum Rural Waterworks and Multi-Services
                Cooperative (VITRUWASCO)</strong> to manage member records, attendance
                information, and other information necessary for its cooperative
                activities.
            </p>
            <p>
                My access as a guest is limited to legitimate viewing purposes
                authorized by the cooperative. I agree not to use any information
                obtained through the system for purposes other than those authorized
                by the cooperative.
            </p>

            <h3>2. Personal Data and Confidentiality</h3>
            <p>
                I understand that information displayed in VRAMS Basic may include
                personal information such as:
            </p>
            <ul>
                <li>Members' full names and identification details.</li>
                <li>Membership status.</li>
                <li>Attendance records and participation information.</li>
                <li>Room assignments and other event-related information.</li>
                <li>Contact details or other personal information, if available in the system.</li>
            </ul>
            <p>
                I understand that some information may be classified as sensitive
                personal information under the Data Privacy Act of 2012
                (Republic Act No. 10173).
            </p>
            <p>
                I agree to treat all information I access through the application
                as confidential and private, and not disclose it to unauthorized
                individuals.
            </p>

            <h3>3. Responsible Use of Information</h3>
            <p>I agree that I will not:</p>
            <ul>
                <li>Disclose, distribute, publish, or share member information with unauthorized individuals.</li>
                <li>Use accessed information for personal, commercial, or any other purpose not authorized by the cooperative.</li>
                <li>Copy, photograph, screenshot, download, or reproduce information unless expressly authorized.</li>
                <li>Attempt to access restricted features, modify records, or obtain information beyond my authorized guest permissions.</li>
            </ul>

            <h3>4. Data Protection and Security</h3>
            <p>
                I agree to take reasonable precautions to prevent unauthorized
                access, disclosure, or misuse of information displayed in the
                application.
            </p>
            <p>
                I will not share access to the application with unauthorized
                individuals. I will also ensure that I properly leave Guest Mode
                or close my session after use.
            </p>
            <p>
                I agree to report any suspected unauthorized access, disclosure,
                or security incident to the cooperative through its designated contact:
            </p>
            <p>
                <strong>Contact Person:</strong> LordJay Bacor Horil<br>
                <strong>Email Address:</strong>
                <a href="mailto:visayanvillagewaterworks2009@gmail.com">
                    visayanvillagewaterworks2009@gmail.com
                </a>
            </p>
            <p>
                I will report such incidents as soon as reasonably possible after
                becoming aware of them.
            </p>

            <h3>5. Limited Guest Access</h3>
            <p>
                I understand that Guest Mode provides limited, view-only access
                to the application.
            </p>
            <p>
                I am not authorized to add, edit, delete, import, export, or otherwise
                manage member records unless the cooperative expressly grants me
                permission to do so.
            </p>

            <h3>6. Legal Compliance</h3>
            <p>
                I understand that the cooperative is responsible for handling
                personal information in accordance with applicable data privacy
                laws, including the Data Privacy Act of 2012 (Republic Act No. 10173),
                its implementing rules and regulations, and applicable National
                Privacy Commission issuances.
            </p>
            <p>
                I agree to respect the privacy rights of cooperative members and
                comply with the confidentiality and responsible-use obligations
                stated in this agreement.
            </p>
            <p>
                If I am legally required to disclose information through a court
                order or other lawful process, I will, where legally permitted,
                notify the cooperative before making the disclosure and coordinate
                with its authorized representative.
            </p>

            <h3>7. Monitoring and Accountability</h3>
            <p>
                I understand that the cooperative may monitor or review the use
                of VRAMS Basic for security, operational, and accountability
                purposes, subject to applicable data privacy requirements and
                its privacy policies.
            </p>

            <h3>8. Continuing Confidentiality</h3>
            <p>
                I understand that my responsibility to protect confidential
                information does not end when I leave Guest Mode or stop using
                the application.
            </p>
            <p>
                I agree to continue protecting information I accessed through
                VRAMS Basic and not disclose or misuse it after my access has ended.
            </p>

            <h3>9. Violation of Agreement</h3>
            <p>
                I understand that failure to comply with this agreement may
                result in termination of my access, action under the cooperative's
                policies, and legal liability under applicable laws, including
                data privacy laws.
            </p>

            <h3>10. Acknowledgment and Agreement</h3>
            <p>
                By selecting <strong>"Agree and Continue,"</strong> I confirm that
                I have read and understood this Data Privacy and Confidentiality
                Agreement.
            </p>
            <p>
                I voluntarily agree to comply with its conditions and understand
                that I will not be allowed to access Guest Mode unless I accept
                this agreement.
            </p>
        </div>

        <form action="{{ route('access.guest') }}" method="POST">
            @csrf

            @if($errors->any())
                <div class="alert error" role="alert">
                    @foreach($errors->all() as $error)
                        <div>{{ $error }}</div>
                    @endforeach
                </div>
            @endif

            <label class="agreement-acceptance">
                <input
                    type="checkbox"
                    name="agreement_accepted"
                    value="1"
                    required
                >
                I have read, understood, and agree to the terms above.
            </label>

            <div class="access-options">
                <button class="button primary" type="submit">
                    Agree and Continue
                </button>

                <a class="button secondary" href="{{ route('access.show') }}">
                    Decline and Return
                </a>
            </div>
        </form>
    </section>
</main>
</body>
</html>
