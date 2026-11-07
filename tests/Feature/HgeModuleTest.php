<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use App\Support\Modules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HgeModuleTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_user_sees_only_the_lookup_and_school_records(): void
    {
        $hrefs = $this->hgeHrefs(UserRole::User);

        $this->assertSame(['/hge/lookup', '/hge/school-records', '/hge/help'], $hrefs);
    }

    public function test_an_admin_sees_every_hge_page(): void
    {
        $hrefs = $this->hgeHrefs(UserRole::Admin);

        $this->assertCount(11, $hrefs);
        $this->assertContains('/hge/dashboard', $hrefs);
        $this->assertContains('/hge/help', $hrefs);
        $this->assertContains('/hge/upload', $hrefs);
        $this->assertContains('/hge/tools', $hrefs);
    }

    public function test_a_user_can_open_the_lookup_but_not_admin_pages(): void
    {
        $user = User::factory()->create(['role' => UserRole::User]);

        $this->actingAs($user)->get('/hge/lookup')->assertOk();
        $this->actingAs($user)->get('/hge/school-records')->assertOk();
        $this->actingAs($user)->get('/hge/upload')->assertForbidden();
        $this->actingAs($user)->get('/hge/recycle-bin')->assertForbidden();
    }

    public function test_an_admin_can_open_every_hge_page(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        foreach ($this->hgeHrefs(UserRole::Admin) as $path) {
            $this->get($path)->assertOk();
        }
    }

    public function test_hge_pages_need_a_signed_in_user(): void
    {
        $this->get('/hge/lookup')->assertRedirect('/login');
    }

    public function test_hge_has_a_private_storage_disk(): void
    {
        $this->assertSame('local', config('filesystems.disks.hge.driver'));
        $this->assertArrayNotHasKey('url', config('filesystems.disks.hge'));
    }

    /**
     * @return list<string>
     */
    private function hgeHrefs(UserRole $role): array
    {
        return collect(Modules::navigation($role))
            ->where('group', 'HGE Latin Honor')
            ->flatMap(fn (array $entry) => $entry['items'])
            ->pluck('href')
            ->values()
            ->all();
    }
}
