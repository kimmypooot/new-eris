<?php

namespace App\Support\Hge;

use App\Models\HgeDraft;
use App\Models\HgeGraduate;
use App\Models\HgeOcrKeyword;
use App\Models\HgeRecycledGraduate;
use App\Models\HgeRecycleItem;
use App\Models\HgeSchool;
use App\Models\HgeUpload;
use App\Models\User;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * The recycle bin: everything removed from HGE waits here, and a removal can be
 * undone. Restoring puts the rows back under their ORIGINAL ids (so references
 * still line up) and refuses, with a readable reason, when that would clash with
 * what exists now. Only "delete permanently" removes an item for good, with its
 * file. Graduate records have their own table; uploads, schools and OCR keywords
 * are snapshots in the other.
 *
 * An item is addressed by a token: `record:12` or `item:5`.
 *
 * Snapshots imported from the old system have the old column names (`file_path`,
 * `uploaded_at`, `rows_json`); both shapes are restorable.
 */
class RecycleBinService
{
    public const TYPES = ['record' => 'Record', 'upload' => 'Upload', 'school' => 'School', 'ocr_keyword' => 'Keyword', 'user' => 'User'];

    public const VIA = ['manual', 'duplicate_cleanup', 'review_edit'];

    /**
     * Records and other items together, newest removal first.
     *
     * @param  array{name?: string, type?: string, via?: string}  $filters
     */
    public function list(array $filters, int $perPage = 25): LengthAwarePaginator
    {
        $name = trim((string) ($filters['name'] ?? ''));
        $type = (string) ($filters['type'] ?? '');
        $via = (string) ($filters['via'] ?? '');
        $like = '%'.addcslashes($name, '\\%_').'%';

        $records = DB::table('hge_recycled_graduates as b')
            ->leftJoin('hge_schools as s', 's.id', '=', 'b.school_id')
            ->leftJoin('users as u', 'u.id', '=', 'b.deleted_by')
            ->selectRaw("'record' as kind, b.id as bin_id, b.graduate_name as title, b.course as course, b.latin_honor as latin_honor, b.graduation_year as graduation_year, s.school_name as school_name, s.campus as campus, '' as details, b.deleted_at as deleted_at, u.name as deleted_by_name, b.deleted_reason as deleted_reason, b.deleted_via as via")
            ->when($name !== '', fn ($q) => $q->where('b.graduate_name', 'like', $like))
            ->when(in_array($via, self::VIA, true), fn ($q) => $q->where('b.deleted_via', $via));

        $items = DB::table('hge_recycle_items as i')
            ->leftJoin('users as u', 'u.id', '=', 'i.deleted_by')
            ->selectRaw("i.item_type as kind, i.id as bin_id, i.label as title, '' as course, '' as latin_honor, NULL as graduation_year, NULL as school_name, NULL as campus, i.details as details, i.deleted_at as deleted_at, u.name as deleted_by_name, i.deleted_reason as deleted_reason, 'manual' as via")
            ->when($name !== '', fn ($q) => $q->where('i.label', 'like', $like))
            ->when($type !== '' && $type !== 'record', fn ($q) => $q->where('i.item_type', $type));

        // The "removed via" filter belongs to records only; other items have no such thing.
        $includeRecords = $type === '' || $type === 'record';
        $includeItems = $type !== 'record' && $via === '';

        $query = match (true) {
            $includeRecords && $includeItems => $records->unionAll($items),
            $includeRecords => $records,
            $includeItems => $items,
            default => $records->whereRaw('1 = 0'),
        };

        return DB::query()->fromSub($query, 't')
            ->orderByDesc('t.deleted_at')->orderBy('t.kind')->orderByDesc('t.bin_id')
            ->paginate($perPage)
            ->through(fn (object $row) => [
                'token' => ($row->kind === 'record' ? 'record' : 'item').":{$row->bin_id}",
                'kind' => $row->kind,
                'type' => self::TYPES[$row->kind] ?? $row->kind,
                'title' => $row->title,
                'course' => $row->course,
                'latin_honor' => $row->latin_honor,
                'graduation_year' => $row->graduation_year,
                'school' => $row->school_name === null ? null : trim($row->school_name.'-'.trim((string) $row->campus), '-'),
                'details' => $row->details,
                'deleted_at' => $row->deleted_at,
                'deleted_by' => $row->deleted_by_name,
                'deleted_reason' => $row->deleted_reason,
                'via' => $row->kind === 'record' ? $row->via : null,
            ]);
    }

    /**
     * @return array{ok: true, label: string}|array{ok: false, error: string}
     */
    public function restore(string $token, ?User $by): array
    {
        [$kind, $id] = $this->parse($token);

        if ($kind === 'record') {
            return $this->restoreRecord($id);
        }

        $item = $kind === 'item' ? HgeRecycleItem::find($id) : null;

        if ($item === null) {
            return ['ok' => false, 'error' => 'Recycle bin item not found.'];
        }

        $payload = is_array($item->payload) ? $item->payload : [];

        return match ($item->item_type) {
            'upload' => $this->restoreUpload($item, $payload),
            'school' => $this->restoreSchool($item, $payload),
            'ocr_keyword' => $this->restoreKeyword($item, $payload, $by),
            default => ['ok' => false, 'error' => 'This kind of item cannot be restored here (staff accounts are managed in IMIS).'],
        };
    }

    /**
     * Deletes one item for good, with its binned file. Null if it does not exist.
     */
    public function purge(string $token): ?string
    {
        [$kind, $id] = $this->parse($token);

        if ($kind === 'record') {
            $bin = HgeRecycledGraduate::find($id);
            $bin?->delete();

            return $bin?->graduate_name;
        }

        $item = $kind === 'item' ? HgeRecycleItem::find($id) : null;

        if ($item === null) {
            return null;
        }

        if ($item->bin_file !== null) {
            Storage::disk('hge')->delete("recycle_bin/{$item->bin_file}");
        }

        $item->delete();

        return (self::TYPES[$item->item_type] ?? $item->item_type).' '.$item->label;
    }

    /**
     * @return array{ok: true, label: string}|array{ok: false, error: string}
     */
    private function restoreRecord(int $id): array
    {
        $bin = HgeRecycledGraduate::find($id);

        if ($bin === null) {
            return ['ok' => false, 'error' => 'Recycle bin item not found.'];
        }

        if (HgeGraduate::whereKey($bin->original_id)->exists()) {
            return ['ok' => false, 'error' => 'A record with this id already exists, so this item cannot be restored.'];
        }

        if (! HgeUpload::whereKey($bin->upload_id)->exists() || ! HgeSchool::whereKey($bin->school_id)->exists()) {
            return ['ok' => false, 'error' => 'The original upload or school no longer exists, so this record cannot be restored.'];
        }

        DB::transaction(function () use ($bin) {
            (new HgeGraduate)->forceFill([
                'id' => $bin->original_id,
                'upload_id' => $bin->upload_id,
                'school_id' => $bin->school_id,
                'graduate_name' => $bin->graduate_name,
                'course' => $bin->course,
                'latin_honor' => $bin->latin_honor,
                'graduation_date' => $bin->graduation_date,
                'graduation_year' => $bin->graduation_year,
                'source' => $bin->source,
                'created_at' => $bin->original_created_at ?? now(),
            ])->save();

            HgeUpload::whereKey($bin->upload_id)->increment('records_extracted');
            $bin->delete();
        });

        return ['ok' => true, 'label' => $bin->graduate_name];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{ok: true, label: string}|array{ok: false, error: string}
     */
    private function restoreUpload(HgeRecycleItem $item, array $payload): array
    {
        $u = $payload['upload'] ?? [];
        $path = $u['path'] ?? LegacyImporter::storagePath((string) ($u['stored_filename'] ?? ''));

        if (HgeUpload::whereKey($item->original_id)->exists()) {
            return ['ok' => false, 'error' => 'An upload with this id already exists, so this item cannot be restored.'];
        }

        if (! HgeSchool::whereKey($u['school_id'] ?? 0)->exists()) {
            return ['ok' => false, 'error' => "The upload's school no longer exists, so it cannot be restored."];
        }

        if (HgeUpload::where('school_id', $u['school_id'])->where('school_year', $u['school_year'])->where('upload_number', $u['upload_number'])->exists()) {
            return ['ok' => false, 'error' => 'Another upload now uses this school, year and upload number, so this one cannot be restored.'];
        }

        $disk = Storage::disk('hge');
        $movedBack = false;

        if ($item->bin_file !== null) {
            if (! $disk->exists("recycle_bin/{$item->bin_file}") || $disk->exists($path)) {
                return ['ok' => false, 'error' => 'The uploaded file could not be put back (it is missing, or a file already exists at its old location).'];
            }

            $disk->move("recycle_bin/{$item->bin_file}", $path);
            $movedBack = true;
        }

        try {
            DB::transaction(function () use ($item, $u, $path, $payload) {
                $upload = (new HgeUpload)->forceFill([
                    'id' => $item->original_id,
                    'school_id' => $u['school_id'],
                    'school_year' => $u['school_year'],
                    'original_filename' => $u['original_filename'],
                    'stored_filename' => $u['stored_filename'],
                    'path' => $path,
                    'file_size' => $u['file_size'],
                    'file_hash' => $u['file_hash'],
                    'uploaded_by' => User::whereKey($u['uploaded_by'] ?? 0)->exists() ? $u['uploaded_by'] : null,
                    'upload_number' => $u['upload_number'],
                    'extraction_status' => $u['extraction_status'],
                    'records_extracted' => $u['records_extracted'],
                    'total_pages' => $u['total_pages'] ?? null,
                    'extracted_through_page' => $u['extracted_through_page'] ?? 0,
                    'created_at' => $u['created_at'] ?? $u['uploaded_at'] ?? now(),
                    'updated_at' => $u['updated_at'] ?? now(),
                ]);
                $upload->save();

                if (! empty($payload['draft'])) {
                    $draft = $payload['draft'];
                    $rows = $draft['rows'] ?? $draft['rows_json'] ?? [];
                    $removals = $draft['removals'] ?? [];

                    HgeDraft::create([
                        'upload_id' => $upload->id,
                        'rows' => is_string($rows) ? (json_decode($rows, true) ?: []) : $rows,
                        'removals' => is_string($removals) ? (json_decode($removals, true) ?: null) : $removals,
                        'saved_by' => User::whereKey($draft['saved_by'] ?? 0)->exists() ? $draft['saved_by'] : null,
                    ]);
                }

                $item->delete();
            });
        } catch (\Throwable $e) {
            $movedBack && $disk->move($path, "recycle_bin/{$item->bin_file}");
            report($e);

            return ['ok' => false, 'error' => 'The item could not be restored. Please try again.'];
        }

        return ['ok' => true, 'label' => $item->label];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{ok: true, label: string}|array{ok: false, error: string}
     */
    private function restoreSchool(HgeRecycleItem $item, array $payload): array
    {
        $school = $payload['school'] ?? [];

        if (HgeSchool::whereKey($item->original_id)->orWhere(fn ($q) => $q->where('school_name', $school['school_name'] ?? '')->where('campus', $school['campus'] ?? ''))->exists()) {
            return ['ok' => false, 'error' => 'A school with this id, or this name and campus, already exists, so this one cannot be restored.'];
        }

        DB::transaction(function () use ($item, $school) {
            (new HgeSchool)->forceFill([
                'id' => $item->original_id,
                'school_name' => $school['school_name'],
                'address' => $school['address'] ?? '',
                'campus' => $school['campus'] ?? '',
                'status' => $school['status'] ?? 'active',
                'created_at' => $school['created_at'] ?? now(),
                'updated_at' => $school['updated_at'] ?? now(),
            ])->save();
            $item->delete();
        });

        return ['ok' => true, 'label' => $item->label];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{ok: true, label: string}|array{ok: false, error: string}
     */
    private function restoreKeyword(HgeRecycleItem $item, array $payload, ?User $by): array
    {
        $keyword = $payload['keyword'] ?? [];

        if (HgeOcrKeyword::whereKey($item->original_id)->orWhere('keyword', $keyword['keyword'] ?? '')->exists()) {
            return ['ok' => false, 'error' => 'This keyword already exists, so it cannot be restored.'];
        }

        DB::transaction(function () use ($item, $keyword, $by) {
            (new HgeOcrKeyword)->forceFill([
                'id' => $item->original_id,
                'keyword' => $keyword['keyword'],
                'created_by' => User::whereKey($keyword['created_by'] ?? 0)->exists() ? $keyword['created_by'] : $by?->id,
                'created_at' => $keyword['created_at'] ?? now(),
            ])->save();
            $item->delete();
        });

        return ['ok' => true, 'label' => $item->label];
    }

    /**
     * @return array{0: 'record'|'item'|null, 1: int}
     */
    private function parse(string $token): array
    {
        return preg_match('/^(record|item):(\d+)$/', $token, $m) === 1 ? [$m[1], (int) $m[2]] : [null, 0];
    }
}
