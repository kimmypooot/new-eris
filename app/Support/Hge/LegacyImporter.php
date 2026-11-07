<?php

namespace App\Support\Hge;

use App\Models\User;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * Copies the legacy HGE database (`hge_masterlist`) into the hge_* tables.
 *
 * Idempotent: every row keeps its legacy id and is upserted, so running it
 * again refreshes what changed and adds what is new. The legacy database is
 * only read. Legacy users are not copied: each user column is mapped to the
 * ERIS user with the same username or email, or left empty (and reported)
 * until that person has signed in through IMIS; run the import again then.
 * The legacy activity log goes to `audit_logs` as `hge.<action>`, and API
 * keys in the legacy settings are left out (they belong in the environment).
 */
class LegacyImporter
{
    private const CHUNK = 500;

    /** Legacy setting keys that hold a secret and must not be copied. */
    private const SECRET_SETTING = '/(api_key|secret|token|password)/i';

    private const ACTIVITY_SUBJECT = 'hge_legacy_activity';

    /** @var array<int, int|null> legacy user id => ERIS user id */
    private array $userMap = [];

    /** @var array<int, string> legacy user id => username, for the unmapped ones */
    private array $unmappedUsers = [];

    /** @var list<string> */
    private array $skippedSettings = [];

    /** @var array<string, array{read: int, added: int}> */
    private array $counts = [];

    public function __construct(private readonly Connection $legacy) {}

    /**
     * @return array{counts: array<string, array{read: int, added: int}>, unmapped_users: array<int, string>, skipped_settings: list<string>}
     */
    public function run(bool $dryRun = false): array
    {
        $this->mapUsers();

        DB::beginTransaction();

        try {
            $this->schools();
            $this->uploads();
            $this->graduates();
            $this->applications();
            $this->drafts();
            $this->recycledGraduates();
            $this->recycleItems();
            $this->bulkReviewItems();
            $this->duplicateFindings();
            $this->ocrKeywords();
            $this->settings();
            $this->activity();

            $dryRun ? DB::rollBack() : DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();

            throw $e;
        }

        return ['counts' => $this->counts, 'unmapped_users' => $this->unmappedUsers, 'skipped_settings' => $this->skippedSettings];
    }

    /**
     * Where an uploaded file lives on the hge disk.
     */
    public static function storagePath(string $storedFilename): string
    {
        $folder = preg_match('/\.xlsx?$/i', $storedFilename) ? 'templates' : 'pdfs';

        return "{$folder}/{$storedFilename}";
    }

    private function mapUsers(): void
    {
        foreach ($this->legacy->table('users')->get() as $row) {
            $user = User::query()
                ->whereRaw('LOWER(username) = ?', [mb_strtolower($row->username)])
                ->when($row->email, fn ($query) => $query->orWhereRaw('LOWER(email) = ?', [mb_strtolower($row->email)]))
                ->first();

            $this->userMap[$row->id] = $user?->id;

            if (! $user) {
                $this->unmappedUsers[$row->id] = $row->username;
            }
        }
    }

    private function user(?int $legacyId): ?int
    {
        return $legacyId === null ? null : ($this->userMap[$legacyId] ?? null);
    }

    private function schools(): void
    {
        $this->copy('schools', 'hge_schools', fn ($r) => [
            'id' => $r->id,
            'school_name' => $r->school_name,
            'address' => $r->address,
            'campus' => $r->campus,
            'status' => $r->status,
            'created_at' => $r->created_at,
            'updated_at' => $r->updated_at,
        ]);
    }

    private function uploads(): void
    {
        $this->copy('latin_honor_uploads', 'hge_uploads', fn ($r) => [
            'id' => $r->id,
            'school_id' => $r->school_id,
            'school_year' => $r->school_year,
            'original_filename' => $r->original_filename,
            'stored_filename' => $r->stored_filename,
            'path' => self::storagePath($r->stored_filename),
            'file_size' => $r->file_size,
            'file_hash' => $r->file_hash,
            'uploaded_by' => $this->user($r->uploaded_by),
            'upload_number' => $r->upload_number,
            'extraction_status' => $r->extraction_status,
            'records_extracted' => $r->records_extracted,
            'total_pages' => $r->total_pages,
            'extracted_through_page' => $r->extracted_through_page,
            'created_at' => $r->uploaded_at,
            'updated_at' => $r->updated_at,
        ]);
    }

    private function graduates(): void
    {
        $this->copy('latin_honor_graduates', 'hge_graduates', fn ($r) => [
            'id' => $r->id,
            'upload_id' => $r->upload_id,
            'school_id' => $r->school_id,
            'graduate_name' => $r->graduate_name,
            'course' => $r->course,
            'latin_honor' => $r->latin_honor,
            'graduation_date' => $r->graduation_date,
            'graduation_year' => $r->graduation_year,
            'source' => $r->source,
            'created_at' => $r->created_at,
            'updated_at' => $r->updated_at,
        ]);
    }

    private function applications(): void
    {
        $this->copy('graduate_applications', 'hge_applications', fn ($r) => [
            'id' => $r->id,
            'graduate_id' => $r->graduate_id,
            'applied_by' => $this->user($r->applied_by),
            'application_date' => $r->application_date,
            'approved_at' => $r->approved_at ?? null,
            'approved_by' => $this->user($r->approved_by ?? null),
            'created_at' => $r->created_at,
            'updated_at' => $r->created_at,
        ]);
    }

    private function drafts(): void
    {
        $this->copy('extraction_review_drafts', 'hge_drafts', fn ($r) => [
            'id' => $r->id,
            'upload_id' => $r->upload_id,
            'rows' => $r->rows_json,
            'saved_by' => $this->user($r->saved_by),
            'created_at' => $r->created_at,
            'updated_at' => $r->updated_at,
        ]);
    }

    private function recycledGraduates(): void
    {
        $this->copy('graduate_recycle_bin', 'hge_recycled_graduates', fn ($r) => [
            'id' => $r->id,
            'original_id' => $r->original_id,
            'upload_id' => $r->upload_id,
            'school_id' => $r->school_id,
            'graduate_name' => $r->graduate_name,
            'course' => $r->course,
            'latin_honor' => $r->latin_honor,
            'graduation_date' => $r->graduation_date,
            'graduation_year' => $r->graduation_year,
            'source' => $r->source,
            'original_created_at' => $r->original_created_at,
            'deleted_by' => $this->user($r->deleted_by),
            'deleted_at' => $r->deleted_at,
            'deleted_reason' => $r->deleted_reason,
            'deleted_via' => $r->deleted_via,
        ]);
    }

    private function recycleItems(): void
    {
        $this->copy('recycle_bin_items', 'hge_recycle_items', fn ($r) => [
            'id' => $r->id,
            'item_type' => $r->item_type,
            'original_id' => $r->original_id,
            'label' => $r->label,
            'details' => $r->details,
            'payload' => $r->payload,
            'bin_file' => $r->bin_file,
            'deleted_by' => $this->user($r->deleted_by),
            'deleted_at' => $r->deleted_at,
            'deleted_reason' => $r->deleted_reason,
        ]);
    }

    private function bulkReviewItems(): void
    {
        $this->copy('bulk_hge_review_items', 'hge_bulk_review_items', fn ($r) => [
            'id' => $r->id,
            'person_key' => $r->person_key,
            'last_name' => $r->last_name,
            'first_name' => $r->first_name,
            'mi' => $r->mi,
            'middle_name' => $r->middle_name,
            'ext_name' => $r->ext_name,
            'application_date' => $r->application_date,
            'reason' => $r->reason,
            'candidate_ids' => $r->candidate_ids,
            'source_filename' => $r->source_filename,
            'file_row' => $r->file_row,
            'status' => $r->status,
            'created_by' => $this->user($r->created_by),
            'resolved_by' => $this->user($r->resolved_by),
            'resolved_at' => $r->resolved_at,
            'resolved_graduate_id' => $r->resolved_graduate_id,
            'created_at' => $r->created_at,
            'updated_at' => $r->resolved_at ?? $r->created_at,
        ]);
    }

    private function duplicateFindings(): void
    {
        $this->copy('graduate_duplicate_findings', 'hge_duplicate_findings', fn ($r) => [
            'id' => $r->id,
            'original_graduate_id' => $r->original_graduate_id,
            'upload_id' => $r->upload_id,
            'duplicate_name' => $r->duplicate_name,
            'school' => $r->school,
            'course' => $r->course,
            'latin_honor' => $r->latin_honor,
            'graduation_year' => $r->graduation_year,
            'graduation_date' => $r->graduation_date,
            'source_filename' => $r->source_filename,
            'confirmed_by' => $this->user($r->confirmed_by),
            'found_at' => $r->found_at,
        ]);
    }

    private function ocrKeywords(): void
    {
        $this->copy('ocr_course_keywords', 'hge_ocr_keywords', fn ($r) => [
            'id' => $r->id,
            'keyword' => $r->keyword,
            'created_by' => $this->user($r->created_by),
            'created_at' => $r->created_at,
        ]);
    }

    private function settings(): void
    {
        $this->copy('app_settings', 'hge_settings', function ($r) {
            if (preg_match(self::SECRET_SETTING, $r->setting_key)) {
                $this->skippedSettings[] = $r->setting_key;

                return null;
            }

            return [
                'key' => $r->setting_key,
                'value' => $r->setting_value,
                'updated_by' => $this->user($r->updated_by),
                'updated_at' => $r->updated_at,
            ];
        }, 'setting_key', 'key');
    }

    /**
     * The legacy activity log, appended to `audit_logs` once per legacy row. A row
     * imported before its person had an ERIS account gets the user on a later run.
     */
    private function activity(): void
    {
        $known = DB::table('audit_logs')->where('subject_type', self::ACTIVITY_SUBJECT)->pluck('user_id', 'subject_id');
        $read = $added = 0;

        $this->legacy->table('activity_log')->orderBy('id')->chunk(self::CHUNK, function ($rows) use ($known, &$read, &$added) {
            $batch = [];

            foreach ($rows as $r) {
                $read++;

                if ($known->has($r->id)) {
                    // Imported before this person had an ERIS account: link it now.
                    if ($known[$r->id] === null && ($userId = $this->user($r->user_id)) !== null) {
                        DB::table('audit_logs')->where('subject_type', self::ACTIVITY_SUBJECT)->where('subject_id', $r->id)->update(['user_id' => $userId]);
                    }

                    continue;
                }

                $batch[] = [
                    'user_id' => $this->user($r->user_id),
                    'action' => 'hge.'.$r->action,
                    'subject_type' => self::ACTIVITY_SUBJECT,
                    'subject_id' => $r->id,
                    'before' => null,
                    'after' => json_encode(['details' => $r->details]),
                    'ip' => null,
                    'created_at' => $r->created_at,
                ];
            }

            DB::table('audit_logs')->insert($batch);
            $added += count($batch);
        });

        $this->counts['activity_log → audit_logs'] = ['read' => $read, 'added' => $added];
    }

    /**
     * Upserts one legacy table by id (or `$key`). A mapper returning null skips the row.
     *
     * @param  callable(object): (array<string, mixed>|null)  $map
     */
    private function copy(string $from, string $to, callable $map, string $orderBy = 'id', string $key = 'id'): void
    {
        $before = DB::table($to)->count();
        $read = 0;
        $columns = null;

        $this->legacy->table($from)->orderBy($orderBy)->chunk(self::CHUNK, function ($rows) use ($map, $to, $key, &$read, &$columns) {
            $batch = [];

            foreach ($rows as $row) {
                $read++;

                if ($mapped = $map($row)) {
                    $batch[] = $mapped;
                }
            }

            if ($batch === []) {
                return;
            }

            $columns ??= array_values(array_diff(array_keys($batch[0]), [$key]));
            DB::table($to)->upsert($batch, [$key], $columns);
        });

        $this->counts["{$from} → {$to}"] = ['read' => $read, 'added' => DB::table($to)->count() - $before];
    }
}
