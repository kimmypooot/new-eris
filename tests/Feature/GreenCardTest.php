<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class GreenCardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('greencards');
        Storage::disk('greencards')->put('Abadines, Aurora T..jpg', 'jpeg-bytes');
        Storage::disk('greencards')->put('Zosa, Segundo M..jpg', 'jpeg-bytes');
        Storage::disk('greencards')->put('Cruz, Juan D..jpg', 'jpeg-bytes');
        Storage::disk('greencards')->put('notes.txt', 'not a card');
    }

    public function test_it_needs_a_sign_in_and_opens_to_both_roles(): void
    {
        $this->get('/greencard')->assertRedirect('/login');
        $this->actingAs(User::factory()->create())->get('/greencard')->assertOk();
        $this->actingAs(User::factory()->admin()->create())->get('/greencard')->assertOk();
    }

    public function test_the_list_shows_only_images_sorted_by_name_and_searches(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get('/greencard')->assertInertia(fn ($page) => $page
            ->component('GreenCard/Index')
            ->has('cards.data', 3)
            ->where('cards.data.0.person', 'Abadines, Aurora T.')
            ->where('cards.data.2.person', 'Zosa, Segundo M.'));

        $this->get('/greencard?sort=person&dir=desc')->assertInertia(fn ($page) => $page->where('cards.data.0.person', 'Zosa, Segundo M.'));
        $this->get('/greencard?search=cruz')->assertInertia(fn ($page) => $page->has('cards.data', 1)->where('cards.data.0.file', 'Cruz, Juan D..jpg'));
    }

    public function test_the_list_is_paged(): void
    {
        foreach (range(1, 30) as $n) {
            Storage::disk('greencards')->put(sprintf('Person, Number %02d.jpg', $n), 'x');
        }
        $this->actingAs(User::factory()->create());

        $this->get('/greencard')->assertInertia(fn ($page) => $page->has('cards.data', 25)->where('cards.total', 33)->where('cards.last_page', 2));
        $this->get('/greencard?page=2')->assertInertia(fn ($page) => $page->has('cards.data', 8));
    }

    public function test_a_card_is_served_inline_and_the_view_is_logged(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get('/greencard/file?name='.urlencode('Cruz, Juan D..jpg'))
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $this->assertTrue(AuditLog::where('action', 'greencard.viewed')->where('after->file', 'Cruz, Juan D..jpg')->exists());
    }

    public function test_a_card_can_be_downloaded(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get('/greencard/file?name='.urlencode('Cruz, Juan D..jpg').'&download=1')->assertOk()->assertDownload('Cruz, Juan D..jpg');
        $this->assertTrue(AuditLog::where('action', 'greencard.downloaded')->exists());
    }

    public function test_only_card_images_by_bare_name_can_be_requested(): void
    {
        Storage::disk('greencards')->put('sub/Hidden, Person.jpg', 'x');
        $this->actingAs(User::factory()->create());

        foreach (['notes.txt', 'missing.jpg', '../.env', '..%2F..%2F.env', 'sub/Hidden, Person.jpg', ''] as $name) {
            $this->get('/greencard/file?name='.$name)->assertNotFound();
        }
        $this->get('/greencard/file')->assertNotFound();
    }

    public function test_the_import_command_copies_images_and_skips_what_is_there(): void
    {
        Storage::fake('greencards');
        $source = sys_get_temp_dir().'/legacy-greencards-'.uniqid();
        mkdir($source);
        file_put_contents("{$source}/Lim, Ana B..jpg", 'aaaa');
        file_put_contents("{$source}/Lim, Ben C..JPG", 'bbbb');
        file_put_contents("{$source}/Thumbs.db", 'junk');

        $this->artisan('eris:import-greencards', ['path' => $source, '--dry-run' => true])->expectsOutputToContain('Would copy 2 image(s)')->assertSuccessful();
        Storage::disk('greencards')->assertMissing('Lim, Ana B..jpg');

        $this->artisan('eris:import-greencards', ['path' => $source])->expectsOutputToContain('Copied 2 image(s); 0 already there; 1 skipped')->assertSuccessful();
        Storage::disk('greencards')->assertExists('Lim, Ana B..jpg');
        Storage::disk('greencards')->assertExists('Lim, Ben C..JPG');

        $this->artisan('eris:import-greencards', ['path' => $source])->expectsOutputToContain('Copied 0 image(s); 2 already there')->assertSuccessful();

        array_map('unlink', glob("{$source}/*"));
        rmdir($source);
    }

    public function test_the_import_command_refuses_a_missing_folder(): void
    {
        $this->artisan('eris:import-greencards', ['path' => '/no/such/folder'])->assertFailed();
    }
}
