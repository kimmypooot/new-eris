<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\HgeApplication;
use App\Models\HgeGraduate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class HgeApplicationTest extends TestCase
{
    use RefreshDatabase;

    private function user(): User
    {
        return User::factory()->create(['role' => UserRole::User]);
    }

    private function graduate(int $year = 2025): HgeGraduate
    {
        return HgeGraduate::factory()->create(['graduation_date' => "{$year}-05-30", 'graduation_year' => $year]);
    }

    public function test_any_user_can_file_an_application_and_it_is_recorded_with_who_and_when(): void
    {
        $graduate = $this->graduate();
        $user = $this->user();

        $this->actingAs($user)->post("/hge/lookup/{$graduate->id}/application", ['application_date' => '2026-02-10'])->assertSessionHas('status');

        $application = HgeApplication::firstOrFail();
        $this->assertSame($graduate->id, $application->graduate_id);
        $this->assertSame($user->id, $application->applied_by);
        $this->assertSame('2026-02-10', $application->application_date->toDateString());
        $this->assertNull($application->approved_at);
        $this->assertDatabaseHas('audit_logs', ['action' => 'hge.application.filed', 'user_id' => $user->id]);
    }

    public function test_an_application_cannot_be_dated_before_the_year_the_applicant_graduated(): void
    {
        $graduate = $this->graduate(2025);

        $this->actingAs($this->user())->post("/hge/lookup/{$graduate->id}/application", ['application_date' => '2024-12-31'])
            ->assertSessionHas('error', fn (string $m) => str_contains($m, 'before the year the applicant graduated (2025)'));
        $this->assertSame(0, HgeApplication::count());

        $this->actingAs($this->user())->post("/hge/lookup/{$graduate->id}/application", ['application_date' => '2025-01-01'])->assertSessionHas('status');
    }

    public function test_the_graduation_date_decides_the_year_not_the_stored_year(): void
    {
        $graduate = HgeGraduate::factory()->create(['graduation_date' => '2026-06-04', 'graduation_year' => 2025]);

        $this->actingAs($this->user())->post("/hge/lookup/{$graduate->id}/application", ['application_date' => '2025-12-01'])->assertSessionHas('error');
    }

    public function test_a_graduate_cannot_file_twice_and_the_date_must_be_real(): void
    {
        $graduate = $this->graduate();
        HgeApplication::factory()->create(['graduate_id' => $graduate->id]);
        $user = $this->user();

        $this->actingAs($user)->post("/hge/lookup/{$graduate->id}/application", ['application_date' => '2026-02-10'])->assertSessionHas('error', 'This graduate has already filed an application.');
        $this->actingAs($user)->post('/hge/lookup/'.$this->graduate()->id.'/application', ['application_date' => '2026-02-31'])->assertSessionHasErrors('application_date');
        $this->assertSame(1, HgeApplication::count());
    }

    public function test_only_an_administrator_approves_and_only_a_filed_application(): void
    {
        $graduate = $this->graduate();
        $admin = User::factory()->admin()->create();

        $this->actingAs($this->user())->patch("/hge/lookup/{$graduate->id}/application", ['approval_date' => '2026-03-01'])->assertForbidden();
        $this->actingAs($admin)->patch("/hge/lookup/{$graduate->id}/application", ['approval_date' => '2026-03-01'])->assertSessionHas('error', 'This graduate has not filed an application yet.');

        HgeApplication::factory()->create(['graduate_id' => $graduate->id, 'application_date' => '2026-02-10']);
        $this->actingAs($admin)->patch("/hge/lookup/{$graduate->id}/application", ['approval_date' => '2026-03-01'])->assertSessionHas('status');

        $application = $graduate->application()->first();
        $this->assertSame('2026-03-01', $application->approved_at->toDateString());
        $this->assertSame($admin->id, $application->approved_by);
        $this->assertSame('2026-02-10', $application->application_date->toDateString());
    }

    public function test_an_approval_date_follows_the_same_year_rule(): void
    {
        $graduate = $this->graduate(2025);
        HgeApplication::factory()->create(['graduate_id' => $graduate->id]);

        $this->actingAs(User::factory()->admin()->create())->patch("/hge/lookup/{$graduate->id}/application", ['approval_date' => '2023-03-01'])->assertSessionHas('error');
        $this->assertNull($graduate->application()->first()->approved_at);
    }

    public function test_anyone_may_take_back_a_filing_but_only_an_administrator_an_approval(): void
    {
        $filed = $this->graduate();
        $approved = $this->graduate();
        HgeApplication::factory()->create(['graduate_id' => $filed->id]);
        HgeApplication::factory()->approved()->create(['graduate_id' => $approved->id, 'approved_by' => User::factory()->admin()->create()->id]);
        $user = $this->user();
        $admin = User::factory()->admin()->create();

        $this->actingAs($user)->delete("/hge/lookup/{$filed->id}/application")->assertSessionHas('status', 'Application reverted.');
        $this->assertNull($filed->application()->first());

        $this->actingAs($user)->delete("/hge/lookup/{$approved->id}/application")->assertSessionHas('error', 'Administrator access is required to revert an approval.');
        $this->assertTrue($approved->application()->first()->isApproved());

        $this->actingAs($admin)->delete("/hge/lookup/{$approved->id}/application")->assertSessionHas('status');
        $application = $approved->application()->first();
        $this->assertNull($application->approved_at);
        $this->assertNull($application->approved_by);
        $this->assertNotNull($application->application_date);
        $this->assertDatabaseHas('audit_logs', ['action' => 'hge.application.reverted']);
    }

    public function test_reverting_nothing_is_an_error(): void
    {
        $this->actingAs($this->user())->delete('/hge/lookup/'.$this->graduate()->id.'/application')->assertSessionHas('error', 'This graduate has not filed an application.');
    }

    public function test_the_status_follows_each_step_in_look_up(): void
    {
        $graduate = $this->graduate();
        $admin = User::factory()->admin()->create();
        $status = fn () => $this->actingAs($admin)->get('/hge/lookup')->viewData('page')['props']['records']['data'][0]['status'];

        $this->assertNull($status());
        $this->actingAs($admin)->post("/hge/lookup/{$graduate->id}/application", ['application_date' => '2026-02-10']);
        $this->assertSame('processing', $status());
        $this->actingAs($admin)->patch("/hge/lookup/{$graduate->id}/application", ['approval_date' => '2026-03-01']);
        $this->assertSame('approved', $status());
        $this->actingAs($admin)->delete("/hge/lookup/{$graduate->id}/application");
        $this->assertSame('processing', $status());
    }

    public function test_the_audit_command_lists_leftovers_and_only_removes_them_when_asked(): void
    {
        Storage::fake('hge');
        $fine = $this->graduate(2025);
        $bad = $this->graduate(2025);
        $badApproval = $this->graduate(2025);
        HgeApplication::factory()->create(['graduate_id' => $fine->id, 'application_date' => '2026-01-01']);
        HgeApplication::factory()->create(['graduate_id' => $bad->id, 'application_date' => '2024-01-01']);
        HgeApplication::factory()->create(['graduate_id' => $badApproval->id, 'application_date' => '2025-06-01', 'approved_at' => '2024-02-02']);

        $this->artisan('hge:audit-application-dates')->expectsOutputToContain('2 application(s) break the rule')->assertSuccessful();
        $this->assertSame(3, HgeApplication::count());

        $this->artisan('hge:audit-application-dates', ['--apply' => true])->expectsOutputToContain('2 application(s) removed')->assertSuccessful();

        $this->assertSame([$fine->id], HgeApplication::pluck('graduate_id')->all());
        $copies = Storage::disk('hge')->files('reports');
        $this->assertCount(1, $copies);
        $this->assertStringContainsString((string) $bad->id, Storage::disk('hge')->get($copies[0]));
        $this->assertDatabaseHas('audit_logs', ['action' => 'hge.application.invalid_removed']);
    }

    public function test_the_audit_command_is_quiet_when_all_is_well(): void
    {
        HgeApplication::factory()->create(['graduate_id' => $this->graduate(2025)->id, 'application_date' => '2026-01-01']);

        $this->artisan('hge:audit-application-dates')->expectsOutputToContain('Every application is dated in or after')->assertSuccessful();
    }
}
