<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\HgeOcrKeyword;
use App\Models\HgeRecycleItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HgeKeywordTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_keyword_is_saved_in_upper_case_with_who_added_it(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->post('/hge/ocr-keywords', ['keyword' => ' bsab '])->assertSessionDoesntHaveErrors();

        $this->assertDatabaseHas('hge_ocr_keywords', ['keyword' => 'BSAB', 'created_by' => $admin->id]);
    }

    public function test_only_plausible_abbreviations_are_accepted(): void
    {
        $admin = User::factory()->admin()->create();

        foreach (['(.*)', 'BS<script>', '', str_repeat('A', 51)] as $bad) {
            $this->actingAs($admin)->post('/hge/ocr-keywords', ['keyword' => $bad])->assertSessionHasErrors('keyword');
        }

        $this->assertSame(0, HgeOcrKeyword::count());
    }

    public function test_a_keyword_exists_only_once(): void
    {
        HgeOcrKeyword::create(['keyword' => 'BSAB']);

        $this->actingAs(User::factory()->admin()->create())->post('/hge/ocr-keywords', ['keyword' => 'bsab'])->assertSessionHasErrors('keyword');
    }

    public function test_a_removed_keyword_goes_to_the_recycle_bin(): void
    {
        $keyword = HgeOcrKeyword::create(['keyword' => 'BPED']);

        $this->actingAs(User::factory()->admin()->create())->delete("/hge/ocr-keywords/{$keyword->id}");

        $this->assertDatabaseMissing('hge_ocr_keywords', ['id' => $keyword->id]);
        $this->assertSame('ocr_keyword', HgeRecycleItem::firstOrFail()->item_type);
    }

    public function test_a_user_cannot_manage_keywords(): void
    {
        $this->actingAs(User::factory()->create(['role' => UserRole::User]))->get('/hge/ocr-keywords')->assertForbidden();
    }
}
