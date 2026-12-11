@if($upstreamStuffing->isNotEmpty())
<div class="card"><div class="card-header">Stuffing orders generated from packing — select one or multiple batches to weigh together</div><div class="card-body">
<form method="get" action="{{ route('upstream_stuffing') }}">
<input type="hidden" name="workdate" value="{{ $filter['workdate'] }}">
<table class="table table-sm"><thead><tr><th></th><th>Packing plan</th><th>Incoming batch</th><th>Mass</th><th>Planned kg</th><th>Weighed kg</th><th>Status</th></tr></thead><tbody>
@foreach($upstreamStuffing as $o)<tr><td><input type="checkbox" name="orders[]" value="{{ $o->id }}" aria-label="Select {{ $o->batch_no }}"></td><td>{{ $o->plan_no }}</td><td>{{ $o->batch_no }}<br><small>{{ implode(', ', json_decode($o->batch_codes, true)) }}</small></td><td>{{ $o->input_item }}</td><td>{{ number_format($o->planned_kg, 3) }}</td><td>{{ number_format($o->input_kg, 3) }}</td><td>{{ $o->status }}</td></tr>@endforeach
</tbody></table><button class="btn btn-primary">Capture selected batches together</button>
</form></div></div>
@endif
