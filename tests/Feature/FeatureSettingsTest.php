<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\User;
use App\Support\Features;
use App\Support\Modules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FeatureSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_administrator_switches_hge_off_and_on(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->patch('/settings/features/hge', ['enabled' => false])->assertSessionDoesntHaveErrors();

        $this->assertDatabaseHas('feature_settings', ['key' => 'hge', 'enabled' => false, 'updated_by' => $admin->id]);
        $this->assertFalse(app(Features::class)->enabled('hge'));

        $this->patch('/settings/features/hge', ['enabled' => true]);

        $this->assertTrue(app(Features::class)->enabled('hge'));
        $this->assertSame(['feature.disabled', 'feature.enabled'], AuditLog::orderBy('id')->pluck('action')->all());
    }

    public function test_a_switched_off_feature_is_hidden_and_closed(): void
    {
        $admin = User::factory()->admin()->create();
        $user = User::factory()->create(['role' => UserRole::User]);
        app(Features::class)->set('hge', false);

        $this->actingAs($admin)->get('/hge/lookup')->assertForbidden();
        $this->actingAs($user)->get('/hge/lookup')->assertForbidden();

        foreach ([UserRole::Admin, UserRole::User] as $role) {
            $groups = collect(Modules::navigation($role))->pluck('group');
            $this->assertNotContains('HGE Latin Honor', $groups, "HGE is still in the {$role->value} sidebar.");
            $this->assertNotContains('HGE Latin Honor', collect(Modules::sections($role))->pluck('cards')->flatten(1)->pluck('title'));
        }
    }

    public function test_while_hge_is_off_both_roles_get_a_link_to_the_hge_system_when_its_url_is_set(): void
    {
        app(Features::class)->set('hge', false);
        $links = fn (UserRole $role) => collect(Modules::navigation($role))->where('group', 'HGE Latin Honor')->flatMap(fn ($group) => $group['items'])->all();

        $this->assertSame([], $links(UserRole::Admin));

        config(['eris.hge_url' => 'https://imis.example.test/applications/7/launch']);

        foreach ([UserRole::Admin, UserRole::User] as $role) {
            $this->assertSame(
                [['label' => 'Open HGE System', 'href' => 'https://imis.example.test/applications/7/launch', 'icon' => 'externalLink', 'external' => true]],
                $links($role),
            );
        }

        app(Features::class)->set('hge', true);

        $this->assertNotContains('Open HGE System', collect(Modules::navigation(UserRole::Admin))->where('group', 'HGE Latin Honor')->flatMap(fn ($group) => collect($group['items'])->pluck('label'))->all());
    }

    public function test_a_feature_is_on_in_tests_and_off_in_production_until_an_administrator_says_otherwise(): void
    {
        $this->assertTrue(app(Features::class)->enabled('hge'));
        $this->actingAs(User::factory()->admin()->create())->get('/hge/lookup')->assertOk();

        config(['eris.features.hge.default' => false]);
        app()->forgetInstance(Features::class);

        $this->assertFalse(app(Features::class)->enabled('hge'));
    }

    public function test_only_an_administrator_opens_the_settings(): void
    {
        $this->actingAs(User::factory()->create(['role' => UserRole::User]))->get('/settings/features')->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => UserRole::User]))->patch('/settings/features/hge', ['enabled' => false])->assertForbidden();

        $this->actingAs(User::factory()->admin()->create())->get('/settings/features')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('Settings/Features/Index')->where('features.0.key', 'hge'));
    }

    public function test_only_registered_features_with_a_yes_or_no_can_be_set(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        $this->patch('/settings/features/copi', ['enabled' => false])->assertNotFound();
        $this->patch('/settings/features/hge', ['enabled' => 'maybe'])->assertSessionHasErrors('enabled');
        $this->patch('/settings/features/hge', [])->assertSessionHasErrors('enabled');

        $this->assertDatabaseCount('feature_settings', 0);
    }
}
