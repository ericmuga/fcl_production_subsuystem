@if(!$packingContext)
<div class="card"><div class="card-body">
<h4>Issue IDT → Despatch: workdate → unlinked stuffed orders → transfer</h4>
<form method="get" class="form-inline mb-2"><label class="mr-2">Plan workdate</label><input class="form-control mr-2" type="date" name="workdate" value="{{ $packingWorkdate ?? request('workdate', today()->toDateString()) }}">
<select class="form-control mr-2" name="batch_status" aria-label="Batch status"><option value="all">All batch statuses</option>@foreach(\App\Services\Combined\PackingTransferCapture::STATES as $key => $label)<option value="{{ $key }}" {{ $batchStatus === $key ? 'selected' : '' }}>{{ $label }}</option>@endforeach</select>
<button class="btn btn-primary">Show orders</button><a class="btn btn-link" href="{{ route('sausage_idt', ['workdate' => '', 'batch_status' => 'all']) }}">All workdates</a></form>
@component('combined._stats_accordion', ['statsId' => 'stuffing-packing-queue-statistics', 'statsTitle' => 'Stuffing batch statuses'])
<div class="d-flex flex-wrap">@foreach(\App\Services\Combined\PackingTransferCapture::STATES as $key => $label)<a class="btn btn-outline-primary mr-2" href="{{ route('sausage_idt', ['workdate' => $packingWorkdate ?? request('workdate', ''), 'batch_status' => $key]) }}">{{ $label }} {{ $queueStats[$key] ?? 0 }}</a>@endforeach</div>
@endcomponent
@forelse($stuffingQueue as $context)
<form method="get" class="mb-3"><input type="hidden" name="plan" value="{{ $context['plan']->plan_no }}">
<strong>Plan {{ $context['plan']->plan_no }} — {{ $context['plan']->item_no }} — {{ substr($context['plan']->plan_date, 0, 10) }}</strong>
<label class="d-block">Select existing stuffing batch IDs (normally two batches)</label>
<select class="form-control select2" name="incoming[]" multiple required>
@foreach($context['incoming'] as $o)<option value="{{ $o->key }}" {{ (float) $o->input_kg <= 0 ? 'disabled' : '' }} {{ in_array($o->key, $context['selected']) ? 'selected' : '' }}>{{ $o->batch_no }} | {{ implode(', ', $o->batch_codes) }} | {{ \App\Services\Combined\PackingTransferCapture::STATES[$o->packing_state] }} | Stuffed {{ number_format($o->input_kg, 3) }} kg | Packed {{ number_format($o->output_kg, 3) }} kg</option>@endforeach
</select><button class="btn btn-primary mt-2" {{ $context['incoming']->every(fn($o) => (float) $o->input_kg <= 0) ? 'disabled' : '' }}>Link stuffing order and load usual transfer window</button></form>
@empty<p>No stuffing batches for this selection. <a href="{{ route('stuffing_weights') }}">Open Stuffing IDTs to receive completed chopped mass</a>.</p>@endforelse
<p>Pending batches can be viewed; packing is enabled after their stuffing input is received. Completed batches remain read only.</p>
</div></div>
<div class="card"><div class="card-body"><strong>Machine readings (optional)</strong><p>Select an existing stuffing order above to load its BC routing machines.</p>
<div class="row"><div class="col-md-4"><label>Machine</label><select class="form-control" disabled aria-label="Machine"><option>Select a stuffing order first</option></select></div>
<div class="col-md-4"><label>Starting value</label><input type="number" class="form-control" disabled aria-label="Starting value"></div><div class="col-md-4"><label>Ending value</label><input type="number" class="form-control" disabled aria-label="Ending value"></div></div></div></div>
@endif
