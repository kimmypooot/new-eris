<?php

namespace Tests\Feature\Auth;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ImisSsoTest extends TestCase
{
    use RefreshDatabase;

    private const VALIDATE_URL = 'http://imis.test/api/v1/sso/validate';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.imis.sso_url' => self::VALIDATE_URL,
            'services.imis.audience' => 'eris.test',
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function fakeImis(array $overrides = []): void
    {
        Http::fake([self::VALIDATE_URL => Http::response([
            'success' => true,
            'user' => [
                'id' => 42,
                'username' => 'jamorden',
                'fname' => 'Juan',
                'lname' => 'Amorden',
                'email' => 'juan@example.com',
                'role_code' => 'user',
                'position' => 'Human Resource Specialist I',
                'photo_url' => 'https://imis.test/photos/abc.jpg',
                ...$overrides,
            ],
        ])]);
    }

    public function test_the_sso_page_shows_the_splash_with_the_token(): void
    {
        $this->get('/sso?sso_token=abc123')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Auth/ImisSso')->where('token', 'abc123'));
    }

    public function test_a_valid_token_creates_the_account_and_signs_in(): void
    {
        $this->fakeImis();

        $this->post('/sso', ['sso_token' => 'abc123'])->assertRedirect('/dashboard');

        $user = User::sole();
        $this->assertAuthenticatedAs($user);
        $this->assertNotNull(session('auth.started_at'), 'The sign-in starts the session limit clock.');
        $this->assertSame(42, $user->imis_user_id);
        $this->assertSame('jamorden', $user->username);
        $this->assertSame('Juan Amorden', $user->name);
        $this->assertSame(UserRole::User, $user->role);
        $this->assertSame('Human Resource Specialist I', $user->position);
        $this->assertSame('https://imis.test/photos/abc.jpg', $user->photo_url);

        Http::assertSent(fn (Request $request) => $request['token'] === 'abc123' && $request['audience'] === 'eris.test');
        $this->assertDatabaseHas('audit_logs', ['user_id' => $user->id, 'action' => 'login']);
    }

    public function test_a_returning_user_gets_the_role_imis_holds_now(): void
    {
        $user = User::factory()->create(['imis_user_id' => 42, 'username' => 'jamorden', 'role' => UserRole::User]);
        $this->fakeImis(['role_code' => 'admin']);

        $this->post('/sso', ['sso_token' => 'abc123'])->assertRedirect('/dashboard');

        $this->assertSame(UserRole::Admin, $user->fresh()->role);
        $this->assertSame(1, User::count());
    }

    public function test_someone_without_an_eris_role_is_refused(): void
    {
        $this->fakeImis(['role_code' => null]);

        $this->post('/sso', ['sso_token' => 'abc123'])
            ->assertRedirect('/login')
            ->assertSessionHas('error', 'You have not been given an ERIS role in IMIS. Please contact your administrator.');

        $this->assertGuest();
        $this->assertSame(0, User::count());
    }

    public function test_a_token_imis_rejects_is_refused(): void
    {
        Http::fake([self::VALIDATE_URL => Http::response(['success' => false], 422)]);

        $this->post('/sso', ['sso_token' => 'used'])->assertRedirect('/login')->assertSessionHas('error');

        $this->assertGuest();
    }

    public function test_an_unreachable_imis_is_refused(): void
    {
        Http::fake(fn () => throw new ConnectionException('timed out'));

        $this->post('/sso', ['sso_token' => 'abc123'])
            ->assertRedirect('/login')
            ->assertSessionHas('error', 'IMIS could not be reached. Please try again in a moment.');

        $this->assertGuest();
    }

    public function test_a_username_held_by_another_imis_user_is_refused(): void
    {
        User::factory()->create(['imis_user_id' => 7, 'username' => 'jamorden']);
        $this->fakeImis();

        $this->post('/sso', ['sso_token' => 'abc123'])->assertRedirect('/login')->assertSessionHas('error');

        $this->assertGuest();
    }

    public function test_sso_is_off_when_no_imis_url_is_set(): void
    {
        config(['services.imis.sso_url' => null]);

        $this->get('/sso?sso_token=abc123')->assertRedirect('/login');
    }

    public function test_guests_are_sent_to_the_sign_in_page(): void
    {
        $this->get('/dashboard')->assertRedirect('/login');

        $this->get('/login')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Auth/SignIn'));
    }

    public function test_signing_out_ends_the_session_and_is_audited(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post('/logout')->assertRedirect('/login');

        $this->assertGuest();
        $this->assertTrue(AuditLog::where('user_id', $user->id)->where('action', 'logout')->exists());
    }
}
