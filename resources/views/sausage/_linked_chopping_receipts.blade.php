@component('combined._stats_accordion', ['statsId' => 'linked-chopping-orders', 'statsTitle' => 'Linked / received chopping orders ('.$linkedChopping->count().')', 'expanded' => (bool) request('linked_run')])
<div class="table-responsive"><table class="table table-sm"><thead><tr><th>Plan / workdate</th><th>Chopping order / run</th><th>Received kg</th><th>Forward stuffing order / batch IDs</th><th>Forward order</th></tr></thead><tbody>
@forelse($linkedChopping as $s)<tr><td>{{ $s->plan_no }}<br>{{ substr($s->workdate, 0, 10) }}</td><td>CHOP-{{ $s->upstream_order_id }} / {{ $s->chopping_id }}</td><td>{{ number_format($s->received_kg, 3) }}</td>
<td>@foreach($s->forward_targets as $target)<div>{{ $target->kind === 'local' ? 'UP' : 'Combined #' }}{{ $target->id }} — {{ $target->batch_no }}</div>@endforeach</td>
<td><a href="{{ route('sausage_idt', array_filter(['plan' => $s->plan_no, 'incoming' => $s->forward_keys, 'packing_group' => $s->packing_group])) }}">{{ $s->packing_group ?: 'Open stuffing order in Issue IDT / Despatch' }}</a><br><small>{{ $s->linked_at }}</small></td></tr>
@empty<tr><td colspan="5">No linked chopping orders for this workdate.</td></tr>@endforelse
</tbody></table></div>
@endcomponent
