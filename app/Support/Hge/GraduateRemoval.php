<?php

namespace App\Support\Hge;

use App\Models\HgeGraduate;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Takes one saved graduate out of the database: into the recycle bin, with the
 * reason, in one transaction with the delete. A graduate with a filed
 * application cannot be removed.
 */
class GraduateRemoval
{
    /**
     * @param  string  $via  manual, duplicate_cleanup or review_edit
     * @return array{ok: true}|array{ok: false, error: string}
     */
    public function remove(HgeGraduate $graduate, ?User $by, string $reason, string $via = 'manual'): array
    {
        if ($graduate->application()->exists()) {
            return ['ok' => false, 'error' => 'This graduate has a filed application and cannot be removed.'];
        }

        DB::transaction(function () use ($graduate, $by, $reason, $via) {
            RecycleBin::archiveGraduate($graduate, $by, $reason, $via);
            $graduate->upload()->where('records_extracted', '>', 0)->decrement('records_extracted');
            $graduate->delete();
        });

        return ['ok' => true];
    }
}
