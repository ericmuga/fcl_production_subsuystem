@component('combined._stats_accordion', ['statsId' => 'linked-packing-orders', 'statsTitle' => 'Linked stuffing orders / forward packing transfers', 'expanded' => (bool) request('linked_group')])
<div class="table-responsive"><table class="table table-sm"><thead><tr><th>Plan / workdate</th><th>Stuffing order / batch IDs</th><th>Forward reference</th><th>Transfers</th><th>Status</th><th></th></tr></thead><tbody>
@forelse($packingLinked as $context)
@foreach($context['incoming']->where('linked', true)->groupBy('forward_group') as $group => $orders)
@php
    $closed = $orders->every(fn($o) => $o->link_completed || in_array($o->status, ['completed', 'cancelled']));
    $refs = $orders->flatMap(fn($o) => $o->forward_refs)->unique()->values();
    $keys = ($closed ? $orders : $orders->reject(fn($o) => $o->link_completed))->pluck('key')->all();
@endphp
<tr><td>{{ $context['plan']->plan_no }}<br>{{ substr($context['plan']->plan_date, 0, 10) }}</td>
<td>@foreach($orders as $o)<div>{{ $o->kind === 'local' ? 'UP' : 'Combined #' }}{{ $o->id }} — {{ $o->batch_no }}</div>@endforeach</td>
<td>{{ $group ?: 'Previously linked' }}</td><td>{{ $refs->map(fn($id) => 'IDT '.$id)->implode(', ') }}</td><td>{{ $closed ? 'Completed / read only' : 'Linked — packing in progress' }}</td>
<td><a href="{{ route('sausage_idt', array_filter(['plan' => $context['plan']->plan_no, 'incoming' => $keys, 'packing_group' => $group])) }}">{{ $closed ? 'View forward order' : 'Continue existing packing order' }}</a></td></tr>
@endforeach
@empty<tr><td colspan="6">No linked stuffing orders for this workdate.</td></tr>@endforelse
</tbody></table></div>
@endcomponent
