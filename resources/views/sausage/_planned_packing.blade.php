@php($pc = $packingContext)
<div class="card"><div class="card-body">
<h4>Plan {{ $pc['plan']->plan_no }} — {{ $pc['plan']->item_no }} {{ $pc['plan']->description }}</h4>
<p>Workdate {{ substr($pc['plan']->plan_date, 0, 10) }} | Planned {{ number_format($pc['plan']->planned_qty, 3) }} {{ $pc['plan']->uom }}
@if(substr($pc['plan']->plan_date, 0, 10) !== today()->toDateString())<span class="badge badge-warning">{{ substr($pc['plan']->plan_date, 0, 10) < today()->toDateString() ? 'Backdated order' : 'Postdated order' }}</span>@endif</p>
@component('combined._stats_accordion', ['statsId' => 'packing-plan-statistics'])
<div class="d-flex flex-wrap">
@foreach(['planned' => 'Planned', 'in_progress' => 'In progress', 'completed' => 'Completed', 'cancelled' => 'Cancelled'] as $s => $label)
<a class="btn btn-outline-primary mr-2" href="{{ route('combined_packing', ['workdate' => substr($pc['plan']->plan_date, 0, 10), 'status' => $s]) }}">{{ $label }} {{ $pc['stats'][$s] }}</a>@endforeach
</div>
@endcomponent
<p class="mt-2"><a href="{{ route('combined_orders', ['workdate' => substr($pc['plan']->plan_date, 0, 10), 'step' => 'packing']) }}">Back to planned orders — Packing</a></p>
@if(session('packing_saved'))<div class="alert alert-success">{{ session('packing_saved') }}</div>@endif
@foreach($errors->all() as $error)<div class="alert alert-danger">{{ $error }}</div>@endforeach
<form method="get"><input type="hidden" name="plan" value="{{ $pc['plan']->plan_no }}">
@if($pc['resumeGroup'])<input type="hidden" name="packing_group" value="{{ $pc['resumeGroup'] }}"><p>Existing forward order {{ $pc['resumeGroup'] }} — continue this link; it cannot be reassigned.</p>@endif
<label>Incoming stuffing batches from this plan — select one or several to pack together (normally two × 80 kg)</label>
<select class="form-control select2" name="incoming[]" multiple required>
@foreach($pc['incoming']->filter(fn($o) => ($pc['resumeGroup'] ? $o->forward_group === $pc['resumeGroup'] : !$o->linked) || in_array($o->key, $pc['selected'])) as $o)<option value="{{ $o->key }}" {{ $o->linked && $o->forward_group !== $pc['resumeGroup'] ? 'disabled' : '' }} {{ in_array($o->key, $pc['selected']) ? 'selected' : '' }}>{{ $o->batch_no }} | {{ implode(', ', $o->batch_codes) }} | {{ number_format($o->input_kg - $o->output_kg, 3) }} kg available | {{ $o->linked ? 'Linked to '.$o->forward_group : $o->status }}</option>@endforeach
</select><button class="btn btn-primary my-2">Load incoming batches</button></form>
@if($pc['incoming']->isEmpty())<p>No stuffing orders yet. <a href="{{ route('combined_stuffing', ['workdate' => substr($pc['plan']->plan_date, 0, 10)]) }}">Generate stuffing orders from this day's packing plans</a>.</p>@endif
@if($pc['chosen']->isNotEmpty())<strong>{{ $pc['chosen']->sum(fn($o) => count($o->batch_codes)) }} BC batches selected | Available {{ number_format($pc['chosen']->sum(fn($o) => $o->input_kg - $o->output_kg), 3) }} kg</strong>@endif
</div></div>
@if($pc['chosen']->isNotEmpty())
@php($firstIncoming = $pc['chosen']->first())
@include('combined._meter', ['meterStation' => $firstIncoming->kind === 'local' ? 'pack_up' : 'packing', 'meterOrder' => (object) ['id' => $firstIncoming->id], 'meterPlan' => $pc['plan']->plan_no, 'meterLocked' => !$pc['canCapture']])
@endif
<script>window.plannedPackingContext = @json(['date' => \Carbon\Carbon::parse($pc['plan']->plan_date)->format('d/m/Y'), 'batch' => $pc['chosen']->first()->batch_no ?? 'Select incoming batches']);</script>
