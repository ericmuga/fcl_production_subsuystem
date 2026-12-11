<?php

namespace App\Services\Combined;

use Illuminate\Support\Facades\DB;

class OrderLinks
{
    public static function find(string $stage, string $kind, int $id): ?object
    {
        return DB::table('station_order_links')->where('stage', $stage)->where('source_kind', $kind)->where('source_id', $id)->first();
    }

    /** Call under the source order's transaction lock. The unique index also guards concurrent requests. */
    public static function create(string $stage, string $kind, int $id, string $group, array $refs, ?int $user): void
    {
        abort_if(self::find($stage, $kind, $id), 409, 'This order is already linked. Open its existing forward order from the linked list.');
        DB::table('station_order_links')->insert(['stage' => $stage, 'source_kind' => $kind, 'source_id' => $id,
            'forward_group' => $group, 'forward_refs' => json_encode($refs), 'linked_by' => $user, 'linked_at' => now()]);
    }
}
