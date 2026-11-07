# ERIS migration plan

ERIS (Examination-Related Information System) is being rebuilt from the legacy
PHP app at `../eris/eris` (reference only, never edit it) as a Laravel + Vue 3
+ Inertia + Tailwind + MySQL app, a separate app under the IMIS hub like
JPortal. Staff sign in only through IMIS SSO.

This plan comes from reading the legacy file layout and the SQL its pages run.
It has not been confirmed with the office. Items marked **(ask)** need an
answer before that phase starts.

## What the legacy app contains

| Area | Where | Main tables | Notes |
| --- | --- | --- | --- |
| ~~Applicant tracking (the top-level app: clients, applications, returned documents, reports)~~ **discontinued** | `eris/*.php`, `eris/backend/` | `sets_clients`, `sets_clients_logs`, `sets_returned_documents`, `sets_office` | The root app and `esd/sets` use the same `sets_*` tables. **(ask)** whether they are one module. |
| ~~SETS~~ **discontinued** (replaced by a newer system) | `esd/sets/`, `esd/index_sets_*` | `sets_clients` (most-used table), `sets_office` | Dashboard, manage applications, returns, logs. |
| COMEX (computer-based exam schedules, slots, examinees, payment OR no., emails) | `esd/comex_*`, `esd/*_comex_*` | `comex_slots`, `comex_examinees`, `comex_examinee_logs` | Sends advisory emails; QR scanner (`scanner.php`, `connect_qr.php`, DB `qr_exam`). |
| ENLOOKUP (public examination schedule lookup) | `esd/enlookup/` | `enlookup_exam_schedules`, `enlookup_examinees` | Likely the only public-facing part. **(ask)** |
| ATON (splits a multi-page PDF into per-examinee certificates, signatories, audit log) | `esd/aton/` | `esd_aton_uploads`, `esd_aton_splits`, `esd_aton_signatories`, `esd_aton_audit_log` | Has its own Node/Tailwind build and PDF text extraction. Needs a PDF library decision. |
| OSUS (requests, tasks, activity log, takeover notifications) | `esd/osus/` | `osus_requests`, `osus_tasks`, `osus_task_uploads`, `osus_activity_log`, `osus_takeover_notifications` | |
| PROCTAD (proctors / test administrators) | `esd/proctad/`, `esd/proctad_legacy/` | `proctad_*` | A Laravel PROCTAD already exists at `../proctad` and signs in through the hub. Treat as **out of scope**, link to it. **(ask)** |
| Shared exam reference data | `esd/*exam_types*`, `*exam_dates*`, `*designation*`, `*eligibility*` | `exam_types`/`type_exam`, `exam_dates`, `proctad_exam_type`, `proctad_exam_dates`, `proctad_designation` | Several overlapping copies. Normalise once. |
| Databases of examinees by exam (SPELS, CAT, SME, etc.) | `esd/db_*.php`, `fetch_db*`, `import*.php` | `db_*` tables | Imports from spreadsheets. |
| Payroll export for test administrators | `generate_payroll.php`, `payroll_template.xlsx` | `proctad_ta_record` | Probably belongs with PROCTAD. **(ask)** |
| Accounts | `users_cscro8`, `system_access`, `pw-mgmt.php` | | Replaced by IMIS accounts and `application_roles`. Do not port passwords. |

## Target design

- Same conventions as IMIS and JPortal: JavaScript only, thin controllers,
  business logic in the backend, design tokens in `resources/css/app.css`.
- Authentication: IMIS SSO only (`Auth\ImisSsoController`). Roles are the
  `application_roles.code` that IMIS sends. `App\Enums\UserRole` holds
  placeholder roles (`admin`, `user`); replace them with the real legacy
  roles once mapped. **(ask)**
- Authorization: a policy per model plus route `->can()` checks, as JPortal
  does. Examinee data is personal data under RA 10173, so reads by staff
  should be audited (`AuditLog::record()`).
- Own database `eris`. The legacy database is read through the `legacy`
  connection (`LEGACY_DB_*`) by import commands only, which are idempotent,
  keep legacy ids, and print a report of skipped rows.
- Executive Dashboard: expose `/api/imis/summary` once there are figures
  (`../new-imis/docs/executive-feed.md`).

## Phases

0. **Discovery.** Confirm the **(ask)** items. Dump the legacy schema
   (`SHOW CREATE TABLE`) and row counts; the legacy app creates some tables
   at runtime (ATON), so read the live database rather than only the code.
1. **Foundation. Done.** App scaffold from JPortal, IMIS SSO sign-in,
   staff layout and components, audit log, tests.
2. **Reference data.** Exam types, exam dates, designations, offices;
   one normalised copy each, with an import from the legacy tables.
3. **COMEX.** Schedules, slots, examinees, payment OR numbers, advisory
   emails (queued), QR check-in.
4. **SETS / applicant tracking.** Clients, application status, returned
   documents, logs, dashboard and monthly reports.
5. **ENLOOKUP.** Public schedule lookup, rate limited, no personal data in
   the response beyond what the legacy page showed.
6. **OSUS.** Requests, tasks, uploads, activity log, takeover notices.
7. **ATON.** Certificate splitting, signatories, audit log.
8. **Cutover.** Import runbook and a readiness check command, as JPortal
   has (`CUTOVER_RUNBOOK.md`, `eris:cutover-check`).

Order after phase 2 can change: start with whichever module staff use most.
`sets_clients` and `proctad_*` are the most queried tables in the legacy code.
## Ported so far

- **ENLOOKUP management** (`/enlookup`, admin only): schedules (add, edit,
  delete with their examinees), examinee list with search and sort, CSV import
  (header row required: `lname, fname, mname, date_birth, examinee_no`).
  Tables `enlookup_schedules`, `enlookup_examinees`, `enlookup_import_logs`.
  The **public** lookup page is the site's home (/), ported from the legacy
  `enlookup` site (`../enlookup`): see below.
- **ONSA** (`/onsa`, `/onsa/import`, both roles): the five legacy `db_onsa_*`
  tables are one `onsa_examinees` table keyed by `exam`. The CSV is positional
  (no header needed), as before.
- **COPI** (`/copi`, admin only): records with a resolution file. Files are on
  the private disk at `copi/{date}/{resolution no}/`, the legacy layout, and
  are served through `/copi/{id}/file` instead of a public URL.

Behaviour that differs from the legacy app, on purpose:

- A repeated examinee number in an ENLOOKUP or ONSA import updates that person;
  the legacy ONSA import added a second row every time.
- ONSA lists are paged and searched on the server instead of loading every row.
- Opening an examinee list, importing, and downloading a COPI file are written
  to `audit_logs` (personal data, RA 10173).

Not yet done for these three: importing the legacy data (the legacy tables
are not in the local database, so the import commands wait for a copy of them),
copying the legacy `uploads/copi/` files into `storage/app/private/copi/`, and
**(ask)** what the ONSA "Sex" column really holds (the legacy column is called
`pwd_status`; it is kept as `pwd_status`).
- **COMEX** (`/comex/schedules`, both roles): exam dates with slots and the
  published-to-COMEXAMS switch, upcoming and past; the examinees of a date
  (add, edit, official receipt, move to another date, purge unpaid, history,
  CSV export); the yearly report. Recording the first official receipt emails
  the examinee (`App\Mail\ComexConfirmation`, same wording as before).
  Tables `comex_schedules`, `comex_examinees`; an examinee's history is the
  audit log.
  - A slot is held by an examinee with an OR number; slots left are counted,
    not stored. The legacy app kept a counter that staff adding an examinee
    decreased and recording a receipt decreased again, so it drifted.
  - A date with examinees cannot be deleted (the legacy app left them orphaned).
  - Not ported: the applicants' own registration site (`comexams`, which
    reads the published dates) and the QR attendance scanner (`scanner.php`,
    database `qr_exam`); both are separate systems. Decide whether ERIS
    should serve the published dates to COMEXAMS as an API.
  - **Security:** the legacy COMEX email scripts hold Gmail app passwords in
    plain text (`update_comex_orno.php`, `send_email_advisory.php`,
    `send_email-examinees.php`, `send_email_comex.php`). Rotate them; ERIS
    uses Laravel's `MAIL_*` settings instead.

SETS (special eligibility tracking) is discontinued and no longer in the
sidebar.

- **Public ENLOOKUP page**: its own app, `../new-enlookup` (a separate site,
  like the legacy `enlookup.cscro8.com`). It has no sign-in and only reads
  `enlookup_schedules` and `enlookup_examinees` from this app's database through
  a read-only connection, so ERIS keeps owning that data. Nothing about it
  lives in ERIS; see that app's README.
- **Dashboard** (`/dashboard`): as the legacy ERIS dashboard, analytics on the
  left (header card, key-metric tiles, upcoming COMEX slot bars, backup card)
  and the module cards on the right, under the sidebar's headings. The figures
  are `App\Support\DashboardMetrics`. A tile shows only for a role that can
  open the page it links to. The legacy tiles for Pending and Granted SPELS,
  Green Card eligibles and test administrators are not here yet: they join when
  those modules are ported (SETS is discontinued; PROCTAD is its own app).
- **SPELS central database** (`/spels-database`, both roles): the list of
  eligibles per eligibility (ten, as in the legacy dropdown) with search and
  sort; CSV import (positional, no header needed, dates as `YYYY-MM-DD` or
  `MM/DD/YYYY`) and delete-all per eligibility (administrators only); backups.
  The ten legacy `db_*` tables are one `spels_eligibles` table keyed by
  `eligibility`.
  - A repeated certificate number updates that person (the legacy import
    appended a duplicate). **(ask)** whether certificate numbers are unique
    within an eligibility; if not, the unique key `(eligibility, certno)` has
    to go.
  - A backup is a zip of one CSV per eligibility on the private disk, listed
    and downloaded in the app. The legacy backup scripts (`backup.php`,
    `file_listing.php`, `send_email.php`) are not in the copy I was given,
    so I did not port the "email the backup" step; a personal-data dump should
    not travel by email. The legacy page also had an unused hard-coded
    password in its JavaScript.
  - Not ported: the Green Card database (`db_greencard`) is a separate module.
- **Database of Green Card** (`/greencard`, both roles): a searchable, sortable
  list of the scanned cards (one JPG per person, 1,266 files and about 600 MB
  in the legacy folder) and a viewer with download. Like the legacy page it is
  read-only and has no table: the folder is the database. Cards live on the
  private `greencards` disk (`GREENCARD_ROOT`) and are served only through the
  app; each view and download is written to the audit log, since a card is one
  person's record. Load them with
  `php artisan eris:import-greencards "<legacy esd/files/Database of Green Card>"`
  (safe to repeat). Adding or removing single cards in the app is not built;
  say if staff need it.
  - **(ask)** Three legacy files do not follow the "Last, First M." naming
    (`Larida. Maria A..jpg`, `Naputo,Nerio B..jpg`, `Veloria Jennifer E..jpg`);
    they list and open fine, but their names sort oddly.
## Decisions (2026-11-07)

- **ETTS** is already migrated to the VILT stack (`../etts-v2`); ERIS only links to it.
- **PROCTAD**, including the test administrator payroll export, is already in `../proctad`; ERIS only links to it.
- **COMEXAMS** (the applicants' registration site) is not deployed until the Central Office announces the new Computerized Examination. ERIS does not serve the published dates to it yet.

## OSUS (in progress)

- **Foundation** (`/osus`, admin only): tasks per tool, access requests the
  holder grants or denies, administrator takeover with a notice to the holder,
  mark idle, all audited. Tables `osus_tasks`, `osus_task_uploads`,
  `osus_requests`, `osus_takeover_notifications`. Uploaded files are on the
  private disk (the legacy app kept them base64 in the table).
- **Duplicate Checker** (`/osus/duplicate-checker`): upload `.xlsx`, `.xls` or
  `.csv` (first row is the header, 50,000 rows at most), choose a column, see the
  repeated values grouped, edit cells in place, download `.xlsx`.
  - Differs from legacy: blank cells are not counted as duplicates of each
    other; work is kept in the task, not the PHP session; `.xls` is accepted.
  - A task is held by its uploader; anyone else asks for it on `/osus`.
- **Excel Merger** (`/osus/excel-merger`): upload 2 to 20 files (`.xlsx`, `.xls`,
  `.csv`); the first sets the header, a file with a different header (ignoring
  case and spaces) is skipped with a note; download one `.xlsx`.
  - Differs from legacy: files can be added or removed later and the merge
    downloaded again; the merged rows are rebuilt from the stored files, not
    kept; a merge over 100,000 rows is refused.
- **Data Editor** (`/osus/data-editor`): upload a file (`.xlsx`, `.xls`, `.csv`,
  50,000 rows at most), search every column, edit cells, delete rows into a
  deleted list (restore them to the end of the file, download or clear the
  list), download `.xlsx`.
  - Differs from legacy: rows are paged 50 at a time and searched on the
    server; the legacy page drew every row. Saved as a task, not in the session.
- **MI Checker** (`/osus/mi-checker`): upload a file whose header has `MName`
  and `MI` (any case); rows where MI disagrees with MName are listed with the
  reason and the accepted initials, fixed in place, and the file downloaded.
  The rule is the legacy one (first, last and all initials; "Dela Cruz" and
  "De La Cruz" accept D, C, DC, DLC; blank MName needs blank MI).
- **Address Lookup** (`/osus/address-lookup`): a master file (names, addresses)
  and a subset file; each subset name is matched to the master ignoring case and
  extra spaces (first master row wins) and an Address column is added. Columns
  are found by the usual headers or given by header name or number, and can be
  changed later; the result is rebuilt from the stored files on download.
- **Answer Sheet Validator** (`/osus/answer-sheet-validator`): ADF and EDQ
  digits together must equal the total items, and AnsNo must have the expected
  number of digits (a limit of 0 turns a check off). Failing rows are listed;
  AnsNo is corrected in place with the original kept; download an audit file
  (original plus `AnsNo_Edited`) or a processed file (AnsNo replaced), edited
  rows shaded. Differs from legacy: also accepts `.xls` and `.csv`, and the
  limits can be changed after upload.
- **Blocked: EDVS processor.** The legacy `esd/osus/edvs_processor/src/` folder
  (`XlsxReader`, `XlsxWriter`, `DataProcessor`, `OutputBuilder`) is empty in the
  copy of the legacy app, so its 10 validation checks are unknown. Needs those
  files, or the list of checks, before it can be ported.
- **Open decision: upload retention.** The legacy app deleted uploads after 7
  days. Here a task keeps its files so it can be resumed or re-run (merger,
  address lookup), so an age-based prune would break tasks. Decide a retention
  rule (for example delete tasks idle for N days) before adding a prune command;
  the files are personal data (RA 10173).
## ATON (ported)

Certificate PDFs split into one PDF per examinee (`/aton`, `/aton/files`,
`/aton/activity`, admin only). Libraries: `smalot/pdfparser` (page text, already
used by HGE) and `setasign/fpdi` + `setasign/fpdf` (write one page, stamp a
signature), the same as the legacy tool. Checked against all 28 PDFs in the
legacy `Output/files/` (two of about 2,000 pages): every one reads and re-emits.
The free FPDI cannot import PDFs saved with compressed cross-reference streams
(PDF 1.5+); none of the legacy files are, but a file from a new source might be,
and would show as a failed upload. The paid FPDI-PDF-Parser add-on fixes that.

- Upload up to 20 PDFs (50 MB each); each is split by a queued job
  (`SplitAtonUpload`) and its progress shows on the page. **A queue worker must
  run** (`php artisan queue:work`, or a cron job running it with
  `--stop-when-empty`); nothing splits without one. The legacy tool had the same
  need for its cron.
- Each page is named `CSEPPT_NAME_EXAMNO.pdf` from its text. A page whose text
  cannot be read, or whose name is taken (a `_2` is added), is kept and flagged
  "needs review". One bad page never stops the rest.
- Search by name, examinee number, CSEPPT or file name; filter needs review,
  signed, printed; preview, rename, sign, print; download one upload's splits as
  a zip; split an upload again (signatory and print marks are carried over);
  saved signatories; activity log of every action (`aton.*` in `audit_logs`).
- Differences from legacy, on purpose: signing never changes the stored PDF (the
  signed copy is stamped when previewed or printed, and "unsign" only clears the
  record; the legacy "remove" painted a white box over the stored certificate);
  accented capitals (Í, Ñ) are kept in file names and the name pattern accepts any
  letter and a line break inside "took and passed" (legacy missed those pages);
  hyphens are still dropped, so names match the legacy files; files are on the
  private disk and served only through the app.
- Not ported: PNG thumbnails (needs Imagick, absent here; the page has a
  preview instead). Not done: importing the existing legacy splits
  (`Output/splits/`, 3,945 files) and `esd_aton_*` rows; needs the legacy data.
