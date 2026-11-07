<?php

/**
 * Fills the throwaway database of the Help Guide screenshots with MADE-UP data
 * (fictional schools and people), and prepares the files the pages show.
 * Run by capture.mjs only; it refuses to touch any database but eris_help_shots.
 *
 *   php docs/help-screenshots/seed.php
 */

use App\Enums\UploadStatus;
use App\Models\AuditLog;
use App\Models\HgeApplication;
use App\Models\HgeBulkReviewItem;
use App\Models\HgeGraduate;
use App\Models\HgeOcrKeyword;
use App\Models\HgeSchool;
use App\Models\HgeUpload;
use App\Models\User;
use App\Support\Hge\Backups;
use App\Support\Hge\GraduateRemoval;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (DB::connection()->getDatabaseName() !== 'eris_help_shots') {
    fwrite(STDERR, "Refusing to run: the database is not eris_help_shots.\n");
    exit(1);
}

Artisan::call('migrate:fresh', ['--force' => true]);
mt_srand(7);
fake()->seed(7);

$admin = User::factory()->admin()->create(['username' => 'admin.sample', 'name' => 'Ana Reyes', 'email' => 'ana.reyes@example.test']);
$staff = User::factory()->create(['username' => 'staff.sample', 'name' => 'Ben Cruz', 'email' => 'ben.cruz@example.test']);

$schools = collect([
    ['SAMPLE STATE UNIVERSITY', 'MAIN', 'Tacloban City'],
    ['SAMPLE STATE UNIVERSITY', 'ORMOC', 'Ormoc City'],
    ['EASTERN VISAYAS COLLEGE', '', 'Catbalogan City'],
    ['LEYTE INSTITUTE OF TECHNOLOGY', '', 'Palo, Leyte'],
    ['SAN JUAN COLLEGE', '', 'Maasin City'],
    ['BAYBAY POLYTECHNIC COLLEGE', '', 'Baybay City'],
    ['NORTHERN SAMAR UNIVERSITY', '', 'Catarman'],
    ['TANAUAN COMMUNITY COLLEGE', '', 'Tanauan, Leyte'],
])->map(fn (array $row) => HgeSchool::create(['school_name' => $row[0], 'campus' => $row[1], 'address' => $row[2], 'status' => 'active']));

$courses = ['BACHELOR OF SCIENCE IN INFORMATION TECHNOLOGY', 'BACHELOR OF SCIENCE IN NURSING', 'BACHELOR OF SECONDARY EDUCATION', 'BACHELOR OF SCIENCE IN ACCOUNTANCY', 'BACHELOR OF SCIENCE IN CIVIL ENGINEERING'];
$honors = ['CUM LAUDE', 'CUM LAUDE', 'CUM LAUDE', 'MAGNA CUM LAUDE', 'SUMMA CUM LAUDE'];

// A tiny valid PDF, so the pages that open a list have a file to show.
$pdf = "%PDF-1.1\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj\n3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 612 792]/Contents 4 0 R/Resources<</Font<</F1 5 0 R>>>>>>endobj\n4 0 obj<</Length 63>>stream\nBT /F1 18 Tf 72 700 Td (Sample list of Latin Honor graduates) Tj ET\nendstream\nendobj\n5 0 obj<</Type/Font/Subtype/Type1/BaseFont/Helvetica>>endobj\ntrailer<</Root 1 0 R/Size 6>>\n%%EOF\n";

$people = [];
$uploads = collect();

foreach ($schools as $index => $school) {
    foreach ([2026, 2025] as $year) {
        if ($index === 7 || ($index >= 5 && $year === 2025)) {
            continue;
        }

        $count = rand(9, 16);
        $stored = 'SAMPLE_'.$school->id.'_'.$year.'_1.pdf';
        Storage::disk('hge')->put("pdfs/{$stored}", $pdf);

        $upload = HgeUpload::create([
            'school_id' => $school->id,
            'school_year' => (string) $year,
            'original_filename' => str($school->school_name)->title()->replace(' ', '_').'_'.$year.'.pdf',
            'stored_filename' => $stored,
            'path' => "pdfs/{$stored}",
            'file_size' => rand(80_000, 600_000),
            'file_hash' => hash('sha256', $stored),
            'uploaded_by' => $admin->id,
            'upload_number' => 1,
            'extraction_status' => UploadStatus::Reviewed,
            'records_extracted' => $count,
            'total_pages' => rand(2, 6),
            'extracted_through_page' => 0,
            'created_at' => now()->subDays(rand(3, 90)),
        ]);
        $upload->update(['extracted_through_page' => $upload->total_pages]);
        $uploads->push($upload);

        for ($i = 0; $i < $count; $i++) {
            $graduated = now()->setDate($year, rand(3, 7), rand(1, 28));
            $people[] = HgeGraduate::create([
                'upload_id' => $upload->id,
                'school_id' => $school->id,
                'graduate_name' => strtoupper(fake()->lastName().', '.fake()->firstName().' '.fake()->lexify('?').'.'),
                'course' => $courses[array_rand($courses)],
                'latin_honor' => $honors[array_rand($honors)],
                'graduation_date' => $graduated->toDateString(),
                'graduation_year' => $year,
                'source' => 'ai',
            ]);
        }
    }
}

// A list that was uploaded but not read yet (shows as waiting on the dashboard and School Records).
$waiting = HgeUpload::create([
    'school_id' => $schools[7]->id, 'school_year' => '2026', 'original_filename' => 'Tanauan_Community_University_2026.pdf', 'stored_filename' => 'SAMPLE_wait.pdf',
    'path' => 'pdfs/SAMPLE_wait.pdf', 'file_size' => 220_000, 'file_hash' => hash('sha256', 'wait'), 'uploaded_by' => $admin->id, 'upload_number' => 1,
    'extraction_status' => UploadStatus::Pending, 'records_extracted' => 0, 'created_at' => now()->subDays(9),
]);
Storage::disk('hge')->put('pdfs/SAMPLE_wait.pdf', $pdf);

// A second upload of the same list, so the Duplicate records page has groups.
$first = $uploads->first();
$second = HgeUpload::create([
    'school_id' => $first->school_id, 'school_year' => $first->school_year, 'original_filename' => 'Sample_State_University_2026_again.pdf', 'stored_filename' => 'SAMPLE_dup.pdf',
    'path' => 'pdfs/SAMPLE_dup.pdf', 'file_size' => 150_000, 'file_hash' => hash('sha256', 'dup'), 'uploaded_by' => $admin->id, 'upload_number' => 2,
    'extraction_status' => UploadStatus::Reviewed, 'records_extracted' => 4, 'total_pages' => 1, 'extracted_through_page' => 1, 'created_at' => now()->subDays(2),
]);
Storage::disk('hge')->put('pdfs/SAMPLE_dup.pdf', $pdf);

foreach (HgeGraduate::where('upload_id', $first->id)->limit(4)->get() as $copy) {
    HgeGraduate::create([...$copy->only(['school_id', 'graduate_name', 'course', 'latin_honor', 'graduation_date', 'graduation_year']), 'upload_id' => $second->id, 'source' => 'ai']);
}

// Applications: most of the older graduates have filed; this year's are mostly still waiting.
foreach (HgeGraduate::query()->orderBy('id')->get() as $graduate) {
    $chance = $graduate->graduation_year === 2025 ? 70 : 38;

    if (rand(1, 100) > $chance) {
        continue;
    }

    $filed = $graduate->graduation_date->copy()->addDays(rand(20, 220));
    $filed = $filed->greaterThan(now()) ? now()->subDays(rand(1, 20)) : $filed;
    $approved = rand(1, 100) <= 85 ? $filed->copy()->addDays(rand(2, 30)) : null;

    HgeApplication::create([
        'graduate_id' => $graduate->id,
        'application_date' => $filed->toDateString(),
        'approved_at' => $approved && $approved->lessThanOrEqualTo(now()) ? $approved->toDateString() : null,
        'applied_by' => $staff->id,
        'approved_by' => $approved ? $admin->id : null,
    ]);
}

// Recycle bin: one removed graduate and one removed list.
app(GraduateRemoval::class)->remove(HgeGraduate::where('upload_id', $uploads[2]->id)->doesntHave('application')->first(), $admin, 'Entered twice by mistake');

// Needs-review list of the bulk filing: each person matches two saved records (the same name on two lists).
foreach (HgeGraduate::query()->whereDoesntHave('application')->where('graduation_year', 2026)->orderBy('id')->limit(3)->get() as $n => $match) {
    $twin = HgeGraduate::create([...$match->only(['school_id', 'graduate_name', 'course', 'latin_honor', 'graduation_date', 'graduation_year']), 'upload_id' => $second->id, 'source' => 'ai']);
    [$last, $rest] = array_map('trim', explode(',', $match->graduate_name, 2));
    $first = explode(' ', $rest)[0];

    HgeBulkReviewItem::create([
        'person_key' => sha1("{$last}|{$first}"), 'last_name' => $last, 'first_name' => $first, 'application_date' => now()->subDays(5 + $n)->toDateString(),
        'reason' => $n === 1 ? 'loose' : 'ambiguous', 'candidate_ids' => [$match->id, $twin->id],
        'source_filename' => 'CoE_issued_2026.xlsx', 'file_row' => 12 + $n, 'status' => 'pending', 'created_by' => $admin->id,
    ]);
}
// One backup, so the backups list has a row.
app(Backups::class)->create();

foreach (['BSIT', 'BSED', 'BSCRIM', 'BSMT'] as $keyword) {
    HgeOcrKeyword::firstOrCreate(['keyword' => $keyword], ['created_by' => $admin->id]);
}

// Activity log.
$log = [
    ['hge.upload.created', $uploads[0], 'Uploaded a school list'],
    ['hge.review.saved', $uploads[1], 'Saved the reviewed records'],
    ['hge.application.filed', null, 'Recorded an HGE application'],
    ['hge.application.approved', null, 'Approved an HGE application'],
    ['hge.record.updated', null, 'Updated a graduate record'],
    ['hge.graduate.removed', null, 'Removed a duplicate record'],
    ['hge.bulk.applied', null, 'Filed applications from a spreadsheet'],
    ['hge.backup.created', null, 'Created a backup'],
];

foreach (range(1, 18) as $i) {
    [$action, $subject] = $log[array_rand($log)];
    $entry = AuditLog::record($action, $subject, after: ['note' => 'Sample entry'], user: $i % 3 ? $staff : $admin);
    $entry->forceFill(['created_at' => now()->subHours($i * 7)])->save();
}

echo "Seeded: {$schools->count()} schools, ".HgeUpload::count().' uploads, '.HgeGraduate::count().' graduates, '.HgeApplication::count()." applications.\n";
echo json_encode(['admin' => $admin->id, 'user' => $staff->id, 'upload' => $uploads[3]->id, 'review' => $uploads[0]->id])."\n";
