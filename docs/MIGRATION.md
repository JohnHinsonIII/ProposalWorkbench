# Migration to PHP/SQLite

**Status:** Phase 1 is done. `php/index.php` stores each proposal as one JSON document with server-side auth, roles, permission checks, uploads, an activity log and a mail queue. The schema below is the Phase 2 target (normalized tables).

## SQLite schema

```sql
-- SQLite schema for the PHP build (one row per object; JSON columns where noted)
CREATE TABLE users       (id TEXT PRIMARY KEY, name TEXT, email TEXT UNIQUE, role TEXT, password_hash TEXT);
CREATE TABLE projects    (id TEXT PRIMARY KEY, name TEXT, created TEXT, req_seq INTEGER, facts_json TEXT, rates_json TEXT, settings_json TEXT);
CREATE TABLE documents   (id TEXT PRIMARY KEY, project_id TEXT, name TEXT, kind TEXT, ver TEXT, file_path TEXT, chars INTEGER, uploaded_at TEXT, uploaded_by TEXT);
CREATE TABLE paragraphs  (id TEXT PRIMARY KEY, project_id TEXT, ref TEXT, section TEXT, text TEXT, heading INTEGER, sort INTEGER);
CREATE TABLE requirements(id TEXT PRIMARY KEY, project_id TEXT, num INTEGER, para_ref TEXT, section TEXT, type TEXT, text TEXT, disq INTEGER,
                          l_ref TEXT, m_ref TEXT, pws_ref TEXT, owner TEXT, status TEXT, location TEXT, evidence TEXT, notes TEXT, ver TEXT, active INTEGER);
CREATE TABLE req_history (id INTEGER PRIMARY KEY AUTOINCREMENT, req_id TEXT, ver TEXT, ts TEXT, change TEXT, old_text TEXT, new_text TEXT);
CREATE TABLE outline     (id TEXT PRIMARY KEY, project_id TEXT, num TEXT, title TEXT, level INTEGER, volume TEXT, parent TEXT, pages REAL, owner TEXT, m_para_ref TEXT, is_task INTEGER, task_ref TEXT, sort INTEGER);
CREATE TABLE drafts      (outline_id TEXT PRIMARY KEY, project_id TEXT, text TEXT, updated_at TEXT, updated_by TEXT);
CREATE TABLE amendments  (id TEXT PRIMARY KEY, project_id TEXT, ver TEXT, name TEXT, mode TEXT, status TEXT, ack INTEGER, uploaded_at TEXT, uploaded_by TEXT, applied_at TEXT, applied_by TEXT,
                          changes_json TEXT, actions_json TEXT, fact_changes_json TEXT);
CREATE TABLE qa          (id TEXT PRIMARY KEY, project_id TEXT, question TEXT, answer TEXT, status TEXT, affects TEXT, ts TEXT, by_user TEXT);
CREATE TABLE themes      (id TEXT PRIMARY KEY, project_id TEXT, title TEXT, risk TEXT, proof TEXT, node TEXT);
CREATE TABLE lcats       (id TEXT PRIMARY KEY, project_id TEXT, name TEXT, level TEXT, rate REAL);
CREATE TABLE staffing    (id TEXT PRIMARY KEY, project_id TEXT, task TEXT, lcat TEXT, hours REAL);
CREATE TABLE reviews     (id TEXT PRIMARY KEY, project_id TEXT, color TEXT, node TEXT, finding TEXT, comment TEXT, ts TEXT, by_user TEXT);
CREATE TABLE activity_log(id TEXT PRIMARY KEY, project_id TEXT, ts TEXT, user_id TEXT, action TEXT, detail TEXT);
CREATE TABLE mail_queue  (id TEXT PRIMARY KEY, project_id TEXT, ts TEXT, to_user TEXT, to_email TEXT, subject TEXT, body TEXT, status TEXT);
```

## API actions (`api.php?action=…`)

- `auth.login`
- `auth.logout`
- `users.save`
- `users.delete`
- `projects.create`
- `projects.select`
- `projects.rename`
- `projects.delete`
- `docs.ingest`
- `docs.delete`
- `reqs.update`
- `reqs.add`
- `reqs.relink`
- `facts.update`
- `outline.generate`
- `outline.update`
- `outline.add`
- `outline.home`
- `outline.delete`
- `drafts.save`
- `amend.apply`
- `amend.discard`
- `amend.ack`
- `qa.save`
- `qa.delete`
- `themes.save`
- `themes.delete`
- `pricing.rates`
- `pricing.lcat`
- `pricing.lcatDelete`
- `pricing.staff`
- `pricing.staffDelete`
- `reviews.save`
- `reviews.delete`
- `settings.update`
- `mail.markSent`
- `data.import`
- `data.reset`

## Checklist

1. Create `data/` and `logs/`; run the schema in `data/workbench.sqlite`.
2. Port each `Handlers[action]` in `index.html` to a PHP case; keep `PERMS` as the server-side role check.
3. Swap `API.call` for `fetch('api.php?action=…')` — the UI already awaits every call.
4. Store uploads under `data/uploads/<project>/`; parse server-side (pdftotext / PhpWord) or keep browser parsing and post the text.
5. Send `mail_queue` rows with `mail()` or SMTP.
6. Optional: add LLM-assisted extraction, linking and cited drafting behind the same endpoints, with every output tied to a paragraph ref.
7. Seed the database from the app's JSON export (Data & Migration → Export everything).
