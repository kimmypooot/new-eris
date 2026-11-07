<?php

namespace App\Support\Hge\Bulk;

use App\Models\HgeApplication;
use App\Models\HgeBulkReviewItem;
use App\Models\HgeGraduate;
use App\Models\User;
use App\Support\Hge\ApplicationService;
use Illuminate\Support\Facades\DB;

/**
 * The NEEDS REVIEW list of the bulk filing: applicants the matcher could not
 * place with confidence (loose, ambiguous or conflicting matches). They are
 * saved when a preview is confirmed and wait until an administrator files the
 * application against one of the possible saved records (or approves it, when
 * that record is already filed but not approved), or dismisses the item.
 *
 * One item per person (`person_key`): a person already waiting is refreshed, and
 * one an administrator already filed or dismissed, or whose possible records are
 * all already filed for the file's date, is never raised again.
 */
class BulkReview
{
    public const REASONS = ['loose' => 'Loose match', 'ambiguous' => 'Ambiguous', 'claimed' => 'Conflict'];

    public const HINTS = [
        'loose' => 'The saved record has no middle name to confirm it.',
        'ambiguous' => 'More than one saved record fits this person.',
        'claimed' => 'The same saved record fits more than one person in the file.',
    ];

    /**
     * A person's identity across uploads, built the way the parser merges repeated
     * people, so uploading the same file again never makes a second item.
     *
     * @param  array<string, mixed>  $person
     */
    public static function personKey(array $person): string
    {
        return sha1(implode('|', [BulkParser::fold((string) $person['last']), BulkParser::fold((string) $person['first']), $person['mi'], BulkParser::fold((string) $person['middle']), $person['ext']]));
    }

    /**
     * The application date of each of these saved records that still exists and is
     * filed AND approved; null for one that is not (a filed but unapproved record is
     * not "acted on" for an item that exists to approve it). A deleted record is absent.
     *
     * @param  list<int>  $ids
     * @return array<int, ?string>
     */
    public function appliedDates(array $ids): array
    {
        $dates = [];

        foreach (array_chunk(array_values(array_unique(array_map('intval', $ids))), 1000) as $chunk) {
            $rows = DB::table('hge_graduates as g')->leftJoin('hge_applications as a', 'a.graduate_id', '=', 'g.id')
                ->whereIn('g.id', $chunk)->get(['g.id', 'a.application_date', 'a.approved_at']);

            foreach ($rows as $row) {
                $dates[$row->id] = $row->application_date !== null && $row->approved_at !== null ? substr($row->application_date, 0, 10) : null;
            }
        }

        return $dates;
    }

    /**
     * Nothing is left to decide when ANY possible saved record already has an
     * application filed and approved for the very date the file gives: a person
     * applies once, so a same-named twin or a mistyped second spelling that is
     * still unfiled does not keep the item open. A record filed for a DIFFERENT
     * date is not evidence about this row.
     *
     * @param  list<int>  $candidateIds
     * @param  array<int, ?string>  $appliedDates
     */
    public static function isSettled(array $candidateIds, array $appliedDates, string $date): bool
    {
        return collect($candidateIds)->contains(fn ($id) => ($appliedDates[(int) $id] ?? null) === $date);
    }

    /**
     * Closes the waiting items that are already settled, as dismissed with no one
     * responsible, so the person is not raised again by a later upload.
     */
    public function closeSettled(): int
    {
        $items = HgeBulkReviewItem::query()->where('status', 'pending')->get();
        $dates = $this->appliedDates($items->flatMap(fn (HgeBulkReviewItem $item) => $item->candidate_ids ?? [])->all());
        $settled = $items->filter(fn (HgeBulkReviewItem $item) => self::isSettled($item->candidate_ids ?? [], $dates, $item->application_date->toDateString()));

        return $settled->isEmpty() ? 0 : HgeBulkReviewItem::query()->whereIn('id', $settled->pluck('id'))->update(['status' => 'dismissed', 'resolved_at' => now()]);
    }

    /**
     * What saving each entry would do: 'resolved' (an administrator already filed or dismissed this
     * person), 'settled' (nothing left to decide) or 'open' (still needs an administrator). The preview
     * counts only 'open' as needing review, so what it promises is what saving then does.
     *
     * @param  list<array<string, mixed>>  $review
     * @return array<int, 'open'|'settled'|'resolved'>
     */
    public function classify(array $review): array
    {
        $keys = array_map(fn (array $item) => self::personKey($item['person']), $review);
        $statuses = HgeBulkReviewItem::query()->whereIn('person_key', array_unique($keys))->pluck('status', 'person_key');
        $dates = $this->appliedDates(collect($review)->flatMap(fn (array $item) => $item['candidate_ids'])->all());

        return collect($review)->map(fn (array $item, int $i) => match (true) {
            isset($statuses[$keys[$i]]) && $statuses[$keys[$i]] !== 'pending' => 'resolved',
            self::isSettled($item['candidate_ids'], $dates, $item['person']['date']) => 'settled',
            default => 'open',
        })->all();
    }

    /**
     * Saves the open entries of a confirmed preview.
     *
     * @param  list<array<string, mixed>>  $review
     * @return array{added: int, updated: int, skipped: int}
     */
    public function save(array $review, ?User $by, string $filename): array
    {
        $verdicts = $this->classify($review);
        $counts = ['added' => 0, 'updated' => 0, 'skipped' => 0];

        foreach ($review as $i => $item) {
            if ($verdicts[$i] !== 'open') {
                $counts['skipped']++;

                continue;
            }

            $person = $item['person'];
            $existing = HgeBulkReviewItem::where('person_key', self::personKey($person))->first();
            $fields = [
                'reason' => $item['status'],
                'candidate_ids' => array_values(array_map('intval', $item['candidate_ids'])),
                'source_filename' => mb_substr($filename, 0, 100),
                'file_row' => (int) $person['row'],
            ];

            if ($existing === null) {
                HgeBulkReviewItem::create([...$fields, 'person_key' => self::personKey($person), 'last_name' => mb_substr($person['last'], 0, 120), 'first_name' => mb_substr($person['first'], 0, 120), 'mi' => $person['mi'], 'middle_name' => mb_substr($person['middle'], 0, 120), 'ext_name' => mb_substr($person['ext'], 0, 20), 'application_date' => $person['date'], 'created_by' => $by?->id]);
                $counts['added']++;
            } else {
                // The earlier date is kept.
                $existing->update([...$fields, 'application_date' => min($existing->application_date->toDateString(), $person['date'])]);
                $counts['updated']++;
            }
        }

        return $counts;
    }

    public function pendingCount(): int
    {
        return HgeBulkReviewItem::query()->where('status', 'pending')->count();
    }

    /**
     * One page of the items still waiting, oldest first, each with its possible saved
     * records as they are RIGHT NOW (a deleted record is dropped; one filed since is flagged).
     *
     * @return array{total: int, items: list<array<string, mixed>>}
     */
    public function pending(int $limit = 100, int $offset = 0): array
    {
        $this->closeSettled();

        $items = HgeBulkReviewItem::query()->where('status', 'pending')->orderBy('id')->offset(max(0, $offset))->limit(max(1, min(500, $limit)))->get();
        $graduates = HgeGraduate::query()->with(['school', 'application'])->whereIn('id', $items->flatMap(fn (HgeBulkReviewItem $item) => $item->candidate_ids ?? [])->unique()->all())->get()->keyBy('id');

        return [
            'total' => $this->pendingCount(),
            'items' => $items->map(fn (HgeBulkReviewItem $item) => [
                'id' => $item->id,
                'name' => $item->displayName(),
                'date' => $item->application_date->toDateString(),
                'reason' => $item->reason,
                'reason_label' => self::REASONS[$item->reason] ?? ucfirst($item->reason),
                'reason_hint' => self::HINTS[$item->reason] ?? '',
                'source_filename' => $item->source_filename,
                'file_row' => $item->file_row,
                'candidates' => collect($item->candidate_ids ?? [])->map(fn ($id) => $graduates->get($id))->filter()->map(fn (HgeGraduate $graduate) => [
                    'id' => $graduate->id,
                    'name' => $graduate->graduate_name,
                    'school' => trim(($graduate->school?->school_name ?? '').'-'.($graduate->school?->campus ?? ''), '-'),
                    'year' => (string) $graduate->graduation_year,
                    'course' => $graduate->course,
                    'honor' => $graduate->latin_honor->value,
                    'applied_on' => $graduate->application?->application_date->toDateString(),
                    'approved' => $graduate->application?->isApproved() ?? false,
                ])->values()->all(),
            ])->all(),
        ];
    }

    /**
     * Files the item's application (the file's date as both date applied and approved) against
     * the chosen saved record, which must be one of the item's possible matches, and closes it.
     *
     * @return array{ok: true, graduate_name: string, date: string, person: string}|array{ok: false, error: string}
     */
    public function file(int $itemId, int $graduateId, ?User $by): array
    {
        return DB::transaction(function () use ($itemId, $graduateId, $by) {
            $item = HgeBulkReviewItem::query()->lockForUpdate()->find($itemId);

            if ($item === null || $item->status !== 'pending') {
                return ['ok' => false, 'error' => 'This item was already resolved.'];
            }

            if (! in_array($graduateId, $item->candidate_ids ?? [], true)) {
                return ['ok' => false, 'error' => 'That record is not one of the possible matches for this applicant.'];
            }

            $graduate = HgeGraduate::query()->with('application')->find($graduateId);

            if ($graduate === null) {
                return ['ok' => false, 'error' => 'That graduate record no longer exists.'];
            }

            $date = $item->application_date->toDateString();

            if ($error = ApplicationService::dateError(ApplicationService::graduationYear($graduate), $date, 'date')) {
                return ['ok' => false, 'error' => $error];
            }

            if ($graduate->application !== null) {
                return ['ok' => false, 'error' => 'This graduate has already filed an application. Dismiss this item instead.'];
            }

            HgeApplication::create(['graduate_id' => $graduate->id, 'applied_by' => $by?->id, 'application_date' => $date, 'approved_at' => $date, 'approved_by' => $by?->id]);
            $this->close($item, 'filed', $by, $graduate->id);

            return ['ok' => true, 'graduate_name' => $graduate->graduate_name, 'date' => $date, 'person' => $item->displayName()];
        });
    }

    /**
     * For a candidate already filed but not approved: approves its existing application with the
     * item's date and closes the item. The original date applied is left alone.
     *
     * @return array{ok: true, graduate_name: string, date: string, person: string}|array{ok: false, error: string}
     */
    public function approve(int $itemId, int $graduateId, ?User $by): array
    {
        return DB::transaction(function () use ($itemId, $graduateId, $by) {
            $item = HgeBulkReviewItem::query()->lockForUpdate()->find($itemId);

            if ($item === null || $item->status !== 'pending') {
                return ['ok' => false, 'error' => 'This item was already resolved.'];
            }

            if (! in_array($graduateId, $item->candidate_ids ?? [], true)) {
                return ['ok' => false, 'error' => 'That record is not one of the possible matches for this applicant.'];
            }

            $graduate = HgeGraduate::query()->with('application')->find($graduateId);

            if ($graduate === null) {
                return ['ok' => false, 'error' => 'That graduate record no longer exists.'];
            }

            if ($graduate->application === null) {
                return ['ok' => false, 'error' => 'This graduate has not filed an application yet. File it instead.'];
            }

            if ($graduate->application->isApproved()) {
                return ['ok' => false, 'error' => 'This application is already approved. Dismiss this item instead.'];
            }

            $date = $item->application_date->toDateString();

            if ($error = ApplicationService::dateError(ApplicationService::graduationYear($graduate), $date, 'date')) {
                return ['ok' => false, 'error' => $error];
            }

            $graduate->application->update(['approved_at' => $date, 'approved_by' => $by?->id]);
            $this->close($item, 'filed', $by, $graduate->id);

            return ['ok' => true, 'graduate_name' => $graduate->graduate_name, 'date' => $date, 'person' => $item->displayName()];
        });
    }

    /**
     * Closes the item without filing anything ("none of these is the same person").
     *
     * @return array{ok: bool, error?: string}
     */
    public function dismiss(int $itemId, ?User $by): array
    {
        $item = HgeBulkReviewItem::query()->where('status', 'pending')->find($itemId);

        if ($item === null) {
            return ['ok' => false, 'error' => 'This item was already resolved.'];
        }

        $this->close($item, 'dismissed', $by, null);

        return ['ok' => true];
    }

    private function close(HgeBulkReviewItem $item, string $status, ?User $by, ?int $graduateId): void
    {
        $item->update(['status' => $status, 'resolved_by' => $by?->id, 'resolved_at' => now(), 'resolved_graduate_id' => $graduateId]);
    }
}
