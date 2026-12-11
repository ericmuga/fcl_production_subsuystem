<div class="card"><div class="card-body">
<h4>Unlinked completed chopping orders — available for stuffing receipt</h4>
<p>Receive and link an order once. Select all stuffing batch IDs covered by the receipt; it then moves to the linked list.</p>
<form method="get" class="form-inline mb-2"><label class="mr-2">Plan workdate</label><input class="form-control mr-2" type="date" name="workdate" value="{{ $workdate }}"><button class="btn btn-primary">Show day</button><a class="btn btn-link" href="{{ route('stuffing_weights') }}">All ready workdates</a></form>
<div class="table-responsive"><table class="table table-sm"><thead><tr><th>Plan / workdate</th><th>Completed run / mass</th><th>Stuffing batch IDs</th><th>Planned kg</th><th>Produced kg</th><th>Available kg</th><th></th></tr></thead><tbody>
@forelse($choppingSources as $s)<tr><td>{{ $s->plan_no }}<br>{{ substr($s->workdate, 0, 10) }} @if(substr($s->workdate, 0, 10) !== today()->toDateString())<span class="badge badge-warning">{{ substr($s->workdate, 0, 10) > today()->toDateString() ? 'Postdated' : 'Backdated' }}</span>@endif</td>
<td>{{ $s->chopping_id }}<br>{{ $s->item_no }}</td><td>{{ $s->targets->pluck('batch_no')->implode(', ') }}</td><td>{{ number_format($s->planned_kg, 3) }}</td><td>{{ number_format($s->output_kg, 3) }}</td><td>{{ number_format($s->available_kg, 3) }}</td>
<td>@if($s->targets->contains(fn($o) => in_array($o->status, ['planned', 'in_progress'])))<a class="btn btn-primary btn-sm" href="{{ route('stuffing_weights', ['workdate' => substr($s->workdate, 0, 10), 'chopping_run' => $s->run_row_id]) }}">Receive in stuffing</a>@else Stuffing batches completed @endif</td></tr>
@empty<tr><td colspan="7">No unreceived completed chopping output for this selection.</td></tr>@endforelse
</tbody></table></div></div></div>
@if($receiptContext)
@php
    $source = $receiptContext['source'];
@endphp
<div class="card"><div class="card-body">
<h4>Receive {{ $source->chopping_id }} → Stuffing</h4>
<p>Plan {{ $source->plan_no }} | {{ $source->item_no }} | Workdate {{ $workdate }}</p>
@component('combined._stats_accordion', ['statsId' => 'stuffing-receipt-statistics'])
Planned {{ number_format($source->planned_kg, 3) }} kg | Produced {{ number_format($source->output_kg, 3) }} kg | Received {{ number_format($source->received_kg, 3) }} kg | Available {{ number_format($source->available_kg, 3) }} kg
@endcomponent
<form method="get"><input type="hidden" name="chopping_run" value="{{ $source->run_row_id }}"><input type="hidden" name="workdate" value="{{ $workdate }}">
<label>Stuffing batch IDs — select one or several to weigh together</label><select class="form-control select2" multiple name="targets[]">
@foreach($receiptContext['targets'] as $o)<option value="{{ $o->key }}" {{ $o->received_once ? 'disabled' : '' }} {{ $receiptContext['selected']->contains('key', $o->key) ? 'selected' : '' }}>{{ $o->batch_no }} | Planned {{ number_format($o->planned_kg, 3) }} kg | Received {{ number_format($o->input_kg, 3) }} kg | {{ $o->received_once ? 'Already received / linked' : $o->status }}</option>@endforeach
</select><button class="btn btn-primary my-2">Load selected batches</button></form>
<p>BC batches: {{ implode(', ', json_decode($source->batch_codes, true)) }}</p>
<p>Actual receipts use the available chopped output; the original plan targets and batch IDs are retained.</p>
<a class="btn btn-outline-primary" href="{{ route('sausage_idt', ['plan' => $source->plan_no]) }}">Continue to packing / Transfer to Despatch</a>
</div></div>
@if($receiptContext['selected']->isNotEmpty())
@php
    $target = $receiptContext['selected']->first();
@endphp
@include('combined._meter', ['meterStation' => $target->kind === 'local' ? 'stuff_up' : 'stuffing', 'meterOrder' => (object) ['id' => $target->id], 'meterPlan' => $source->plan_no, 'meterLocked' => $source->plan_status !== 'open' || in_array($target->status, ['completed', 'cancelled'])])
@endif
@php
    $receiptJs = ['mass' => $source->item_no, 'packedItem' => $receiptContext['plan']->item_no,
        'date' => \Carbon\Carbon::parse($workdate)->format('d/m/Y'), 'batches' => $receiptContext['selected']->pluck('batch_no')->implode(', ')];
@endphp
<script>window.plannedStuffingReceipt = @json($receiptJs);</script>
@endif
