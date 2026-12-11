@extends('layouts.sausage_master')
@section('content')
<div class="mrp-capture">
<h3>Stuffing — planned batch capture</h3>
<p>Workdate {{ $workdate }} @if($workdate !== today()->toDateString())<span class="badge badge-warning">{{ $workdate < today()->toDateString() ? 'Backdated order' : 'Postdated order' }}</span>@endif</p>
@component('combined._stats_accordion', ['statsId' => 'upstream-stuffing-statistics'])
<div class="d-flex flex-wrap">
@foreach(['planned' => 'Planned', 'in_progress' => 'In progress', 'completed' => 'Completed', 'cancelled' => 'Cancelled'] as $s => $label)
<a class="btn btn-outline-primary mr-2 mb-3" href="{{ route('combined_stuffing', ['workdate' => $workdate, 'status' => $s]) }}">{{ $label }} {{ $stats[$s] ?? 0 }}</a>@endforeach
</div>
@endcomponent
<p><a href="{{ route('combined_stuffing', ['workdate' => $workdate]) }}">Back to planned orders — Stuffing</a></p>
@if(session('upstream_message'))<div class="alert alert-success">{{ session('upstream_message') }}</div>@endif
@foreach($errors->all() as $error)<div class="alert alert-danger">{{ $error }}</div>@endforeach
<form method="get"><input type="hidden" name="workdate" value="{{ $workdate }}">
<label>Select planned batches to weigh together (normally two × 80 kg)</label>
<select class="form-control select2" name="orders[]" multiple required>
@foreach($list as $o)<option value="{{ $o->id }}" {{ $selected->contains('id', $o->id) ? 'selected' : '' }}>{{ $o->plan_no }} | {{ $o->batch_no }} | {{ $o->input_item }} | {{ number_format($o->planned_kg, 3) }} kg | {{ $o->status }}</option>@endforeach
</select><button class="btn btn-primary my-2">Load selected batches</button></form>
@if($selected->isNotEmpty())
<p><strong>{{ $selected->count() }} batches selected | Planned {{ number_format($selected->sum('planned_kg'), 3) }} kg | Weighed {{ number_format($selected->sum('input_kg'), 3) }} kg</strong></p>
@include('combined._meter', ['meterStation' => 'stuff_up', 'meterOrder' => $selected->first(), 'meterPlan' => $selected->first()->plan_no, 'meterLocked' => $selected->contains(fn($o) => in_array($o->status, ['completed', 'cancelled']))])
<form method="post" action="{{ route('upstream_weigh') }}">@csrf
<input type="hidden" name="workdate" value="{{ $workdate }}">@foreach($selected as $o)<input type="hidden" name="orders[]" value="{{ $o->id }}">@endforeach
<fieldset {{ $selected->contains(fn($o) => in_array($o->status, ['completed', 'cancelled'])) ? 'disabled' : '' }}>
@include('combined._optional_shift')
<div class="form-inline"><label class="mr-2">Gross kg</label><input id="upstream_gross" class="form-control mr-2" name="gross" type="number" step="0.001" required>
<span class="mr-2">Tare {{ $scale->tareweight ?? 40 }} kg</span><button type="button" class="btn btn-outline-primary mr-2" onclick="axios.get(@js(route('combined_scale'))).then(r => document.getElementById('upstream_gross').value=r.data.weight).catch(() => alert('Scale unavailable; enter a manual reading.'))">Read scale</button><button class="btn btn-primary">Save weighing</button></div>
</fieldset></form>
@endif
@component('combined._stats_accordion', ['statsId' => 'upstream-weighed-entries', 'statsTitle' => 'Weighed entries ('.$weighedEntries->count().')'])
<div class="table-responsive"><table class="table table-sm"><thead><tr><th>Batch</th><th>Weight kg</th><th>Shift</th><th>Captured</th></tr></thead><tbody>
@foreach($weighedEntries as $entry)<tr><td>{{ $entry->batch_no }}</td><td>{{ number_format($entry->total_weight, 3) }}</td><td>{{ $entry->shift ?: 'Not specified' }}</td><td>{{ $entry->created_at }}</td></tr>@endforeach
</tbody></table></div>
@endcomponent
</div>
@endsection
