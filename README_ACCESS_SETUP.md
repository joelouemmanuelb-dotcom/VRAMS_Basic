# VRAMS Basic access modes setup

This update introduces three session-based access modes:

- **Admin**: all existing functions, including member imports, duplicate review, attendance, export, and clear-session safeguards.
- **Staff**: member lookup and Present/Absent attendance updates.
- **Guest**: read-only member lookup showing only MemberID, Name, Status, Room No., and Remarks.

## Configure the two security codes

The application expects bcrypt hashes in these environment variables:

- `ADMIN_ACCESS_CODE_HASH`
- `STAFF_ACCESS_CODE_HASH`

Generate each hash on a trusted computer. Replace the example text with the security code you choose:

```powershell
php -r "echo password_hash('YOUR_ADMIN_CODE', PASSWORD_BCRYPT), PHP_EOL;"
php -r "echo password_hash('YOUR_STAFF_CODE', PASSWORD_BCRYPT), PHP_EOL;"
```

Set the resulting hashes (not the plain codes) in the local `.env` file and in the Render service's Environment settings. Do not commit real codes or hashes to GitHub. After changing Render environment variables, redeploy the service.

The two codes should be different. Share the staff code only with the staff who are responsible for attendance. The admin code should remain with the administrator.

## Access behavior

The application opens on an access-selection page. Admin and Staff enter their respective codes; Guest enters without a code. The selected role is stored in the Laravel session. Use **Leave mode** in the dashboard to return to the access-selection page.

No per-user accounts, unique staff codes, or request rate limits are added. Backend middleware enforces permissions on every protected route; hiding interface controls is not the only protection.
