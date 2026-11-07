<?php

namespace Tests\Feature;

use App\Models\HgeApplication;
use App\Models\HgeGraduate;
use App\Models\User;
use App\Support\Hge\LegacyImporter;
use App\Support\Hge\ParityCheck;
use App\Support\Hge\Readiness;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsLegacyHgeDatabase;
use Tests\TestCase;

class HgeCutoverTest extends TestCase
{
    use BuildsLegacyHgeDatabase;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('hge');
        $this->openLegacyDatabase();
    }

    private function parity(): array
    {
        return (new ParityCheck($this->legacy))->run();
    }

    /**
     * @return list<string>
     */
    private function differing(array $checks): array
    {
        return collect($checks)->reject(fn (array $check) => $check['ok'])->pluck('check')->values()->all();
    }

    private function readiness(string $name): array
    {
        return collect((new Readiness)->run())->firstWhere('check', $name);
    }

    // ---------------------------------------------------------------- parity

    public function test_an_untouched_import_matches_the_legacy_database_everywhere(): void
    {
        (new LegacyImporter($this->legacy))->run();

        $checks = $this->parity();

        $this->assertTrue(ParityCheck::passed($checks), json_encode($this->differing($checks)));
        $this->assertContains('rows: latin_honor_graduates → hge_graduates', array_column($checks, 'check'));
        $this->assertContains('2025 graduates: on record / applied / approved', array_column($checks, 'check'));
    }

    public function test_nothing_imported_means_every_table_differs(): void
    {
        $checks = $this->parity();

        $this->assertFalse(ParityCheck::passed($checks));
        $this->assertContains('rows: schools → hge_schools', $this->differing($checks));
    }

    public function test_a_changed_value_shows_in_the_content_check_though_the_counts_agree(): void
    {
        (new LegacyImporter($this->legacy))->run();
        HgeGraduate::query()->whereKey(7)->update(['graduate_name' => 'DELA CRUZ, JUANITO']);

        $differing = $this->differing($this->parity());

        $this->assertSame(['content: latin_honor_graduates'], $differing);
    }

    public function test_a_lost_application_shows_in_the_counts_and_the_year_figures(): void
    {
        (new LegacyImporter($this->legacy))->run();
        HgeApplication::query()->delete();

        $differing = $this->differing($this->parity());

        $this->assertContains('rows: graduate_applications → hge_applications', $differing);
        $this->assertContains('content: graduate_applications', $differing);
        $this->assertContains('2025 graduates: on record / applied / approved', $differing);
        $this->assertContains('2026 applications received / from other years', $differing);
    }

    public function test_the_parity_command_needs_a_legacy_database_name(): void
    {
        config(['hge.legacy.database' => null]);

        $this->artisan('hge:parity')->expectsOutputToContain('Name the legacy database')->assertFailed();
    }

    // ------------------------------------------------------------- readiness

    public function test_an_empty_installation_is_not_ready(): void
    {
        $this->assertSame(Readiness::FAIL, $this->readiness('Imported data')['status']);
        $this->assertFalse(Readiness::ready((new Readiness)->run()));
        $this->artisan('hge:ready')->assertFailed();
    }

    public function test_uploaded_files_must_be_on_the_disk(): void
    {
        (new LegacyImporter($this->legacy))->run();

        $missing = $this->readiness('Uploaded list files');
        $this->assertSame(Readiness::FAIL, $missing['status']);
        $this->assertStringContainsString('1 of 1 are missing', $missing['detail']);

        Storage::disk('hge')->put('pdfs/SCHOOL_2025_1.pdf', 'pdf');

        $this->assertSame(Readiness::OK, $this->readiness('Uploaded list files')['status']);
        $this->assertSame(Readiness::OK, $this->readiness('Imported data')['status']);
    }

    public function test_the_queue_connection_must_exist_and_sync_is_a_warning(): void
    {
        config(['hge.queue.connection' => 'hge']);
        $this->assertSame(Readiness::OK, $this->readiness('Extraction queue')['status']);

        config(['hge.queue.connection' => 'sync']);
        $this->assertSame(Readiness::WARN, $this->readiness('Extraction queue')['status']);

        config(['hge.queue.connection' => 'nowhere']);
        $this->assertSame(Readiness::FAIL, $this->readiness('Extraction queue')['status']);
    }

    public function test_ai_keys_are_judged_by_presence_and_expiry(): void
    {
        config(['hge.ai.slots' => [['provider' => 'gemini', 'key' => null, 'expires' => null]]]);
        $this->assertSame(Readiness::WARN, $this->readiness('AI keys')['status']);

        config(['hge.ai.slots' => [['provider' => 'gemini', 'key' => 'abcd1234', 'expires' => null]]]);
        $this->assertSame(Readiness::OK, $this->readiness('AI keys')['status']);

        config(['hge.ai.slots' => [['provider' => 'gemini', 'key' => 'abcd1234', 'expires' => now()->addDays(3)->toDateString()]]]);
        $this->assertSame(Readiness::WARN, $this->readiness('AI keys')['status']);
        $this->assertStringContainsString('Expiring within a week', $this->readiness('AI keys')['detail']);
    }

    public function test_the_key_itself_is_never_printed(): void
    {
        config(['hge.ai.slots' => [['provider' => 'claude', 'key' => 'sk-super-secret-value', 'expires' => null]]]);

        $this->assertStringNotContainsString('super-secret', json_encode((new Readiness)->run()));
    }

    public function test_people_without_an_eris_account_are_a_warning_until_they_sign_in(): void
    {
        (new LegacyImporter($this->legacy))->run();
        $this->assertSame(Readiness::WARN, $this->readiness('Who did what')['status']);

        User::factory()->create(['username' => 'LFOI']);
        User::factory()->create(['username' => 'admin']);
        (new LegacyImporter($this->legacy))->run();

        $this->assertSame(Readiness::OK, $this->readiness('Who did what')['status']);
    }

    public function test_an_application_dated_before_graduation_is_a_warning(): void
    {
        (new LegacyImporter($this->legacy))->run();
        $this->assertSame(Readiness::OK, $this->readiness('Application dates')['status']);

        HgeApplication::query()->update(['application_date' => '2020-01-01']);

        $this->assertSame(Readiness::WARN, $this->readiness('Application dates')['status']);
    }

    public function test_a_complete_installation_passes_the_command(): void
    {
        (new LegacyImporter($this->legacy))->run();
        Storage::disk('hge')->put('pdfs/SCHOOL_2025_1.pdf', 'pdf');
        User::factory()->create(['username' => 'LFOI']);
        User::factory()->create(['username' => 'admin']);
        (new LegacyImporter($this->legacy))->run();

        $this->assertTrue(Readiness::ready((new Readiness)->run()));
        $this->artisan('hge:ready')->assertSuccessful();
    }
}
