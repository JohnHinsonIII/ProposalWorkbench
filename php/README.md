# Proposal Workbench — PHP/SQLite build

`index.php` is a single-file deployment of the app with a real server behind it. It is generated from `../index.html` (UI and browser logic) and `../tools/server.php` (server). Don't edit `index.php` directly. Edit those two files, then run:

```
python3 tools/build_php.py
```

## Deploy

1. Use PHP 8.1 or later with the `pdo_sqlite` extension (standard on Hostinger and GatorHost).
2. Upload `index.php` to a folder, for example `public_html/proposal-workbench/`.
3. Open it in a browser. The first request creates:
   - `data/workbench.sqlite`: users, proposals, uploads index, activity log and mail queue
   - `data/uploads/<proposal>/`: the original RFP and amendment files
   - `logs/app.log`: server errors
   - a `.htaccess` file in both folders that blocks web access (Apache/LiteSpeed). On nginx, deny `/data` and `/logs` in the site config.
4. Use HTTPS so the session cookie is sent with the `Secure` flag.

## Configuration (top of `index.php`, or `tools/server.php` before building)

| Setting | Default | Meaning |
| --- | --- | --- |
| `DEMO_MODE` | `true` | User picker, no passwords, no lockout. Set to `false` for real sign-in. |
| `DEFAULT_PASSWORD` | `ChangeMe!2026` | Password for the six seeded users when demo mode is off. Change it, or change each user's password on the Users page. |
| `MAIL_ENABLED` | `false` | Send queued notifications with PHP `mail()`. |
| `MAIL_FROM` | `proposal-workbench@example.com` | Sender address. |
| `MAX_UPLOAD_MB` / `MAX_PROJECT_MB` | 50 / 25 | Upload and per-proposal size limits. Raise `upload_max_filesize` and `post_max_size` in PHP to match. |

## What the server does (Phase 1)

- **Sign-in:** demo picker, or email and password (bcrypt via `password_hash`), with session-ID regeneration and a limit of 10 failed sign-ins per IP per 15 minutes.
- **Users and roles:** stored in SQLite. Only Admins can manage users, and an Admin can't remove their own Admin role.
- **Permission check on every save:** each browser action maps to a permission (`ACTION_PERM`). Writers can edit only the matrix rows they own and can't reassign them.
- **Optimistic locking:** each proposal has a version number. A stale save gets HTTP 409, and the browser reloads the latest copy.
- **CSRF token** on every API call, plus `SameSite=Strict` and `HttpOnly` cookies.
- **Original files** saved under `data/uploads/`, with a type whitelist (PDF, DOCX, TXT, MD) and a size limit.
- **Activity log** written server-side for each action, independent of the browser.
- **Email queue:** new notifications are recorded in `mail_queue` and sent when `MAIL_ENABLED` is on.

Parsing, shredding, amendment diffing and gap checks still run in the browser, and each proposal is stored as one JSON document.

## Tested

- Saves persist across reloads, including demo data, an applied amendment and drafts.
- A Writer editing someone else's row gets 403. A Writer applying an amendment gets 403.
- A save from a stale copy gets 409, and the browser reloads.
- With demo mode off, no users are listed before sign-in, a wrong password is rejected, and a missing CSRF token is rejected.

## Phase 2 (next)

- Normalize the proposal JSON into the tables in `docs/MIGRATION.md` for reporting and row-level locking.
- Parse PDF and DOCX on the server (pdftotext, PhpWord) and move extraction and diffing into PHP.
- Add SMTP (PHPMailer) and a password-reset flow.
- Add LLM-assisted extraction, linking and cited drafting behind the same actions.
