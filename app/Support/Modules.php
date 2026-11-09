<?php

namespace App\Support;

use App\Enums\UserRole;
use App\Support\Features;

/**
 * The ERIS modules, as the legacy sidebar (`../eris/eris/esd/inc/sidebar.php`)
 * laid them out for its Admin and User roles. One registry feeds the sidebar,
 * the dashboard cards and the route guards, so a module a role cannot see is
 * also one it cannot open. A feature an administrator switched off
 * (App\Support\Features) is left out of every layout, so it is hidden and closed. Every page is a placeholder until it is ported.
 */
class Modules
{
    /**
     * Pages that have a real controller; the rest show the placeholder.
     *
     * @var list<string>
     */
    public const PORTED = ['enlookup', 'onsa.list', 'onsa.import', 'copi', 'comex.schedules', 'spels.list', 'spels.import', 'spels.backup', 'greencard', 'osus', 'osus.duplicate_checker', 'osus.excel_merger', 'osus.data_editor', 'osus.mi_checker', 'osus.address_lookup', 'osus.answer_sheet_validator', 'aton.home', 'aton.files', 'aton.activity', 'hge.lookup', 'hge.schools', 'hge.keywords', 'hge.upload', 'hge.records', 'hge.duplicates', 'hge.recycle', 'hge.activity', 'hge.tools', 'hge.dashboard', 'hge.help', 'settings.features'];

    /**
     * Every page: path (or `external` config key), label, icon, what it was
     * in the legacy app, and the legacy files it comes from.
     *
     * @return array<string, array{path?: string, external?: string, label: string, icon: string, description: string, legacy: list<string>}>
     */
    public static function pages(): array
    {
        return [
            'dashboard' => ['path' => '/dashboard', 'label' => 'Dashboard', 'icon' => 'home', 'description' => 'Overview and shortcuts to every module.', 'legacy' => ['esd/index.php']],
            'spels.list' => ['path' => '/spels-database', 'label' => 'List of Eligibles', 'icon' => 'users', 'description' => 'The central database of special eligibles.', 'legacy' => ['esd/db.php', 'esd/fetch_data.php']],
            'spels.import' => ['path' => '/spels-database/import', 'label' => 'Import/Delete Data', 'icon' => 'upload', 'description' => 'Bulk import of eligibles from spreadsheets, and removal of imports.', 'legacy' => ['esd/index_import.php', 'esd/import.php']],
            'spels.backup' => ['path' => '/spels-database/backup', 'label' => 'Backup Database', 'icon' => 'archive', 'description' => 'Backup of examination-related data.', 'legacy' => ['esd/index_bkup.php']],
            'greencard' => ['path' => '/greencard', 'label' => 'Database of Green Card', 'icon' => 'clipboard', 'description' => 'Green Card eligibility database.', 'legacy' => ['esd/db_greencard.php', 'esd/fetch_greencard_db.php']],
            'copi' => ['path' => '/copi', 'label' => 'COPI Master Database', 'icon' => 'database', 'description' => 'Correction of Personal Information project master database.', 'legacy' => ['esd/index_copi.php']],
            'enlookup' => ['path' => '/enlookup', 'label' => 'ENLOOKUP Management', 'icon' => 'search', 'description' => 'Examination schedules and examinees shown by the public lookup.', 'legacy' => ['esd/enlookup/']],
            'onsa.list' => ['path' => '/onsa', 'label' => 'List of Examinees', 'icon' => 'users', 'description' => 'Examinees of the Online Notice of School Assignment.', 'legacy' => ['esd/db_onsa.php', 'esd/fetch_data-onsa.php']],
            'onsa.import' => ['path' => '/onsa/import', 'label' => 'Import Examinees', 'icon' => 'upload', 'description' => 'Import ONSA examinees from a spreadsheet.', 'legacy' => ['esd/index_import_onsa.php', 'esd/import-onsa.php']],
            'comex.schedules' => ['path' => '/comex/schedules', 'label' => 'COMEX Schedules', 'icon' => 'calendar', 'description' => 'Computerized examination schedules, slots, examinees, payment receipts and advisory emails.', 'legacy' => ['esd/index_comex_sched.php', 'esd/comex_slots.php', 'esd/comex_examinees.php']],
            'hge.lookup' => ['path' => '/hge/lookup', 'label' => 'Honor Grad Look-Up', 'icon' => 'search', 'description' => 'Search the Latin Honor graduates and verify an applicant.', 'legacy' => ['hge_ml/admin/lookup.php', 'hge_ml/api/search_graduates.php']],
            'hge.upload' => ['path' => '/hge/upload', 'label' => 'Upload Hon Grad List', 'icon' => 'upload', 'description' => 'Upload a school list (PDF, image or Excel template) for extraction.', 'legacy' => ['hge_ml/admin/upload.php', 'hge_ml/admin/review.php']],
            'hge.records' => ['path' => '/hge/school-records', 'label' => 'School Records', 'icon' => 'documentText', 'description' => 'The uploaded lists per school and school year, and their review status.', 'legacy' => ['hge_ml/admin/school_records.php', 'hge_ml/admin/view_upload.php']],
            'hge.schools' => ['path' => '/hge/schools', 'label' => 'School Management', 'icon' => 'building', 'description' => 'Schools and campuses that submit Latin Honor lists.', 'legacy' => ['hge_ml/admin/schools.php']],
            'hge.keywords' => ['path' => '/hge/ocr-keywords', 'label' => 'OCR Course Keywords', 'icon' => 'tag', 'description' => 'Course abbreviations the text and OCR readers recognise.', 'legacy' => ['hge_ml/admin/ocr_courses.php']],
            'hge.duplicates' => ['path' => '/hge/duplicates', 'label' => 'Duplicate Records', 'icon' => 'merge', 'description' => 'Graduates found on more than one list, and the cleanup tool.', 'legacy' => ['hge_ml/admin/duplicates.php']],
            'hge.recycle' => ['path' => '/hge/recycle-bin', 'label' => 'Recycle Bin', 'icon' => 'trash', 'description' => 'Removed records, uploads and schools that can be restored.', 'legacy' => ['hge_ml/admin/recycle_bin.php']],
            'hge.activity' => ['path' => '/hge/activity-log', 'label' => 'Activity Log', 'icon' => 'activity', 'description' => 'Auditable actions taken in the HGE module.', 'legacy' => ['hge_ml/admin/activity_log.php']],
            'hge.tools' => ['path' => '/hge/tools', 'label' => 'Admin Tools', 'icon' => 'cog', 'description' => 'Bulk filing of HGE applications, AI settings and database backup.', 'legacy' => ['hge_ml/admin/admin_tools.php']],
            'hge.dashboard' => ['path' => '/hge/dashboard', 'label' => 'HGE Dashboard', 'icon' => 'chartBar', 'description' => 'Filing overview, trend and school summary for one year at a time.', 'legacy' => ['hge_ml/admin/dashboard.php', 'hge_ml/admin/reports.php']],
            'hge.help' => ['path' => '/hge/help', 'label' => 'HGE Help Guide', 'icon' => 'questionMark', 'description' => 'How to use the HGE module, step by step.', 'legacy' => ['hge_ml/admin/help.php']],
            'osus' => ['path' => '/osus', 'label' => 'OSUS', 'icon' => 'clipboard', 'description' => 'Tasks of the data tools, who holds each, and requests to take one over.', 'legacy' => ['esd/osus/dashboard.php', 'esd/osus/osus_task_lib.php', 'esd/osus/access_requests.php']],
            'osus.duplicate_checker' => ['path' => '/osus/duplicate-checker', 'label' => 'Duplicate Checker', 'icon' => 'merge', 'description' => 'Find repeated values in one column of a spreadsheet, fix them and download the result.', 'legacy' => ['esd/osus/duplicate_checker.php']],
            'osus.excel_merger' => ['path' => '/osus/excel-merger', 'label' => 'Excel Merger', 'icon' => 'merge', 'description' => 'Join several spreadsheets with the same header into one workbook.', 'legacy' => ['esd/osus/excel_merger.php']],
            'osus.data_editor' => ['path' => '/osus/data-editor', 'label' => 'Data Editor', 'icon' => 'documentText', 'description' => 'Correct cells and delete rows of a spreadsheet, restore deleted rows and download the result.', 'legacy' => ['esd/osus/data_editor.php']],
            'osus.mi_checker' => ['path' => '/osus/mi-checker', 'label' => 'MI Checker', 'icon' => 'shield', 'description' => 'Find rows whose middle initial does not agree with the middle name, and fix them.', 'legacy' => ['esd/osus/mi_checker.php']],
            'osus.address_lookup' => ['path' => '/osus/address-lookup', 'label' => 'Address Lookup', 'icon' => 'search', 'description' => 'Add an Address column to a list of names from a master file.', 'legacy' => ['esd/osus/address_lookup.php']],
            'osus.answer_sheet_validator' => ['path' => '/osus/answer-sheet-validator', 'label' => 'Answer Sheet Validator', 'icon' => 'clipboard', 'description' => 'Check the digits of ADF, EDQ and AnsNo in an answer sheet file, and correct AnsNo.', 'legacy' => ['esd/osus/ans_validator.php']],
            'aton.home' => ['path' => '/aton', 'label' => 'Certificates', 'icon' => 'search', 'description' => 'Search the certificates split so far, sign, rename and print them.', 'legacy' => ['esd/aton/index.php', 'esd/aton/api/search.php']],
            'aton.files' => ['path' => '/aton/files', 'label' => 'File Management', 'icon' => 'upload', 'description' => 'Upload certificate PDFs to split, follow the progress and split again.', 'legacy' => ['esd/aton/profile.php', 'esd/aton/api/upload_worker.php']],
            'aton.activity' => ['path' => '/aton/activity', 'label' => 'Activity Logs', 'icon' => 'activity', 'description' => 'What staff did to the certificates.', 'legacy' => ['esd/aton/activity_logs.php']],
            'settings.features' => ['path' => '/settings/features', 'label' => 'Feature Settings', 'icon' => 'cog', 'description' => 'Switch features such as HGE on or off.', 'legacy' => []],
            'hge.system' => ['external' => 'eris.hge_url', 'label' => 'Open HGE System', 'icon' => 'externalLink', 'description' => 'HGE Latin Honor is its own system under IMIS; ERIS only links to it.', 'legacy' => []],
            'proctad' => ['external' => 'eris.proctad_url', 'label' => 'Open PROCTAD System', 'icon' => 'externalLink', 'description' => 'PROCTAD is its own app; ERIS only links to it.', 'legacy' => []],
            'etts' => ['external' => 'eris.etts_url', 'label' => 'ETTS Dashboard', 'icon' => 'externalLink', 'description' => 'The ESD transaction tracking system, a separate app.', 'legacy' => []],
        ];
    }

    /**
     * The sidebar layout of a role: headings, single pages and collapsible
     * groups, naming pages by their key.
     *
     * @return list<array<string, mixed>>
     */
    private static function layout(UserRole $role): array
    {
        $spelsDatabase = ['group' => 'SPELS Central Database', 'icon' => 'database', 'description' => 'List of eligibles, imports and backups.', 'items' => ['spels.list', 'spels.import', 'spels.backup']];
        $onsa = ['group' => 'ONSA Management', 'icon' => 'users', 'description' => 'Online Notice of School Assignment examinees.', 'items' => ['onsa.list', 'onsa.import']];
        $comex = ['group' => 'COMEX Management', 'icon' => 'calendar', 'description' => 'Computerized examination schedules and examinees.', 'items' => ['comex.schedules']];
        $hgeEnabled = app(Features::class)->enabled('hge');
        $hgeLink = $hgeEnabled ? null : ['group' => 'HGE Latin Honor', 'icon' => 'shield', 'description' => 'Latin Honor graduate verification, in its own system.', 'items' => ['hge.system']];
        $hgeUser = ! $hgeEnabled ? null : ['group' => 'HGE Latin Honor', 'icon' => 'shield', 'description' => 'Verify Latin Honor graduates and see the school records.', 'items' => ['hge.lookup', 'hge.records', 'hge.help']];
        $hgeAdmin = ! $hgeEnabled ? null : ['group' => 'HGE Latin Honor', 'icon' => 'shield', 'description' => 'Latin Honor graduate database: look-up, uploads, schools, duplicates and filing.', 'items' => ['hge.dashboard', 'hge.lookup', 'hge.upload', 'hge.records', 'hge.schools', 'hge.keywords', 'hge.duplicates', 'hge.recycle', 'hge.activity', 'hge.tools', 'hge.help']];
        $proctad = ['group' => 'PROCTAD Management', 'icon' => 'shield', 'description' => 'Professionalized Corps of Test Administrators.', 'items' => ['proctad']];

        if ($role === UserRole::Admin) {
            return array_values(array_filter([
                ['heading' => 'Administration'],
                ['page' => 'dashboard', 'label' => 'Admin Dashboard'],
                ['page' => 'settings.features'],
                ['heading' => 'Special Eligibility Management'],
                ['group' => 'Transaction Tracking System', 'icon' => 'activity', 'description' => 'ESD transaction tracking.', 'items' => ['etts']],
                $spelsDatabase,
                ['heading' => 'Services Management'],
                ['page' => 'greencard'],
                ['page' => 'copi'],
                ['page' => 'enlookup'],
                $onsa,
                $comex,
                $hgeAdmin,
                $hgeLink,
                ['group' => 'ATON', 'icon' => 'documentText', 'description' => 'Split certificate PDFs into one file per examinee, sign and print them.', 'items' => ['aton.home', 'aton.files', 'aton.activity']],
                ['group' => 'OSUS', 'icon' => 'clipboard', 'description' => 'Data tools and the tasks they work on.', 'items' => ['osus', 'osus.duplicate_checker', 'osus.excel_merger', 'osus.data_editor', 'osus.mi_checker', 'osus.address_lookup', 'osus.answer_sheet_validator']],
                $proctad,
            ]));
        }

        return array_values(array_filter([
            ['heading' => 'Main Dashboard'],
            ['page' => 'dashboard'],
            ['heading' => 'SPELS Management'],
            $spelsDatabase,
            ['heading' => 'Other Services'],
            ['page' => 'greencard'],
            $onsa,
            $comex,
            $hgeUser,
            $hgeLink,
            $proctad,
        ]));
    }

    /**
     * A page's link: its path, or the configured URL of another system
     * (null when that URL is not set).
     *
     * @param  array<string, mixed>  $page
     */
    private static function href(array $page): ?string
    {
        return $page['path'] ?? (config($page['external']) ?: null);
    }

    /**
     * The sidebar for a role, in the shape SidebarNav takes.
     *
     * @return list<array<string, mixed>>
     */
    public static function navigation(UserRole $role): array
    {
        $pages = self::pages();
        $link = function (string $key, ?string $label = null) use ($pages): ?array {
            $href = self::href($pages[$key]);

            return $href === null ? null : [
                'label' => $label ?? $pages[$key]['label'],
                'href' => $href,
                'icon' => $pages[$key]['icon'],
                ...(isset($pages[$key]['external']) ? ['external' => true] : []),
            ];
        };

        $navigation = [];

        foreach (self::layout($role) as $entry) {
            if (isset($entry['heading'])) {
                $navigation[] = ['heading' => $entry['heading']];
            } elseif (isset($entry['page'])) {
                $navigation[] = $link($entry['page'], $entry['label'] ?? null);
            } else {
                $items = array_values(array_filter(array_map(fn (string $key) => $link($key), $entry['items'])));

                if ($items !== []) {
                    $navigation[] = ['group' => $entry['group'], 'icon' => $entry['icon'], 'items' => $items];
                }
            }
        }

        return array_values(array_filter($navigation));
    }

    /**
     * The dashboard's module cards for a role, grouped under the sidebar's
     * headings (a card per page or group, without the dashboard itself).
     *
     * @return list<array{heading: string|null, cards: list<array{title: string, description: string, icon: string, href: string, external: bool}>}>
     */
    public static function sections(UserRole $role): array
    {
        $pages = self::pages();
        $sections = [];
        $heading = null;

        foreach (self::layout($role) as $entry) {
            if (isset($entry['heading'])) {
                $heading = $entry['heading'];

                continue;
            }

            if (($entry['page'] ?? null) === 'dashboard') {
                continue;
            }

            $first = $pages[isset($entry['page']) ? $entry['page'] : $entry['items'][0]];
            $href = self::href($first);

            if ($href === null) {
                continue;
            }

            $sections[$heading ?? ''] ??= ['heading' => $heading, 'cards' => []];
            $sections[$heading ?? '']['cards'][] = [
                'title' => $entry['group'] ?? $first['label'],
                'description' => $entry['description'] ?? $first['description'],
                'icon' => $entry['icon'] ?? $first['icon'],
                'href' => $href,
                'external' => isset($first['external']),
            ];
        }

        return array_values($sections);
    }

    /**
     * Whether a role's sidebar includes the page.
     */
    public static function allows(UserRole $role, string $key): bool
    {
        foreach (self::layout($role) as $entry) {
            if (($entry['page'] ?? null) === $key || in_array($key, $entry['items'] ?? [], true)) {
                return true;
            }
        }

        return false;
    }
}
