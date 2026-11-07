<?php

namespace App\Support\Hge\Bulk;

use App\Models\HgeApplication;
use App\Models\HgeGraduate;
use App\Models\User;
use App\Support\Hge\ApplicationService;
use Illuminate\Support\Facades\DB;

/**
 * Files and approves the applications of a confirmed bulk preview.
 *
 * The file's date (CoEIssueDate) is the APPROVAL date, not just a filing date:
 * a graduate with no application is filed AND approved on that date (there is no
 * earlier filing event to keep); one already filed but not approved keeps its
 * original date applied and is only approved on that date. This is an upsert,
 * never a skip. A graduate deleted since the preview was built is skipped, and a
 * row whose date is in a year before the graduate's graduation year is left out.
 */
class BulkApplier
{
    public function __construct(private readonly BulkReview $review) {}

    /**
     * The caller owns the transaction.
     *
     * @param  list<array{graduate_id: int, date: string}>  $pairs
     * @return array{filed: int, approved: int, skipped: int, invalid_date: int}
     */
    public function insertPairs(array $pairs, ?User $by): array
    {
        $graduates = HgeGraduate::query()->whereIn('id', array_column($pairs, 'graduate_id'))->get()->keyBy('id');
        $applications = HgeApplication::query()->whereIn('graduate_id', $graduates->keys())->get()->keyBy('graduate_id');
        $counts = ['filed' => 0, 'approved' => 0, 'skipped' => 0, 'invalid_date' => 0];

        foreach ($pairs as $pair) {
            $graduate = $graduates->get($pair['graduate_id']);

            if ($graduate === null) {
                $counts['skipped']++;

                continue;
            }

            if (ApplicationService::dateError(ApplicationService::graduationYear($graduate), $pair['date'], 'date') !== null) {
                $counts['invalid_date']++;

                continue;
            }

            if ($existing = $applications->get($graduate->id)) {
                $existing->update(['approved_at' => $pair['date'], 'approved_by' => $by?->id]);
                $counts['approved']++;
            } else {
                $applications->put($graduate->id, HgeApplication::create(['graduate_id' => $graduate->id, 'applied_by' => $by?->id, 'application_date' => $pair['date'], 'approved_at' => $pair['date'], 'approved_by' => $by?->id]));
                $counts['filed']++;
            }
        }

        return $counts;
    }

    /**
     * The confirm step, in ONE transaction: file the confident applications and
     * save the uncertain applicants for review, or neither.
     *
     * @param  list<array{graduate_id: int, date: string}>  $pairs
     * @param  list<array<string, mixed>>  $review
     * @return array{filed: int, approved: int, skipped: int, invalid_date: int, review: array{added: int, updated: int, skipped: int}}
     */
    public function apply(array $pairs, array $review, ?User $by, string $filename): array
    {
        return DB::transaction(fn () => [...$this->insertPairs($pairs, $by), 'review' => $this->review->save($review, $by, $filename)]);
    }
}
