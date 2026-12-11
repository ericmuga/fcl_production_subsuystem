<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('station_order_links', function (Blueprint $t) {
            $t->id();
            $t->string('stage', 32);
            $t->string('source_kind', 12);
            $t->unsignedBigInteger('source_id');
            $t->string('forward_group', 64)->index();
            $t->text('forward_refs');
            $t->unsignedBigInteger('linked_by')->nullable();
            $t->timestamp('linked_at');
            $t->timestamp('completed_at')->nullable();
            $t->unique(['stage', 'source_kind', 'source_id'], 'station_order_link_source_unique');
        });
        Schema::table('packing_plan_transfers', fn(Blueprint $t) => $t->string('link_group', 64)->nullable()->index());

        // Preserve historical captures; register their links without deleting or changing their quantities.
        foreach (DB::table('chopping_stuffing_receipts')->orderBy('id')->get()->groupBy('chopping_row_id') as $run => $receipts) {
            $group = 'STF-RUN-'.$run;
            $refs = $receipts->map(fn($r) => $r->target_kind.':'.$r->target_id)->unique()->values()->all();
            $this->link('chopping_to_stuffing', 'run', $run, $group, $refs, $receipts->first()->created_at);
            $orderId = DB::table('choppings')->where('id', $run)->value('upstream_order_id');
            if ($orderId) { $this->link('chopping_to_stuffing', 'local', $orderId, $group, $refs, $receipts->first()->created_at); }
            foreach ($receipts as $r) {
                $this->link('stuffing_receipt', $r->target_kind, $r->target_id, $group, [(int) $run], $r->created_at);
            }
        }
        foreach (DB::table('upstream_orders')->where('process', 'Chopping')->orderBy('id')->get() as $o) {
            foreach (json_decode($o->source_ids ?? '[]', true) as $parent) {
                $this->link('chopping_requirement', 'local', $parent, 'CHOP-'.$o->id, [(int) $o->id], $o->created_at);
            }
        }
        foreach (DB::table('packing_plan_transfers')->orderBy('id')->get()->groupBy(fn($r) => $r->incoming_kind.':'.$r->incoming_id) as $rows) {
            $first = $rows->first();
            $group = 'PK-IDT-'.$first->transfer_id;
            $table = $first->incoming_kind === 'local' ? 'upstream_orders' : 'combined_orders';
            $status = DB::table($table)->where('id', $first->incoming_id)->value('status');
            $completed = in_array($status, ['completed', 'closed', 'cancelled']) ? ($rows->last()->updated_at ?: now()) : null;
            $this->link('stuffing_to_packing', $first->incoming_kind, $first->incoming_id, $group,
                $rows->pluck('transfer_id')->unique()->values()->all(), $first->created_at, $completed);
            DB::table('packing_plan_transfers')->whereIn('id', $rows->pluck('id'))->update(['link_group' => $group]);
        }
        foreach (DB::table('combined_order_weighings')->where('role', 'output')->orderBy('id')->get()->groupBy('order_id') as $id => $rows) {
            if (!$rows->first()->idt_transfer_id) { continue; }
            $status = DB::table('combined_orders')->where('id', $id)->value('status');
            $this->link('stuffing_to_packing', 'combined', $id, 'PK-IDT-'.$rows->first()->idt_transfer_id,
                $rows->pluck('idt_transfer_id')->filter()->unique()->values()->all(), $rows->first()->created_at,
                in_array($status, ['closed', 'cancelled']) ? ($rows->last()->created_at ?: now()) : null);
        }
    }

    private function link(string $stage, string $kind, int $id, string $group, array $refs, $at, $completed = null): void
    {
        if (DB::table('station_order_links')->where('stage', $stage)->where('source_kind', $kind)->where('source_id', $id)->exists()) { return; }
        DB::table('station_order_links')->insert(['stage' => $stage, 'source_kind' => $kind, 'source_id' => $id,
            'forward_group' => $group, 'forward_refs' => json_encode($refs), 'linked_at' => $at ?: now(), 'completed_at' => $completed]);
    }

    public function down(): void
    {
        Schema::table('packing_plan_transfers', fn(Blueprint $t) => $t->dropIndex(['link_group']));
        Schema::table('packing_plan_transfers', fn(Blueprint $t) => $t->dropColumn('link_group'));
        Schema::dropIfExists('station_order_links');
    }
};
