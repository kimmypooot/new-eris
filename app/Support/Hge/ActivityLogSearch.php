<?php

namespace App\Support\Hge;

use App\Models\AuditLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;

/**
 * The HGE part of the audit log: who did what, newest first. Entries carried
 * over from the old system's activity log read the same as new ones.
 */
class ActivityLogSearch
{
    /**
     * @param  array{user_id?: int|null, action?: string|null, date_from?: string|null, date_to?: string|null}  $filters
     */
    public function __construct(private readonly array $filters = []) {}

    public function paginate(int $perPage = 25): LengthAwarePaginator
    {
        $f = $this->filters;

        return $this->base()
            ->with('user:id,name,username')
            ->when(! empty($f['user_id']), fn (Builder $q) => $q->where('user_id', $f['user_id']))
            ->when(! empty($f['action']), fn (Builder $q) => $q->where('action', $f['action']))
            ->when(! empty($f['date_from']), fn (Builder $q) => $q->where('created_at', '>=', $f['date_from'].' 00:00:00'))
            ->when(! empty($f['date_to']), fn (Builder $q) => $q->where('created_at', '<=', $f['date_to'].' 23:59:59'))
            ->latest('created_at')->latest('id')
            ->paginate($perPage)
            ->through(fn (AuditLog $log) => [
                'id' => $log->id,
                'created_at' => $log->created_at?->toDateTimeString(),
                'user' => $log->user?->name,
                'action' => $log->action,
                'label' => self::label($log->action),
                'details' => self::details($log),
            ]);
    }

    /**
     * Every action that appears, for the filter.
     *
     * @return list<array{value: string, label: string}>
     */
    public function actions(): array
    {
        return $this->base()->distinct()->orderBy('action')->pluck('action')
            ->map(fn (string $action) => ['value' => $action, 'label' => self::label($action)])->all();
    }

    /**
     * The people who appear in the log.
     *
     * @return list<array{value: int, label: string}>
     */
    public function users(): array
    {
        return $this->base()->whereNotNull('user_id')->with('user:id,name')->get(['user_id'])->pluck('user')->filter()->unique('id')->sortBy('name')
            ->map(fn ($user) => ['value' => $user->id, 'label' => $user->name])->values()->all();
    }

    public static function label(string $action): string
    {
        return Str::of($action)->after('hge.')->replace(['.', '_'], ' ')->ucfirst()->toString();
    }

    /**
     * One readable line for an entry: what the old system wrote, or the facts recorded now.
     */
    public static function details(AuditLog $log): string
    {
        $facts = array_filter([...(array) $log->before, ...(array) $log->after], fn ($value) => $value !== null && $value !== '' && $value !== []);

        if (isset($facts['details'])) {
            return (string) $facts['details'];
        }

        // 297 plus the ellipsis keeps a line within 300 characters.
        return Str::limit(collect($facts)->map(fn ($value, $key) => str_replace('_', ' ', (string) $key).': '.(is_scalar($value) ? $value : json_encode($value)))->implode('; '), 297);
    }

    private function base(): Builder
    {
        return AuditLog::query()->where('action', 'like', 'hge.%');
    }
}
