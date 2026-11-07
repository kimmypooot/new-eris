<?php

namespace Tests\Feature;

use App\Models\HgeApplication;
use App\Models\HgeBulkReviewItem;
use App\Models\HgeGraduate;
use App\Models\HgeSchool;
use App\Models\HgeUpload;
use App\Models\User;
use App\Support\Hge\Bulk\BulkApplier;
use App\Support\Hge\Bulk\BulkMatcher;
use App\Support\Hge\Bulk\BulkReview;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The legacy bulk-filing tests, ported: matching sheet people to saved graduates
 * by name tokens, the preview's buckets, filing and approving, and the
 * needs-review list.
 */
class HgeBulkFilingTest extends TestCase
{
    use RefreshDatabase;

    private HgeSchool $abc;

    private HgeSchool $xyz;

    private HgeUpload $abcFirst;

    private HgeUpload $abcSecond;

    private HgeUpload $xyzFirst;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create();
        $this->abc = HgeSchool::factory()->create(['school_name' => 'ABC UNIVERSITY', 'campus' => 'MAIN']);
        $this->xyz = HgeSchool::factory()->create(['school_name' => 'XYZ COLLEGE', 'campus' => 'MAIN']);
        $this->abcFirst = HgeUpload::factory()->create(['school_id' => $this->abc->id, 'school_year' => '2025', 'upload_number' => 1]);
        $this->abcSecond = HgeUpload::factory()->create(['school_id' => $this->abc->id, 'school_year' => '2025', 'upload_number' => 2]);
        $this->xyzFirst = HgeUpload::factory()->create(['school_id' => $this->xyz->id, 'school_year' => '2025', 'upload_number' => 1]);
    }

    private function graduate(string $name, ?HgeUpload $upload = null, string $course = 'BSA'): HgeGraduate
    {
        $upload ??= $this->abcFirst;

        return HgeGraduate::factory()->create([
            'upload_id' => $upload->id, 'school_id' => $upload->school_id, 'graduate_name' => $name, 'course' => $course,
            'latin_honor' => 'CUM LAUDE', 'graduation_year' => 2020, 'graduation_date' => null,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function person(string $last, string $first, string $mi = '', string $middle = '', string $ext = '', string $date = '2024-04-02', int $row = 2): array
    {
        return compact('row', 'date', 'last', 'first', 'mi', 'middle', 'ext');
    }

    /**
     * @param  array<string, mixed>  $person
     * @return array{status: string, graduate_id: int|null, candidates: list<int>}
     */
    private function match(array $person): array
    {
        return BulkMatcher::matchPerson($person, (new BulkMatcher)->loadIndex());
    }

    // ------------------------------------------------------------ matching

    public function test_comma_and_no_comma_name_shapes_both_match(): void
    {
        $a = $this->graduate('SANDAGAN, NILVEN A.');
        $b = $this->graduate('Charisse Ella M. Montañez', $this->abcSecond);

        $match = $this->match($this->person('Sandagan', 'Nilven', 'A', 'Arozado'));

        $this->assertSame(['confident', $a->id], [$match['status'], $match['graduate_id']]);
        $this->assertSame($b->id, $this->match($this->person('MONTAÑEZ', 'CHARISSE ELLA', 'M', 'Mantua'))['graduate_id']);
    }

    public function test_the_middle_name_may_be_an_initial_or_the_whole_word(): void
    {
        $initial = $this->graduate('CRUZ, JUAN D.');
        $full = $this->graduate('CRUZ, MARIA SANTOS', $this->abcSecond);

        $this->assertSame($initial->id, $this->match($this->person('Cruz', 'Juan', 'D', 'Dela'))['graduate_id']);
        $this->assertSame($initial->id, $this->match($this->person('Cruz', 'Juan', 'D'))['graduate_id']);
        $this->assertSame($full->id, $this->match($this->person('Cruz', 'Maria', 'S', 'Santos'))['graduate_id']);
        $this->assertSame($full->id, $this->match($this->person('Cruz', 'Maria', '', 'Santos'))['graduate_id']);
    }

    public function test_a_wrong_initial_a_missing_token_or_another_person_is_not_found(): void
    {
        $this->graduate('CRUZ, JUAN D.');

        $this->assertSame('not_found', $this->match($this->person('Cruz', 'Juan', 'X', 'Xavier'))['status']);
        $this->assertSame('not_found', $this->match($this->person('Cruz', 'Pedro'))['status']);
        $this->assertSame('not_found', $this->match($this->person('Reyes', 'Juan'))['status']);
        $this->assertSame('not_found', $this->match($this->person('Cruz', 'Juan Carlos', 'D'))['status']);
    }

    public function test_an_honorific_and_a_stray_gwa_in_the_saved_name_are_ignored(): void
    {
        $record = $this->graduate('Ms. REYES, ANA 1.56');

        $this->assertSame($record->id, $this->match($this->person('Reyes', 'Ana'))['graduate_id']);
    }

    public function test_neither_side_having_a_middle_name_is_confident_and_one_sided_is_loose_or_not_found(): void
    {
        $plain = $this->graduate('REYES, ANA');

        $this->assertSame(['confident', $plain->id], [$this->match($this->person('Reyes', 'Ana'))['status'], $this->match($this->person('Reyes', 'Ana'))['graduate_id']]);

        $loose = $this->match($this->person('Reyes', 'Ana', 'B', 'Bautista'));
        $this->assertSame(['loose', $plain->id], [$loose['status'], $loose['graduate_id']]);

        $this->graduate('LOPEZ, MARK BAUTISTA', $this->abcSecond);
        $this->assertSame('not_found', $this->match($this->person('Lopez', 'Mark'))['status']);
    }

    public function test_different_people_sharing_a_name_are_ambiguous(): void
    {
        $this->graduate('REYES, ANA B.', $this->abcFirst, 'BSA');
        $this->graduate('REYES, ANA B.', $this->xyzFirst, 'BSIT');

        $match = $this->match($this->person('Reyes', 'Ana', 'B', 'Bautista'));

        $this->assertSame('ambiguous', $match['status']);
        $this->assertNull($match['graduate_id']);
        $this->assertCount(2, $match['candidates']);
    }

    public function test_exact_copies_collapse_to_the_oldest_or_to_the_one_with_an_application(): void
    {
        $first = $this->graduate('REYES, ANA B.', $this->abcFirst);
        $second = $this->graduate('REYES, ANA B.', $this->abcSecond);
        $person = $this->person('Reyes', 'Ana', 'B', 'Bautista');

        $match = $this->match($person);
        $this->assertSame(['confident', $first->id], [$match['status'], $match['graduate_id']]);

        HgeApplication::factory()->create(['graduate_id' => $second->id]);
        $this->assertSame($second->id, $this->match($person)['graduate_id']);
    }

    public function test_a_generational_extension_breaks_a_tie(): void
    {
        $this->graduate('CRUZ, JUAN SR.', $this->abcFirst, 'BSA');
        $junior = $this->graduate('CRUZ, JUAN JR.', $this->xyzFirst, 'BSIT');

        $this->assertSame($junior->id, $this->match($this->person('Cruz', 'Juan', '', '', 'JR'))['graduate_id']);
    }

    public function test_an_empty_database_matches_nothing(): void
    {
        $preview = (new BulkMatcher)->preview([$this->person('Cruz', 'Juan')]);

        $this->assertSame(1, $preview['counts']['not_found']);
        $this->assertSame([], $preview['to_file']);
    }

    // ------------------------------------------------------------- preview

    public function test_the_preview_sorts_people_into_every_bucket_and_writes_nothing(): void
    {
        $toFile = $this->graduate('SANDAGAN, NILVEN A.');
        $toApprove = $this->graduate('CRUZ, JUAN D.');
        HgeApplication::factory()->create(['graduate_id' => $toApprove->id]);
        $alreadyApproved = $this->graduate('DIZON, PEDRO E.');
        HgeApplication::factory()->approved()->create(['graduate_id' => $alreadyApproved->id]);
        $this->graduate('REYES, ANA');
        $this->graduate('LOPEZ, MARK T.', $this->abcFirst, 'BSA');
        $this->graduate('LOPEZ, MARK T.', $this->xyzFirst, 'BSIT');
        $before = HgeApplication::count();

        $preview = (new BulkMatcher)->preview([
            $this->person('Sandagan', 'Nilven', 'A', 'Arozado', '', '2024-04-02', 2),
            $this->person('Cruz', 'Juan', 'D', 'Dela', '', '2024-05-01', 3),
            $this->person('Dizon', 'Pedro', 'E', 'Enriquez', '', '2024-05-05', 7),
            $this->person('Reyes', 'Ana', 'B', 'Bautista', '', '2024-06-01', 4),
            $this->person('Lopez', 'Mark', 'T', 'Tan', '', '2024-07-01', 5),
            $this->person('Nobody', 'Here', '', '', '', '2024-08-01', 6),
        ], [['row' => 9, 'message' => 'X', 'name' => 'Y']]);

        // Filed but not yet approved still goes in: this batch's date approves it.
        $this->assertSame([['graduate_id' => $toFile->id, 'date' => '2024-04-02'], ['graduate_id' => $toApprove->id, 'date' => '2024-05-01']], $preview['to_file']);
        $this->assertSame(['people' => 6, 'to_file' => 2, 'already_approved' => 1, 'review' => 2, 'not_found' => 1, 'invalid' => 1, 'invalid_date' => 0], $preview['counts']);
        $this->assertStringContainsString('Loose', $preview['review'][0]['reason']);
        $this->assertStringContainsString('Ambiguous', $preview['review'][1]['reason']);
        $this->assertSame([['name' => 'REYES, ANA', 'school' => 'ABC UNIVERSITY-MAIN', 'year' => '2020']], $preview['review'][0]['saved']);
        $this->assertSame(['ABC UNIVERSITY-MAIN', 'XYZ COLLEGE-MAIN'], array_column($preview['review'][1]['saved'], 'school'));
        $this->assertSame($before, HgeApplication::count());
    }

    public function test_a_saved_record_claimed_by_two_people_goes_to_review(): void
    {
        $this->graduate('CRUZ, JUAN D.');

        $preview = (new BulkMatcher)->preview([$this->person('Cruz', 'Juan', 'D', 'Dela', '', '2024-04-02', 2), $this->person('Cruz', 'Juan', 'D', 'Dizon', '', '2024-04-03', 3)]);

        $this->assertSame([], $preview['to_file']);
        $this->assertSame(2, $preview['counts']['review']);
        $this->assertStringContainsString('Conflict', $preview['review'][0]['reason']);
    }

    public function test_a_date_before_the_graduation_year_is_reported_and_never_filed(): void
    {
        $graduate = $this->graduate('CRUZ, JUAN D.');
        $graduate->update(['graduation_year' => 2026, 'graduation_date' => '2026-05-30']);

        $preview = (new BulkMatcher)->preview([$this->person('Cruz', 'Juan', 'D', 'Dela', '', '2024-04-02', 12)]);

        $this->assertSame([], $preview['to_file']);
        $this->assertSame(1, $preview['counts']['invalid_date']);
        $this->assertSame(1, $preview['counts']['invalid']);
        $this->assertSame(12, $preview['date_errors'][0]['row']);
        $this->assertStringContainsString('before the year the applicant graduated (2026)', $preview['date_errors'][0]['message']);
    }

    // ------------------------------------------------------------- applying

    public function test_a_new_application_is_filed_and_approved_and_an_existing_one_is_only_approved(): void
    {
        $fresh = $this->graduate('A, A');
        $filed = $this->graduate('B, B');
        HgeApplication::factory()->create(['graduate_id' => $filed->id, 'application_date' => '2023-03-03', 'approved_at' => null]);
        $applier = app(BulkApplier::class);

        $counts = $applier->insertPairs([['graduate_id' => $fresh->id, 'date' => '2024-04-02'], ['graduate_id' => $filed->id, 'date' => '2024-05-05']], $this->admin);

        $this->assertSame(['filed' => 1, 'approved' => 1, 'skipped' => 0, 'invalid_date' => 0], $counts);
        $new = $fresh->application()->first();
        $this->assertSame(['2024-04-02', '2024-04-02', $this->admin->id, $this->admin->id], [$new->application_date->toDateString(), $new->approved_at->toDateString(), $new->applied_by, $new->approved_by]);
        $old = $filed->application()->first();
        $this->assertSame(['2023-03-03', '2024-05-05'], [$old->application_date->toDateString(), $old->approved_at->toDateString()]);
    }

    public function test_a_vanished_graduate_is_skipped_and_a_date_before_graduation_is_left_out(): void
    {
        $early = $this->graduate('C, C');
        $early->update(['graduation_year' => 2026, 'graduation_date' => '2026-06-01']);

        $counts = app(BulkApplier::class)->insertPairs([['graduate_id' => 999999, 'date' => '2024-04-02'], ['graduate_id' => $early->id, 'date' => '2024-04-02']], $this->admin);

        $this->assertSame(['filed' => 0, 'approved' => 0, 'skipped' => 1, 'invalid_date' => 1], $counts);
        $this->assertSame(0, HgeApplication::count());
    }

    public function test_confirming_files_the_matches_and_saves_the_uncertain_in_one_go(): void
    {
        $sure = $this->graduate('SANDAGAN, NILVEN A.');
        $loose = $this->graduate('REYES, ANA');
        $preview = (new BulkMatcher)->preview([$this->person('Sandagan', 'Nilven', 'A', 'Arozado'), $this->person('Reyes', 'Ana', 'B', 'Bautista', '', '2024-06-01', 4)]);

        $result = app(BulkApplier::class)->apply($preview['to_file'], $preview['review'], $this->admin, 'list.xls');

        $this->assertSame(1, $result['filed']);
        $this->assertSame(['added' => 1, 'updated' => 0, 'skipped' => 0], $result['review']);
        $this->assertNotNull($sure->application()->first());
        $item = HgeBulkReviewItem::firstOrFail();
        $this->assertSame([[$loose->id], 'loose', 'list.xls', 4], [$item->candidate_ids, $item->reason, $item->source_filename, $item->file_row]);
    }

    // ------------------------------------------------------- needs-review list

    private function reviewEntry(HgeGraduate $candidate, string $date = '2024-06-01', string $last = 'Reyes'): array
    {
        return ['status' => 'loose', 'reason' => 'Loose match: x', 'person' => $this->person($last, 'Ana', 'B', 'Bautista', '', $date, 4), 'candidate_ids' => [$candidate->id], 'saved' => []];
    }

    public function test_a_person_is_one_item_and_the_earlier_date_is_kept_when_raised_again(): void
    {
        $candidate = $this->graduate('REYES, ANA');
        $review = app(BulkReview::class);

        $review->save([$this->reviewEntry($candidate, '2024-06-01')], $this->admin, 'one.xls');
        $again = $review->save([$this->reviewEntry($candidate, '2024-03-01')], $this->admin, 'two.xls');

        $this->assertSame(['added' => 0, 'updated' => 1, 'skipped' => 0], $again);
        $this->assertSame(1, HgeBulkReviewItem::count());
        $this->assertSame(['2024-03-01', 'two.xls'], [HgeBulkReviewItem::first()->application_date->toDateString(), HgeBulkReviewItem::first()->source_filename]);
    }

    public function test_a_person_already_filed_dismissed_or_settled_is_never_raised_again(): void
    {
        $candidate = $this->graduate('REYES, ANA');
        $settledTwin = $this->graduate('REYES, ANA B.', $this->abcSecond);
        $review = app(BulkReview::class);
        $review->save([$this->reviewEntry($candidate)], $this->admin, 'one.xls');
        $review->dismiss(HgeBulkReviewItem::first()->id, $this->admin);
        HgeApplication::factory()->approved()->create(['graduate_id' => $settledTwin->id, 'application_date' => '2024-09-09']);

        $this->assertSame(['resolved'], $review->classify([$this->reviewEntry($candidate)]));
        $this->assertSame(['settled'], $review->classify([$this->reviewEntry($settledTwin, '2024-09-09', 'Other')]));
        $this->assertSame(['open'], $review->classify([$this->reviewEntry($settledTwin, '2024-09-10', 'Another')]));
        $this->assertSame(['added' => 0, 'updated' => 0, 'skipped' => 1], $review->save([$this->reviewEntry($candidate)], $this->admin, 'two.xls'));
    }

    public function test_listing_closes_the_items_someone_has_since_settled_and_flags_filed_candidates(): void
    {
        $candidate = $this->graduate('REYES, ANA');
        $other = $this->graduate('LOPEZ, MARK', $this->abcSecond);
        $review = app(BulkReview::class);
        $review->save([$this->reviewEntry($candidate), $this->reviewEntry($other, '2024-07-01', 'Lopez')], $this->admin, 'one.xls');
        HgeApplication::factory()->approved()->create(['graduate_id' => $candidate->id, 'application_date' => '2024-06-01']);
        HgeApplication::factory()->create(['graduate_id' => $other->id, 'application_date' => '2024-01-01']);

        $list = $review->pending();

        $this->assertSame(1, $list['total']);
        $this->assertSame('Lopez, Ana Bautista', $list['items'][0]['name']);
        $this->assertSame(['2024-01-01', false], [$list['items'][0]['candidates'][0]['applied_on'], $list['items'][0]['candidates'][0]['approved']]);
        $this->assertSame('dismissed', HgeBulkReviewItem::where('last_name', 'Reyes')->first()->status);
        $this->assertNull(HgeBulkReviewItem::where('last_name', 'Reyes')->first()->resolved_by);
    }

    public function test_filing_an_item_files_and_approves_with_the_files_date_and_closes_it(): void
    {
        $candidate = $this->graduate('REYES, ANA');
        $review = app(BulkReview::class);
        $review->save([$this->reviewEntry($candidate)], $this->admin, 'one.xls');
        $item = HgeBulkReviewItem::firstOrFail();

        $this->assertSame(['ok' => false, 'error' => 'That record is not one of the possible matches for this applicant.'], $review->file($item->id, $this->graduate('SOMEONE, ELSE')->id, $this->admin));

        $result = $review->file($item->id, $candidate->id, $this->admin);

        $this->assertSame(['ok' => true, 'graduate_name' => 'REYES, ANA', 'date' => '2024-06-01', 'person' => 'Reyes, Ana Bautista'], $result);
        $application = $candidate->application()->first();
        $this->assertSame(['2024-06-01', '2024-06-01'], [$application->application_date->toDateString(), $application->approved_at->toDateString()]);
        $item->refresh();
        $this->assertSame(['filed', $this->admin->id, $candidate->id], [$item->status, $item->resolved_by, $item->resolved_graduate_id]);
        $this->assertFalse($review->file($item->id, $candidate->id, $this->admin)['ok']);
    }

    public function test_filing_refuses_a_graduate_that_already_applied_and_a_date_before_graduation(): void
    {
        $applied = $this->graduate('REYES, ANA');
        HgeApplication::factory()->create(['graduate_id' => $applied->id]);
        $early = $this->graduate('LOPEZ, MARK', $this->abcSecond);
        $early->update(['graduation_year' => 2026, 'graduation_date' => '2026-06-01']);
        $review = app(BulkReview::class);
        $review->save([$this->reviewEntry($applied), $this->reviewEntry($early, '2024-07-01', 'Lopez')], $this->admin, 'one.xls');
        [$first, $second] = HgeBulkReviewItem::orderBy('id')->get();

        $this->assertStringContainsString('already filed an application', $review->file($first->id, $applied->id, $this->admin)['error']);
        $this->assertStringContainsString('before the year the applicant graduated (2026)', $review->file($second->id, $early->id, $this->admin)['error']);
        $this->assertSame(['pending', 'pending'], [$first->fresh()->status, $second->fresh()->status]);
    }

    public function test_approving_an_item_approves_the_existing_filing_and_keeps_its_date_applied(): void
    {
        $candidate = $this->graduate('REYES, ANA');
        $review = app(BulkReview::class);
        $review->save([$this->reviewEntry($candidate)], $this->admin, 'one.xls');
        $item = HgeBulkReviewItem::firstOrFail();

        $this->assertStringContainsString('has not filed an application yet', $review->approve($item->id, $candidate->id, $this->admin)['error']);

        HgeApplication::factory()->create(['graduate_id' => $candidate->id, 'application_date' => '2023-02-02']);
        $this->assertTrue($review->approve($item->id, $candidate->id, $this->admin)['ok']);

        $application = $candidate->application()->first();
        $this->assertSame(['2023-02-02', '2024-06-01', $this->admin->id], [$application->application_date->toDateString(), $application->approved_at->toDateString(), $application->approved_by]);
        $this->assertSame('filed', $item->fresh()->status);
    }

    public function test_dismissing_closes_an_item_without_filing_anything(): void
    {
        $candidate = $this->graduate('REYES, ANA');
        $review = app(BulkReview::class);
        $review->save([$this->reviewEntry($candidate)], $this->admin, 'one.xls');
        $item = HgeBulkReviewItem::firstOrFail();

        $this->assertTrue($review->dismiss($item->id, $this->admin)['ok']);
        $this->assertFalse($review->dismiss($item->id, $this->admin)['ok']);
        $this->assertSame(['dismissed', 0], [$item->fresh()->status, HgeApplication::count()]);
    }
}
