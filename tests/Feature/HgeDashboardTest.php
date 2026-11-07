<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\HgeApplication;
use App\Models\HgeGraduate;
use App\Models\HgeSchool;
use App\Models\HgeUpload;
use App\Models\User;
use App\Support\Hge\FilingReport;
use App\Support\Hge\HelpGuide;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use OpenSpout\Reader\XLSX\Reader;
use Tests\TestCase;

class HgeDashboardTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create();
        $this->seedRecords();
    }

    /**
     * School A (Main) has four 2024 graduates, school B one 2023 and one 2024
     * graduate. Received in 2024: A's g1 (approved) and g2 (processing), and B's
     * 2023 graduate (approved), who belongs to another year.
     */
    private function seedRecords(): void
    {
        $a = HgeSchool::factory()->create(['school_name' => 'ALPHA COLLEGE', 'campus' => 'Main']);
        $b = HgeSchool::factory()->create(['school_name' => 'BETA INSTITUTE', 'campus' => '']);
        $uploadA = HgeUpload::factory()->create(['school_id' => $a->id, 'school_year' => '2023-2024', 'records_extracted' => 4]);
        $uploadB = HgeUpload::factory()->create(['school_id' => $b->id, 'school_year' => '2023-2024', 'records_extracted' => 2]);

        $graduate = fn (HgeUpload $upload, int $year, ?string $date, string $honor = 'CUM LAUDE') => HgeGraduate::factory()->create([
            'upload_id' => $upload->id, 'graduation_year' => $year, 'graduation_date' => $date, 'latin_honor' => $honor,
        ]);

        $g1 = $graduate($uploadA, 2024, '2024-06-10', 'SUMMA CUM LAUDE');
        $g2 = $graduate($uploadA, 2024, '2024-05-30', 'MAGNA CUM LAUDE');
        $graduate($uploadA, 2024, '2024-06-20');
        $graduate($uploadA, 2024, null);
        $g5 = $graduate($uploadB, 2023, '2023-06-01');
        $graduate($uploadB, 2024, '2024-05-15');

        HgeApplication::factory()->create(['graduate_id' => $g1->id, 'application_date' => '2024-09-05', 'approved_at' => '2024-10-01']);
        HgeApplication::factory()->create(['graduate_id' => $g2->id, 'application_date' => '2024-09-20', 'approved_at' => null]);
        HgeApplication::factory()->create(['graduate_id' => $g5->id, 'application_date' => '2024-02-15', 'approved_at' => '2024-03-01']);
    }

    public function test_the_report_counts_a_graduating_class_per_school(): void
    {
        $report = app(FilingReport::class)->report(2024);

        $this->assertSame(5, $report['total_on_record']);
        $this->assertSame(2, $report['total_applied']);
        $this->assertSame(1, $report['total_approved']);
        $this->assertSame(40.0, $report['filing_rate']);
        $this->assertSame(50.0, $report['approval_rate']);

        [$alpha, $beta] = $report['schools'];
        $this->assertSame('ALPHA COLLEGE-Main', $alpha['school_display']);
        $this->assertSame([4, 2, 1, 50.0, 50.0], [$alpha['on_record'], $alpha['applied'], $alpha['approved'], $alpha['filing_rate'], $alpha['approval_rate']]);
        $this->assertSame('BETA INSTITUTE', $beta['school_display']);
        $this->assertSame([1, 0, 0, 0.0, 0.0], [$beta['on_record'], $beta['applied'], $beta['approved'], $beta['filing_rate'], $beta['approval_rate']]);
    }

    public function test_a_range_of_years_adds_the_classes_together_and_skips_schools_without_graduates(): void
    {
        $report = app(FilingReport::class)->report(2023, 2024);

        $this->assertSame(6, $report['total_on_record']);
        $this->assertSame(3, $report['total_applied']);

        $empty = app(FilingReport::class)->report(2010);
        $this->assertSame([], $empty['schools']);
        $this->assertSame(0.0, $empty['filing_rate']);
    }

    public function test_received_applications_are_counted_by_the_year_they_were_filed(): void
    {
        $received = app(FilingReport::class)->receivedIn(2024);

        $this->assertSame(['applied' => 3, 'approved' => 2, 'processing' => 1, 'other_applied' => 1, 'other_approved' => 1, 'other_processing' => 0], $received);
        $this->assertSame(0, app(FilingReport::class)->receivedIn(2020)['applied']);
    }

    public function test_the_dashboard_adds_other_years_applicants_to_on_record(): void
    {
        $year = app(FilingReport::class)->dashboard(2024);

        $this->assertSame(5, $year['year_graduates']);
        $this->assertSame(6, $year['on_record']);
        $this->assertSame(3, $year['applied']);
        $this->assertSame(3, $year['not_yet_applied']);
        $this->assertSame(50.0, $year['filing_rate']);
        $this->assertSame(16.7, $year['processing_rate']);
        $this->assertSame(33.3, $year['approved_rate']);
        $this->assertSame(['CUM LAUDE' => 3, 'MAGNA CUM LAUDE' => 1, 'SUMMA CUM LAUDE' => 1], $year['tiers']);
        $this->assertSame('ALPHA COLLEGE-Main', $year['schools'][0]['school_display']);
    }

    public function test_the_trend_places_each_series_on_its_own_date(): void
    {
        $trend = app(FilingReport::class)->monthly(2024, 2024);

        $this->assertCount(12, $trend['months']);
        $this->assertSame(1, $trend['undated']);
        $month = fn (int $m) => $trend['months'][$m - 1];

        $this->assertSame(2, $month(5)['on_record']);
        $this->assertSame(2, $month(6)['on_record']);
        $this->assertSame(1, $month(9)['processing']);
        $this->assertSame(1, $month(3)['approved']);
        $this->assertSame(1, $month(10)['approved']);
        $this->assertSame(0, $month(1)['on_record'] + $month(1)['processing'] + $month(1)['approved']);
    }

    public function test_the_download_choice_becomes_a_range_of_graduation_years(): void
    {
        $years = [2024, 2023, 2021, 2019];

        $this->assertSame([2023, 2023], FilingReport::resolveRange($years, 'year', 2023, null));
        $this->assertNull(FilingReport::resolveRange($years, 'year', 2022, null));
        $this->assertNull(FilingReport::resolveRange($years, 'year', null, null));
        $this->assertSame([2019, 2024], FilingReport::resolveRange($years, 'range', null, 'all'));
        $this->assertSame([2022, 2024], FilingReport::resolveRange($years, 'range', null, 'past3'));
        $this->assertSame([2020, 2024], FilingReport::resolveRange($years, 'range', null, 'past5'));
        $this->assertNull(FilingReport::resolveRange($years, 'range', null, 'forever'));
        $this->assertNull(FilingReport::resolveRange([], 'range', null, 'all'));
    }

    public function test_an_admin_opens_the_dashboard_on_the_latest_year(): void
    {
        $this->actingAs($this->admin)->get('/hge/dashboard')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Hge/Dashboard/Index')
            ->where('years', [2024, 2023])
            ->where('year.year', 2024)
            ->where('year.on_record', 6)
            ->where('totals.total_graduates', 6)
            ->where('totals.schools_with_records', 2)
            ->has('uploads', 2));
    }

    public function test_an_unknown_year_falls_back_to_the_latest(): void
    {
        $this->actingAs($this->admin)->get('/hge/dashboard?year=1999')->assertInertia(fn (Assert $page) => $page->where('year.year', 2024));
        $this->actingAs($this->admin)->get('/hge/dashboard?year=2023')->assertInertia(fn (Assert $page) => $page->where('year.year', 2023));
    }

    public function test_the_dashboard_is_empty_before_any_records(): void
    {
        HgeApplication::query()->delete();
        HgeGraduate::query()->delete();
        HgeUpload::query()->delete();

        $this->actingAs($this->admin)->get('/hge/dashboard')->assertOk()->assertInertia(fn (Assert $page) => $page->where('years', [])->where('year.on_record', 0));
    }

    public function test_the_year_slicer_gets_one_years_figures(): void
    {
        $this->actingAs($this->admin)->getJson('/hge/dashboard/year?year=2023')->assertOk()
            ->assertJsonPath('year', 2023)->assertJsonPath('year_graduates', 1)->assertJsonPath('applied', 0);

        $this->actingAs($this->admin)->getJson('/hge/dashboard/year')->assertUnprocessable();
        $this->actingAs($this->admin)->getJson('/hge/dashboard/year?year=abc')->assertUnprocessable();
    }

    public function test_the_filing_report_downloads_as_a_workbook(): void
    {
        $response = $this->actingAs($this->admin)->get('/hge/dashboard/report?mode=year&year=2024')->assertOk();

        $this->assertStringContainsString('APPLICATION_FILING_REPORT_2024.xlsx', $response->headers->get('content-disposition'));

        $reader = new Reader;
        $reader->open($response->baseResponse->getFile()->getPathname());
        $rows = [];

        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = $row->toArray();
            }
        }

        $reader->close();

        $this->assertSame('APPLICATION FILING REPORT - 2024', $rows[0][0]);
        $this->assertSame(['SCHOOL', 'ON RECORD', 'APPLIED', 'APPROVED', 'FILING RATE', 'APPROVAL RATE'], $rows[1]);
        $this->assertSame(['ALPHA COLLEGE-MAIN', 4, 2, 1, '50%', '50%'], $rows[2]);
        $this->assertSame(['TOTAL', 5, 2, 1, '40%', '50%'], end($rows));
        $this->assertDatabaseHas('audit_logs', ['action' => 'hge.report.downloaded']);
    }

    public function test_a_range_download_is_named_after_the_years(): void
    {
        $response = $this->actingAs($this->admin)->get('/hge/dashboard/report?mode=range&range=all')->assertOk();

        $this->assertStringContainsString('APPLICATION_FILING_REPORT_2023-2024.xlsx', $response->headers->get('content-disposition'));
    }

    public function test_a_download_for_a_year_without_records_is_refused(): void
    {
        $this->actingAs($this->admin)->get('/hge/dashboard/report?mode=year&year=1999')->assertStatus(422);
        $this->actingAs($this->admin)->get('/hge/dashboard/report?mode=range&range=forever')->assertStatus(422);
        $this->actingAs($this->admin)->get('/hge/dashboard/report?mode=other')->assertSessionHasErrors('mode');
        $this->assertSame(0, AuditLog::query()->where('action', 'hge.report.downloaded')->count());
    }

    public function test_a_user_cannot_use_the_dashboard(): void
    {
        $user = User::factory()->create(['role' => UserRole::User]);

        $this->actingAs($user)->get('/hge/dashboard')->assertForbidden();
        $this->actingAs($user)->getJson('/hge/dashboard/year?year=2024')->assertForbidden();
        $this->actingAs($user)->get('/hge/dashboard/report?mode=year&year=2024')->assertForbidden();
    }

    public function test_the_help_guide_is_open_to_everyone_but_hides_admin_sections_from_a_user(): void
    {
        $user = User::factory()->create(['role' => UserRole::User]);
        $this->actingAs($user)->get('/hge/help')->assertOk()->assertInertia(function (Assert $page) {
            $page->component('Hge/Help/Index');
            $sections = collect($page->toArray()['props']['groups'])->flatMap(fn ($group) => collect($group['sections'])->pluck('id'));

            $this->assertContains('lookup', $sections);
            $this->assertNotContains('upload-pdf', $sections);
            $this->assertNotContains('settings', $sections);
            $this->assertNotContains('dashboard', $sections);
        });

        $this->actingAs($this->admin)->get('/hge/help')->assertInertia(function (Assert $page) {
            $sections = collect($page->toArray()['props']['groups'])->flatMap(fn ($group) => collect($group['sections'])->pluck('id'));

            $this->assertEqualsCanonicalizing(collect(HelpGuide::sections())->pluck('id')->all(), $sections->all());
        });

    }

    public function test_the_help_guide_no_longer_talks_about_passwords_or_the_old_menu(): void
    {
        $text = json_encode(HelpGuide::sections());

        foreach (['LOGOUT', 'Forgot password', 'username and password', 'CREATE DB BACKUP', 'SETTINGS'] as $legacy) {
            $this->assertStringNotContainsString($legacy, $text);
        }

        $this->assertEqualsCanonicalizing(
            collect(HelpGuide::sections())->pluck('id')->all(),
            collect(HelpGuide::GROUPS)->flatten()->all(),
            'Every section must belong to a group of the contents.',
        );
    }

    public function test_a_user_does_not_get_the_admin_parts_or_problems_of_a_section(): void
    {
        $user = collect(HelpGuide::forRole(false))->flatMap(fn ($group) => $group['sections'])->keyBy('id');
        $admin = collect(HelpGuide::forRole(true))->flatMap(fn ($group) => $group['sections'])->keyBy('id');

        $this->assertCount(2, $user['lookup']['parts']);
        $this->assertCount(3, $admin['lookup']['parts']);
        $this->assertCount(4, $user['troubleshooting']['items']);
        $this->assertGreaterThan(4, count($admin['troubleshooting']['items']));
    }

    public function test_every_help_screenshot_exists_and_belongs_to_a_section(): void
    {
        $ids = collect(HelpGuide::sections())->pluck('id')->all();

        foreach (HelpGuide::FIGURES as $key => $figures) {
            $this->assertContains(explode('#', $key)[0], $ids, "Figures are keyed by a section id: {$key}");

            foreach ($figures as [$file, $alt, $caption]) {
                $this->assertFileExists(public_path("images/help/{$file}.webp"), "Missing screenshot {$file} for {$key}");
                $this->assertNotSame('', $alt.$caption);
            }
        }
    }}
