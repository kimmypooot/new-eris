<?php

namespace App\Support\Hge;

/**
 * The text of the HGE help guide. Plain data so it is easy to keep in step with
 * the screens. Prose is sentence case; [[LABEL]] marks the exact name of a
 * button, tab or field and is shown highlighted.
 *
 * A section has an id, a title, `admin` (only administrators see it), an intro,
 * then either `steps`, `parts` (titled step lists) or `items` (problem and
 * answer), and optional `tips`, `notes` and `security`.
 */
class HelpGuide
{
    /** The contents' groups, in order, and the section ids each holds. */
    public const GROUPS = [
        'Basics' => ['getting-started', 'dashboard', 'lookup'],
        'Uploading lists' => ['upload-pdf', 'review', 'school-records'],
        'Administration' => ['bulk-update', 'settings'],
        'Support' => ['troubleshooting'],
    ];

    /**
     * @return list<array<string, mixed>>
     */
    public static function sections(): array
    {
        return self::SECTIONS;
    }

    /**
     * The screenshots: a section id, or "id#N" for the N-th part of a section
     * (counting from 0), to [file, alt text, caption] entries. The files are in
     * public/images/help (made-up data; docs/help-screenshots/capture.mjs retakes them).
     */
    public const FIGURES = [
        'getting-started' => [['lookup', 'Honor Grad Look-Up, with the ERIS menu on the left and the HGE Latin Honor pages under it', 'The menu on the left leads to every page you can use. HGE Latin Honor holds the pages of this module.']],
        'dashboard' => [['dashboard', 'The HGE Dashboard with its year buttons, summary cards, filing overview, trend chart and school filing summary', 'The year buttons, the cards at the top, the Application filing overview and Trend charts, and the School filing summary table.']],
        'lookup#0' => [['lookup', 'The Honor Grad Look-Up page with its search boxes and a list of results', 'Search by name, school, graduation year or status, then read each result row. Each row\'s Apply button records an application.']],
        'lookup#1' => [['lookup-apply', 'The Record an application window asking for the date of application', 'Check the date of application, then click Save.']],
        'lookup#2' => [['lookup-admin', 'The Look-Up page as an administrator sees it, with extra buttons on each row', 'An administrator also sees the edit and remove buttons on each row and the Bulk update date button above the list.']],
        'upload-pdf' => [['upload', 'The upload page with the school, school year and file fields', 'Choose the school, type the school year and add the file, then start the extraction.']],
        'review#0' => [['review', 'The review screen with the extracted rows and the buttons above the table', 'Check each row, fix what is wrong, and use the buttons above the table to change the list. Nothing is saved until you click Save records.']],
        'school-records' => [
            ['school-records', 'The School Records page listing the uploaded lists and their status', 'Every uploaded list with its status. A list that is still waiting shows how long it has waited.'],
            ['view-upload', 'The upload details page of a saved list', 'The details page of a saved list, with the list file and the actions for it.'],
        ],
        'bulk-update' => [['bulk-update', 'The Admin Tools page with the bulk update card and the Needs review list', 'The bulk update card and, below it, the Needs review list of applicants the system could not match with certainty.']],
        'settings#0' => [['schools', 'The School Management page', 'Create and edit schools. A school can only be removed when it has no uploads and no records.']],
        'settings#1' => [['ocr-keywords', 'The OCR Course Keywords page', 'Add a course abbreviation the text and OCR reading does not know yet.']],
        'settings#2' => [['duplicates', 'The Duplicate Records page with groups of records that share a name', 'Records with the same name are grouped. The copy marked Keep stays; tick the extra copies to move them to the Recycle Bin.']],
        'settings#3' => [['recycle-bin', 'The Recycle Bin page listing removed items', 'Everything removed waits here until you restore it or delete it permanently.']],
        'settings#4' => [['activity-log', 'The Activity Log page', 'Who did what, with filters for person, action and dates.']],
        'settings#5' => [['tools', 'The Admin Tools page with the bulk update and backup cards', 'Bulk filing from a spreadsheet, and backups of the HGE data.']],
    ];
    /**
     * The sections a person can use, grouped for the contents. Parts and
     * problems marked for administrators are left out for everyone else, and
     * each section and part carries its screenshots as `figures`.
     *
     * @return list<array{group: string, sections: list<array<string, mixed>>}>
     */
    public static function forRole(bool $admin): array
    {
        $visible = collect(self::SECTIONS)->filter(fn (array $section) => $admin || ! $section['admin'])
            ->map(function (array $section) use ($admin) {
                $section['figures'] = self::FIGURES[$section['id']] ?? [];

                if (isset($section['parts'])) {
                    $section['parts'] = collect($section['parts'])
                        ->map(fn (array $part, int $index) => [...$part, 'figures' => self::FIGURES["{$section['id']}#{$index}"] ?? []])
                        ->filter(fn (array $part) => $admin || ! ($part['admin'] ?? false))->values()->all();
                }

                if (isset($section['items'])) {
                    $section['items'] = collect($section['items'])->filter(fn (array $item) => $admin || ! $item['admin'])->values()->all();
                }

                return $section;
            })->keyBy('id');
        $groups = [];

        foreach (self::GROUPS as $group => $ids) {
            $sections = collect($ids)->map(fn (string $id) => $visible->get($id))->filter()->values()->all();

            if ($sections !== []) {
                $groups[] = ['group' => $group, 'sections' => $sections];
            }
        }

        return $groups;
    }
    private const SECTIONS =
[
    [
        'id' => 'getting-started',
        'title' => 'Getting started',
        'admin' => false,
        'intro' => 'This system keeps the Latin Honor lists sent by schools, so you can check whether an applicant holds a Latin Honor and record when their Honor Graduate Eligibility (HGE) application was filed.',
        'steps' => [
            'You sign in once through IMIS, then open ERIS and choose [[HGE LATIN HONOR]] in the menu on the left. On a small screen, open the menu with the button at the top left.',
            'When you are finished, sign out from the menu at the bottom of the page.',
        ],
        'tips' => [
            'There is no separate HGE password. Your IMIS account decides whether you are an administrator or a user.',
            'There are two kinds of accounts. An ADMINISTRATOR can use every page. A USER can use [[HONOR GRAD LOOK-UP]] and [[SCHOOL RECORDS]], and record applications.',
        ],
        'security' => [
            'For your security you are signed out after a period without activity. Just sign in again through IMIS.',
        ],
    ],
    [
        'id' => 'dashboard',
        'title' => 'The dashboard',
        'admin' => true,
        'intro' => 'The HGE dashboard (administrators only) is a quick summary of what is in the system. Every card on it is scoped to one school year at a time.',
        'steps' => [
            'Click [[HGE DASHBOARD]] under [[HGE LATIN HONOR]] in the menu.',
            'Use the row of year buttons at the top to choose the school year every card below reflects. Click the arrows on either side if there are more years than fit. [[DOWNLOAD REPORT]] saves the school filing summary as an Excel file for one graduation year or a range of years.',
            'Read the cards at the top: [[RECORD FOR THE YEAR SELECTED]], [[HGE APPLICATIONS RECEIVED]], [[APPROVED HGE]], [[SCHOOLS WITH RECORDS]] and [[TOTAL GRADUATES WITH LATIN HONOR ON RECORD]].',
            '[[APPLICATION FILING OVERVIEW]] breaks the selected year down into ON RECORD, APPLICATION RECEIVED (split into PROCESSING and APPROVED) and NOT YET APPLIED, with a donut chart and, below it, the Cum Laude/Magna Cum Laude/Summa Cum Laude split. Each percentage is a share of ON RECORD, and the percentage in the middle of the ring is APPLICATION RECEIVED out of ON RECORD.',
            'Applications received means every application filed in the selected year, whatever year the applicant graduated. [[HGE APPLICATIONS RECEIVED]], [[APPROVED HGE]] and the overview all use that same count, so they always agree. ON RECORD is the selected year\'s graduates plus graduates of other years whose application was received that year, so APPLICATION RECEIVED plus NOT YET APPLIED always adds up to ON RECORD.',
            'Hover the mouse over the ON RECORD, APPLICATION RECEIVED, PROCESSING or APPROVED figures to see how they split, for example "3,571 from 2026 graduates, 393 from other years submitted this 2026".',
            '[[TREND]] charts graduates on record against processing and approved applications across the months of the selected year.',
            '[[SCHOOL FILING SUMMARY]] lists every school\'s on-record, applied, approved and filing/approval rates for the year, best filing rate first. Click [[SHOW MORE]] to see the rest of the list, and [[SHOW LESS]] to collapse it again.',
            '[[LATEST UPLOAD]] lists the most recently uploaded school lists.',
        ],
        'tips' => [
            'To see individual graduates use [[HONOR GRAD LOOK-UP]].',
            '[[RECORD FOR THE YEAR SELECTED]] is the selected year\'s graduates plus the graduates of other years whose application was received that year (the same figure as on record in the filing overview). The Latin honor split and [[SCHOOL FILING SUMMARY]] count graduates by graduation year only, so their numbers can differ from it.',
            'Click a school\'s name in [[SCHOOL FILING SUMMARY]] to open its records.',
        ],
    ],
    [
        'id' => 'lookup',
        'title' => 'Look up a Latin Honor graduate',
        'admin' => false,
        'intro' => 'Use this page to check whether a person holds a Latin Honor, and to record that their HGE application was filed.',
        'parts' => [
            [
                'title' => 'Find a graduate',
                'steps' => [
                    'Click [[HONOR GRAD LOOK-UP]] in the menu. The list opens with every record.',
                    'To narrow it down, type part of a name in [[SEARCH BY NAME]], or choose a school, a graduation year or a status ([[NEEDS ACTION]] or [[APPROVED]]). The list updates as you type or choose, and you can use them together.',
                    'Click [[RESET]] to go back to the full list.',
                    'The small funnel next to a column title filters that column to the values you tick, like a spreadsheet filter.',
                    'Read the result: name, degree/course, school, Latin honor, date graduated, the HGE status ([[NOT APPLIED]], [[PROCESSING]] or [[APPROVED]]) and the date applied.',
                    'For a long list, use the page numbers at the bottom.',
                ],
                'tips' => [
                    'A yellow [[DUPLICATE]] tag next to a name means the same name appears on more than one saved record right now. It goes away when a copy is removed.',
                    'An orange [[DUPLICATE FOUND]] tag with a number stays on a saved record for good. It means that duplicates of this record were found during an upload, confirmed by an administrator and removed. Hover over the tag to see the latest one (school, course, year and date graduated); click it to see the original record and every duplicate that was found, newest first.',
                ],
            ],
            [
                'title' => 'Record that an application was filed',
                'steps' => [
                    'Find the graduate and click [[APPLY]] on the row.',
                    'In [[RECORD AN APPLICATION]], check the [[DATE OF APPLICATION]]. Today\'s date is filled in; change it if the application was filed on another day.',
                    'Click [[SAVE]]. The date now shows under [[APPLIED]] and the status becomes [[PROCESSING]].',
                    'When the application is approved, an administrator clicks [[APPROVE]] on the row, enters the [[DATE OF APPROVAL]] and clicks [[SAVE]]. The status becomes [[APPROVED]].',
                    'To undo the latest step, click the arrow button on the row: an approval goes back to processing, and an application goes back to not applied.',
                ],
                'notes' => [
                    'An application can be recorded only once for each graduate, so check the name and date before you save.',
                    'The date of application and the date of approval cannot be in a year before the year the graduate graduated. A date like that is refused and nothing is saved, so enter a date in the graduation year or later. The bulk update leaves out any row whose date breaks this rule and tells you how many.',
                ],
            ],
            [
                'title' => 'Administrators only: fix or remove a record',
                'admin' => true,
                'steps' => [
                    'Click the pencil icon to correct a record\'s name, course, honor, date or year, then click [[SAVE CHANGES]].',
                    'Click the trash icon to remove a record that has no application. You must type a [[REASON FOR REMOVAL]]. Removed records go to the Recycle Bin and can be restored.',
                    'Click [[BULK UPDATE DATE]] above the list to set the date of graduation for every record of one school and year at once.',
                    'When you edit a record, the [[YEAR GRADUATED]] box follows the [[DATE OF GRADUATION]] automatically and cannot be typed over while a date is set. That keeps the year filter and the dashboard counts in line with the date.',
                    'To find and remove copies of the same graduate, open [[DUPLICATE RECORDS]] in the menu (see "Settings" below).',
                ],
            ],
        ],
    ],
    [
        'id' => 'upload-pdf',
        'title' => 'Upload a Latin Honor list',
        'admin' => true,
        'intro' => 'Start here when a school sends its list as a PDF, a photo or scan (JPG or PNG), or as the Excel template. The system reads the file for you; you then check the result before anything is saved.',
        'steps' => [
            'Click [[UPLOAD HON GRAD LIST]] in the menu. On the [[PDF OR PHOTO]] tab, choose the [[SCHOOL]]. If it is not in the list, add it first under [[SCHOOL MANAGEMENT]] (see "Settings" below).',
            'Type the [[SCHOOL YEAR]], for example 2025.',
            'Drag the file onto the box, or click it to choose it from your computer (PDF, JPG or PNG, up to 20 MB). An image counts as one page, so a list photographed on several pages needs one upload per image.',
            'Click [[UPLOAD LIST]]. The file is saved and appears under [[RECENT UPLOADS]].',
            'On its row click [[START READING]]. The AI reads a PDF 2 pages at a time (an image in one go), and a progress bar shows how far it has got. A batch the AI fails to read is sent again, up to 3 tries.',
            'When every page has been read, click [[REVIEW RECORDS]] on the row to check the result (see "Review and save the records"). If a batch still failed after 3 tries, click [[CONTINUE READING]] to carry on from where it stopped.',
            'Instead of a PDF you can use the [[EXCEL TEMPLATE]] tab: choose a school and click [[DOWNLOAD TEMPLATE]], fill it in, then upload it. The school and year are read from the template, and the school must already exist in [[SCHOOL MANAGEMENT]].',
        ],
        'tips' => [
            'The [[AI EXTRACTION]] card shows which AI keys are set on the server, when each expires, and how much of today\'s free Gemini usage is left. A key that has expired is skipped. If no key is set, the text and OCR buttons are offered instead.',
            'If the AI keeps failing, or cannot run, click [[READ TEXT]] (reads the text already inside the PDF: fast, but a scan has none) or [[READ WITH OCR]] (slow and less accurate, for scans the AI could not read). Both ask you to confirm first and replace any records already waiting for review.',
            'If a list for the same school and year was already uploaded, a window says so. Click [[CANCEL]] to stop, or [[UPLOAD AS ANOTHER LIST]] to keep both. The existing list is never changed or replaced.',
            'The page warns you when Ghostscript or Tesseract is missing on the server; those two programs are what split long PDFs and read scans.',
        ],
    ],
    [
        'id' => 'review',
        'title' => 'Review and save the records',
        'admin' => true,
        'intro' => 'After a list has been read you check it on the review screen. Nothing is saved to the database until you click [[SAVE RECORDS]], so take your time and correct what the AI or OCR got wrong.',
        'parts' => [
            [
                'title' => 'Check the rows',
                'steps' => [
                    'Look at the [[STATUS]] column. [[VALID]] rows are ready. Rows missing a name, a Latin honor or a year must be fixed before you can save.',
                    'Click the pencil icon on a row to correct it. Rows read by a machine carry an [[AI — VERIFY]] or [[OCR — VERIFY]] tag: compare them with the original. A [[LIKELY DUPLICATE]] tag marks a name that appears more than once.',
                    'Click [[VIEW UPLOADED PDF]] to open the original file in a new tab.',
                    'Use [[SEARCH BY NAME]] and the course filter above the table to find a row quickly; [[CLEAR FILTERS]] shows every row again.',
                ],
            ],
            [
                'title' => 'Change the list',
                'steps' => [
                    '[[ADD RECORD]] adds one graduate by hand.',
                    '[[MASS UPDATE DATE]] puts the same date of graduation on every row. This is handy for lists that have no date column.',
                    'Tick rows and click [[REMOVE SELECTED]] to take them out of the list; you must give a reason. The trash icon on a row removes just that row.',
                    '[[UPLOAD EXCEL]] adds many graduates at once from a spreadsheet when the AI or OCR misread the list. Click [[DOWNLOAD TEMPLATE]] for the format. A row with no name, or with an unrecognized honor, is skipped and listed so you can fix it.',
                    'A row that already has a filed application is kept exactly as saved: it is locked and cannot be changed or removed here.',
                ],
            ],
            [
                'title' => 'Save',
                'steps' => [
                    '[[SAVE AS DRAFT]] keeps your work so you can finish later. Open the review again and it resumes where you stopped.',
                    'When the list is right, click [[SAVE RECORDS]]. The system first checks for names that appear more than once, in your list or already saved (including at other schools).',
                    'If duplicates are found, the [[POSSIBLE DUPLICATES]] window lists them. Tick the copies from this list that should go, give a reason and click [[REMOVE]], or click [[SAVE ANYWAY]] if they are different people. A saved record that already has an application takes priority, so the copies in your list are pre-ticked.',
                    'The records can now be found in [[HONOR GRAD LOOK-UP]].',
                ],
                'notes' => [
                    'Clicking [[CANCEL]] leaves the review and asks you to confirm: changes since you last saved are lost. If you only want to stop for now, use [[SAVE AS DRAFT]] first.',
                ],
            ],
        ],
    ],
    [
        'id' => 'school-records',
        'title' => 'School records and upload details',
        'admin' => true,
        'intro' => 'Use this page to see every uploaded list, check whether it is finished, and open or correct it later. Users can open it too, to see the lists; the actions below are for administrators.',
        'steps' => [
            'Click [[SCHOOL RECORDS]] in the menu and choose a [[SCHOOL]] and a [[SCHOOL YEAR]] if you need to. [[RESET]] shows every list again.',
            'Each list shows its status. A list that is still waiting to be read or reviewed shows how long it has been waiting.',
            'Click [[DETAILS]] to open the upload: school, file name, year, pages, who uploaded it and when, the records saved from it, and the last reading error if there was one.',
            'On the details page, the button at the top opens the file in a new tab, and [[REVIEW RECORDS]] opens the saved (or staged) records of that list.',
            '[[START READING WITH AI]] and [[CONTINUE READING]] read a list that has not been saved yet; [[READ TEXT]] and [[READ WITH OCR]] do it without the AI. Reading a list again from the start replaces the records that are waiting for review.',
            'For a list that is already saved (for example when an earlier OCR reading was unclear), click [[READ AGAIN WITH AI]], [[READ AGAIN FROM TEXT]] or [[READ AGAIN WITH OCR]] ([[READ THE TEMPLATE AGAIN]] for an Excel upload). The result opens as a new review, and nothing changes until you click [[SAVE RECORDS]].',
            'Records that already have a filed application are kept exactly as they are in that review. The other saved records are replaced by the new list; any record the new reading does not include goes to the Recycle Bin and can be restored.',
            '[[CHANGE CAMPUS]] moves the upload and its saved records to another campus of the same school, for a list that was filed under the wrong campus. If the school has no other campus yet, add it in [[SCHOOL MANAGEMENT]] first (same school name, different campus).',
            '[[MOVE TO ANOTHER SCHOOL]] moves the upload to a different school altogether, for a list that was filed under the wrong school. Pick the right school and click [[MOVE]]. The saved records move with it and show the new school everywhere, and any filed applications stay exactly as they are.',
            '[[REMOVE UPLOAD]] deletes an upload that has no filed applications. The upload and its file go to the Recycle Bin and can be restored.',
        ],
    ],
    [
        'id' => 'bulk-update',
        'title' => 'Bulk update of HGE applications',
        'admin' => true,
        'intro' => 'Use this to record many applications at once from a spreadsheet of applicants, instead of one at a time in Look-Up. It is found on the [[ADMIN TOOLS]] page. Nothing is recorded until you confirm.',
        'steps' => [
            'Open [[ADMIN TOOLS]] under [[HGE LATIN HONOR]] in the menu and find [[BULK UPDATE OF HGE APPLICATIONS]].',
            'Click [[DOWNLOAD TEMPLATE]] and fill in one applicant per row: the CoE issue date (this becomes the approval date), last name, first name, middle initial, middle name and extension. Type an underscore ( _ ) when there is no middle name. A spreadsheet exported from your source system also works as it is: the system finds the columns by their headings (CoEIssueDate, LName, FName, MI, MName, ExtName) and ignores every other column.',
            'Click [[CHOOSE FILE]] and pick the file (.xls, .xlsx or .csv, up to 10 MB and 50,000 rows), then click [[PREVIEW]]. This only checks the file; nothing is saved.',
            'Read the preview: how many applications will be filed or approved (a Latin Honor record matched), how many are already approved (skipped, left unchanged), how many need review (not sure who it is), how many were not found (no Latin Honor record) and how many rows could not be read (missing name or bad date).',
            'If it looks right, click [[CONFIRM AND FILE]]. To keep a copy of the uncertain and unreadable rows, click [[DOWNLOAD REVIEW FILE]].',
            'The applicants who need review appear under [[NEEDS REVIEW]]. For each one click [[FILE APPLICATION]] next to the right saved record, or [[DISMISS: NONE OF THESE]] if none of them is the person.',
        ],
        'tips' => [
            'The date in the file is used as the approval date. An applicant with no application yet is filed and approved on that date; one whose application is still processing is approved on that date (the original filing date is kept). If the saved record is already filed but not yet approved, the button reads [[APPROVE THIS RECORD]] and approves it on the file\'s date without changing its filing date.',
            'Applicants under [[NEEDS REVIEW]] stay on the list until you act on them. One that already has an application recorded for that date closes by itself.',
            'Because the other columns are ignored, a raw export is not checked for spoiled or cancelled rows, or for a different honor. When a person appears on two rows, the earlier date is used. Look over the preview before you confirm, and check unusual applicants in Look-Up afterwards.',
            'A row whose date is in a year before the applicant graduated is listed as invalid in the preview, with the reason, and is not filed.',
        ],
    ],
    [
        'id' => 'settings',
        'title' => 'Settings: managing the system',
        'admin' => true,
        'intro' => 'These tools are under [[HGE LATIN HONOR]] in the menu. Actions that cannot easily be undone ask you to confirm first, and anything removed can be restored from the recycle bin.',
        'parts' => [
            [
                'title' => 'School management',
                'steps' => [
                    'Click [[SCHOOL MANAGEMENT]], then [[ADD SCHOOL]]. Enter the school name and address; the campus is optional (leave it blank if there is one campus).',
                    'Use the pencil icon to edit a school. A school can only be removed when it has no uploads and no records; it goes to the recycle bin.',
                ],
            ],
            [
                'title' => 'OCR course keywords',
                'steps' => [
                    'If rows go missing when a list is read by text or OCR, a course abbreviation is probably not known yet. Click [[OCR COURSE KEYWORDS]].',
                    'Type the abbreviation under [[COURSE OR DEGREE KEYWORD]] (for example BSCRIM) and click [[ADD KEYWORD]]. Use letters, numbers, dots and hyphens only; it is stored in capitals.',
                ],
            ],
            [
                'title' => 'Duplicate records',
                'steps' => [
                    'Click [[DUPLICATE RECORDS]]. Records with the same name are grouped, whatever their school, year or course. Filter by school or year if you need to.',
                    'In each group the copy marked [[KEPT]] stays. A copy that already has a filed application always stays and cannot be removed. Otherwise the oldest copy is kept.',
                    'Tick the extra copies, click [[REMOVE SELECTED]], give a reason and confirm. They go to the Recycle Bin and can be restored.',
                ],
            ],
            [
                'title' => 'Recycle bin',
                'steps' => [
                    'Everything removed from the system waits in the [[RECYCLE BIN]] first: records, uploads, schools and keywords.',
                    'Search by name, or filter by type and by how it was removed. Click [[RESTORE]] on an item (or tick several and click [[RESTORE SELECTED]]) to put it back exactly as it was, or [[DELETE PERMANENTLY]] (a reason is required).',
                ],
            ],
            [
                'title' => 'Activity log',
                'steps' => [
                    'Click [[ACTIVITY LOG]] to see who did what: uploads, changes, removals, filings, backups and more.',
                    'Filter by person, action and dates.',
                ],
            ],
            [
                'title' => 'Admin tools',
                'steps' => [
                    'Click [[ADMIN TOOLS]]. [[CREATE BACKUP]] saves a copy of all the HGE data (one spreadsheet-readable CSV per table, zipped); download it from the list, or delete old ones. A backup holds personal data, so keep it on the server or in a safe place and never send it by email.',
                    'The API keys used for AI reading are kept by your system administrator in the server settings, not on a screen. Keys connected to Claude are tried first, then the Gemini ones, each group in key order: when one cannot read a list, for example because its quota or credit is used up or it does not answer in time, the next one takes over.',
                ],
            ],
        ],
    ],
    [
        'id' => 'troubleshooting',
        'title' => 'When something goes wrong',
        'admin' => false,
        'intro' => 'Most problems have a simple fix.',
        'items' => [
            ['admin' => false, 'text' => 'You were signed out: this happens after a period without activity. Sign in again through IMIS.'],
            ['admin' => false, 'text' => 'You cannot find a graduate: click [[RESET]], make sure [[ALL YEARS]] and [[ALL SCHOOLS]] are selected, and try just part of the name.'],
            ['admin' => false, 'text' => 'You do not see a page or button described here: some of them are for administrators only.'],
            ['admin' => true, 'text' => 'The AI took too long to answer: the pages already read were not lost, and each batch is already tried up to 3 times before this appears. Open the upload from [[SCHOOL RECORDS]] and click [[CONTINUE READING]] (or [[START READING WITH AI]] if nothing was read yet) and it continues from where it stopped.'],
            ['admin' => true, 'text' => 'The free AI quota has been used up: try again tomorrow, or open the upload and click [[READ TEXT]] or [[READ WITH OCR]].'],
            ['admin' => true, 'text' => 'Rows are missing from a list read by OCR: add the missing course abbreviation in [[OCR COURSE KEYWORDS]], read the file again, or add the rows with [[ADD RECORD]] or [[UPLOAD EXCEL]].'],
            ['admin' => true, 'text' => 'Reading never starts, or stays on "Waiting for a worker": the background worker on the server is not running. Tell your system administrator.'],
            ['admin' => true, 'text' => 'A record has a wrong name or date: fix it on the review screen before saving, or afterwards with the pencil icon in Look-Up.'],
            ['admin' => true, 'text' => 'You removed something by mistake: open the [[RECYCLE BIN]] and restore it.'],
            ['admin' => false, 'text' => 'Still stuck: contact your system administrator.'],
        ],
    ],
];
}
