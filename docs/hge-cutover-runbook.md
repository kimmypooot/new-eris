# HGE cutover runbook

Moving the Latin Honor database (HGE) from the old plain-PHP app (`hge_ml`) to
the HGE module of ERIS. Run it in order. Every step can be repeated; nothing
here writes to the old database or the old storage folder.

Commands run from the `new-eris` folder. "Old app" means `hge_ml`.

## 0. Before the day

- [ ] People who use HGE have IMIS accounts with the right ERIS role: **admin**
      sees every HGE page, **user** sees only Look-Up, School Records and Help.
      Roles come from IMIS; HGE has no accounts of its own.
- [ ] `.env` is set (see `.env.example`, HGE section):
  - `HGE_LEGACY_DB_DATABASE` – the old database name (`hge_masterlist`). The
    ERIS database user needs read access to it.
  - `HGE_AI_KEY_1` … `HGE_AI_KEY_5` and `HGE_AI_PROVIDER_n` – **new** keys. The
    keys in the old app's `app_settings` table (and in any SQL backup of it) are
    exposed in plain text: rotate them at the provider and never reuse them.
    Optional `HGE_AI_EXPIRY_n` (`YYYY-MM-DD`) makes ERIS skip a key after that
    date and warn a week before.
  - `HGE_GHOSTSCRIPT_PATH` and `HGE_TESSERACT_PATH` if the programs are not on
    the PATH. Ghostscript splits long PDFs; Tesseract reads scanned lists.
  - `HGE_ROOT` only if the private files should live outside
    `storage/app/private/hge`.
  - Leave `HGE_QUEUE_CONNECTION` at its default (`hge`) in production.
- [ ] Ghostscript and Tesseract are installed on the server (optional but
      recommended: without them long PDFs cannot be split and scanned lists
      cannot be read by OCR).
- [ ] `php artisan migrate` has been run.
- [ ] A queue worker is running and restarts itself if it stops:
      `php artisan queue:work hge --queue=hge --timeout=320`
      (Supervisor on Linux; a service wrapper such as NSSM on Windows.) Restart
      it after every deployment.

## 1. Freeze the old app

Tell the HGE staff the day and time. Then stop them writing: take `hge_ml` out of
service (stop its web site, or point it at a "moved" page). From here the old
database and `hge_ml/storage` must not change.

## 2. Take a safety copy

- Dump the old database (`hge_masterlist`) to a file kept off the server.
- Copy the `hge_ml/storage` folder (`pdfs`, `templates`, `recycle_bin`).

Keep both until section 8.

## 3. Import the data

```
php artisan hge:import --dry-run     # runs everything, then rolls back
php artisan hge:import
php artisan hge:import-files C:\path\to\hge_ml\storage
```

- `hge:import` copies schools, uploads, graduates, applications, drafts, the
  recycle bin, the bulk-filing review list, duplicate findings, OCR keywords and
  the activity log. Rows keep their old ids. API keys are **not** copied.
- `hge:import-files` copies the list files (PDFs and templates) and the
  recycle-bin files onto the private `hge` disk, and prints any upload whose
  file is still missing.

Both are safe to run again.

## 4. Prove nothing was lost

```
php artisan hge:parity
```

It compares the old database with ERIS table by table: row counts, a fingerprint
of the content of schools, uploads, graduates and applications, and the
dashboard figures for every year (on record, applied, approved, received in the
year). It must end with **"all match"**. If anything differs, the old app was
probably still in use: run `hge:import` again, then `hge:parity` again. Use
`--differences` to list only what differs.

Do this while the old app is frozen. After people start using ERIS, the two
sides legitimately drift apart.

## 5. Check the installation

```
php artisan hge:ready
```

A **FAIL** must be fixed before go-live; a **WARN** is something to read.

| Check | What it means |
| --- | --- |
| Private file storage | The `hge` disk is writable. |
| Imported data | Graduates exist. |
| Uploaded list files | Every upload's file is on the disk. Fix with `hge:import-files`. |
| Recycle bin files | Items without a file cannot be restored. |
| Extraction queue | The connection exists. `sync` is only for development. |
| Ghostscript / Tesseract | Optional tools; see section 0. |
| AI keys | At least one usable key, none expired. |
| Who did what | Imported uploads and activity entries with no ERIS user yet (section 6). |
| Application dates | Applications dated before the graduate graduated (section 7). |
| Extractions waiting | Uploads with no records yet. |
| Environment | `APP_DEBUG` must be off in production. |

## 6. Link the old staff to ERIS users

The old usernames are matched to ERIS users by username (case-insensitive). People
who have not signed in to ERIS yet have no user, so their rows show no name.
After each of them has signed in through IMIS once:

```
php artisan hge:import
```

It links their uploads, applications and activity-log entries. Repeat it whenever
someone new signs in; it is cheap.

## 7. Known data findings

From the 2026-11-05 backup (157 uploads, 14,487 graduates, 5,452 applications,
47 schools): no duplicate groups, and **one** application dated before its
graduate graduated: *Fulgar, Romalyn Macalos*. Review it with
`php artisan hge:audit-application-dates`. Add `--apply` only if you want it
removed: that saves a CSV copy to the `hge` disk (`reports/`) and puts the
graduate back to "not applied".

## 8. Go live

1. Run sections 3 to 5 once more if anything changed since.
2. Open ERIS as an admin and check, in this order: **HGE Dashboard** (year
   figures), **Honor Grad Look-Up** (search a known graduate), **School Records**
   (open an upload and its PDF), **Upload Hon Grad List** (a small test list),
   **Admin Tools** (create a backup, download it, delete it).
3. Tell the staff the new address. The old app stays switched off.

## 9. Afterwards

- Keep the old database dump and `hge_ml/storage` copy for at least one full
  filing season, then archive them. Never put the old backup file back on a
  web-reachable path: it contains the old keys.
- Create a backup in **Admin Tools** regularly (a zip of one CSV per HGE
  table), and keep the server's own database backups as usual.
- Remove `HGE_LEGACY_DB_DATABASE` from `.env` once the old database is archived.

## Rollback

Until staff have filed anything in ERIS, going back is only: switch the old app
on again. After that the two sides differ and **there is no automatic way back**,
so decide in the first days. Anything done in ERIS is kept in its audit log
(Activity Log page) and in Admin Tools backups.

## Troubleshooting

- **An upload says "THE AI TOOK TOO LONG"**: open it from School Records and use
  *Continue extraction*; pages already read are kept.
- **Extractions never start**: the queue worker is not running (or is running an
  old copy of the code). Restart it.
- **"Ghostscript not found"** on a PDF: install it and set `HGE_GHOSTSCRIPT_PATH`.
- **Every key fails**: check `hge:ready` for expired or missing keys, then the
  provider's quota.
