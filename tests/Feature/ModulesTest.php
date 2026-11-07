<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use App\Support\Modules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ModulesTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_dashboard_lists_the_modules_of_the_role(): void
    {
        $this->actingAs(User::factory()->create(['role' => UserRole::User]))
            ->get('/dashboard')
            ->assertInertia(fn ($page) => $page
                ->component('Dashboard')
                ->has('navigation')
                ->where('sections.0.cards.0.title', 'SPELS Central Database'));
    }

    public function test_a_user_cannot_open_admin_only_modules(): void
    {
        $user = User::factory()->create(['role' => UserRole::User]);

        $this->actingAs($user)->get('/copi')->assertForbidden();
        $this->actingAs($user)->get('/greencard')->assertOk();
    }

    public function test_an_admin_can_open_every_module(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        foreach (['/copi', '/enlookup', '/onsa/import', '/greencard'] as $path) {
            $this->get($path)->assertOk();
        }
    }

    public function test_no_page_appears_twice_in_a_roles_sidebar(): void
    {
        foreach ([UserRole::Admin, UserRole::User] as $role) {
            $hrefs = collect(Modules::navigation($role))
                ->flatMap(fn (array $entry) => $entry['items'] ?? [$entry])
                ->pluck('href')
                ->filter();

            $this->assertSame($hrefs->unique()->count(), $hrefs->count(), "A page is listed twice for {$role->value}.");
        }
    }

    public function test_modules_need_a_signed_in_user(): void
    {
        $this->get('/greencard')->assertRedirect('/login');
    }
}
