@php
    $meter = DB::table('station_meter_readings')->where('station', $meterStation)->where('order_id', $meterOrder->id)->first();
    $machines = \App\Services\Combined\RoutingMachines::forPlan((string) $meterPlan);
    $previousMeters = DB::table('station_meter_readings')->whereIn('machine', collect($machines)->pluck('code'))
        ->where(fn($q) => $q->where('station', '<>', $meterStation)->orWhere('order_id', '<>', $meterOrder->id))
        ->when($meter, fn($q) => $q->where('id', '<', $meter->id))
        ->whereNotNull('ending_value')->orderByDesc('id')->get()->unique('machine')->keyBy('machine');
@endphp
<div class="card"><div class="card-body">
<strong>Machine readings (optional)</strong>
@if(session('meter_saved'))<div class="alert alert-success">Machine readings saved.</div>@endif
@if(!$machines && !$meter)<p class="text-muted">No machines available from this order's BC routing.</p>@endif
<form method="post" action="{{ route('station_meter_save', [$meterStation, $meterOrder->id]) }}">
@csrf
<fieldset {{ $meterLocked ? 'disabled' : '' }}>
<div class="row">
<div class="col-md-4"><label>Machine</label><select class="form-control" name="machine" onchange="this.form.querySelector('[name=starting_value]').value=this.selectedOptions[0].dataset.previous || ''">
<option value="">Select machine</option>
@foreach($machines as $m)<option value="{{ $m->code }}" data-previous="{{ $previousMeters[$m->code]->ending_value ?? '' }}" {{ old('machine', $meter->machine ?? '') === $m->code ? 'selected' : '' }}>{{ $m->code }} {{ $m->description }} (previous end: {{ $previousMeters[$m->code]->ending_value ?? 'none' }})</option>@endforeach
@if($meter && !collect($machines)->contains('code', $meter->machine))<option selected value="{{ $meter->machine }}">{{ $meter->machine }}</option>@endif
</select></div>
<div class="col-md-3"><label>Starting value</label><input class="form-control" type="number" min="0" step="0.001" name="starting_value" value="{{ old('starting_value', $meter->starting_value ?? '') }}"></div>
<div class="col-md-3"><label>Ending value</label><input class="form-control" type="number" min="0" step="0.001" name="ending_value" value="{{ old('ending_value', $meter->ending_value ?? '') }}"></div>
<div class="col-md-2"><button class="btn btn-primary mt-4" {{ !$machines ? 'disabled' : '' }}>Save readings</button></div>
</div></fieldset></form>
</div></div>
