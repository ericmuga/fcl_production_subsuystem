@extends('layouts.spices_master')
@section('content')
<div class="mrp-capture">
<h3>Chopping — planned orders</h3>
<form method="get" class="form-inline mb-3">
<label class="mr-2">Workdate</label><input class="form-control mr-2" type="date" name="workdate" value="{{ $workdate }}" required>
<select name="status" class="form-control mr-2" aria-label="Status">
@foreach(['all' => 'All statuses', 'planned' => 'Planned', 'in_progress' => 'In progress', 'completed' => 'Completed', 'cancelled' => 'Cancelled'] as $s => $label)
<option value="{{ $s }}" {{ $status === $s ? 'selected' : '' }}>{{ $label }}</option>@endforeach
</select><button class="btn btn-primary">Show</button></form>
@if($workdate !== today()->toDateString())<p class="badge badge-warning">{{ $workdate < today()->toDateString() ? 'Backdated order' : 'Postdated order' }}</p>@endif
@include('chopping._stats')
@include('combined._upstream_generation', ['generationProcess' => 'chopping', 'generationDate' => $workdate])
<table class="table table-striped"><thead><tr><th>Plan</th><th>Mass</th><th>Planned kg</th><th>Runs</th><th>Status</th><th></th></tr></thead><tbody>
@foreach($choices as $c)<tr><td>{{ $c->plan_no }} @if($c->derived)<span class="badge badge-info">{{ isset($c->upstream_order_id) ? 'From stuffing' : 'From packing BOM' }}</span>@endif @if(isset($c->batch_codes))<small class="d-block">{{ implode(', ', $c->batch_codes) }}</small>@endif</td><td>{{ $c->item_no }}</td><td>{{ number_format($c->quantity, 3) }}</td><td>{{ $c->runs }}</td><td>{{ ucfirst(str_replace('_', ' ', $c->state)) }}</td><td>
@if($c->template)<a class="btn btn-primary btn-sm" href="{{ route('chopping_weigh', ['plan' => $c->plan_no, 'template' => $c->template, 'workdate' => $workdate, 'derive' => (int) $derive, 'upstream' => $c->upstream_order_id ?? null]) }}">Select</a>@else No chopping template @endif
</td></tr>@endforeach
</tbody></table>
<a href="{{ route('planned_orders', ['pp_from' => $workdate, 'pp_to' => $workdate]) }}">All planned orders — clear section filter</a>
</div>
@endsection
