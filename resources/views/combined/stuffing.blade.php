@extends('layouts.sausage_master')

@section('content-header')
<div class="container-fluid"><h1 class="m-0">Sausage | {{ $title }} <small>weigh the mass into the order</small></h1></div>
@endsection

@section('content')
<div class="mrp-capture">
@include('combined._station_stats', ['station' => 'stuffing'])
@include('combined._upstream_generation', ['generationProcess' => 'stuffing', 'generationDate' => $filter['workdate']])
@if($order)
@include('combined._capture_context', ['station' => 'stuffing'])
@include('combined._meter', ['meterStation' => 'stuffing', 'meterOrder' => $order, 'meterPlan' => $order->plan_no, 'meterLocked' => in_array($order->status, ['closed', 'cancelled'])])
<fieldset {{ in_array($order->status, ['closed', 'cancelled']) || $order->output_kg > 0 ? 'disabled' : '' }}>
<div class="card card-primary card-outline">
    <div class="card-header">
        <h3 class="card-title"><strong>Batch {{ $order->batch_no }}</strong> | {{ $order->mass_item }} for {{ $order->item_no }} {{ $order->description }}
            | {{ $order->order_no }} | BC {{ $order->plan_no ?: 'no order' }}</h3>
    </div>
    <div class="card-body">
        @foreach($errors->all() as $e)<div class="alert alert-danger py-1">{{ $e }}</div>@endforeach
        <form class="form-prevent-multiple-submits" action="{{ route('combined_input', $order->id) }}" method="post">
            @csrf
            <div class="row">
                <div class="col-md-4">
                    <input type="hidden" name="production_date" value="{{ $filter['workdate'] }}">
                    @include('combined._parts', ['part' => 'shift'])
                    @if($vessels->count())
                    <div class="form-group">
                        <label for="vessel_id">Vessel</label>
                        <select class="form-control" id="vessel_id" name="vessel_id" onchange="net()">
                            @foreach($vessels as $v)
                                <option value="{{ $v->id }}" data-tare="{{ (float) $v->tare_kg }}">{{ $v->name }} ({{ (float) $v->tare_kg }} kg)</option>
                            @endforeach
                        </select>
                    </div>
                    @endif
                </div>
                <div class="col-md-4 text-center">
                    <button type="button" id="weigh" class="btn btn-primary btn-lg mt-4" {{ $scale ? '' : 'disabled' }}><i class="fas fa-balance-scale"></i> Weigh</button>
                    <div id="scale_message" class="text-danger mt-2" role="alert"></div>
                    <div class="form-check mt-3">
                        <input type="checkbox" class="form-check-input" id="manual_weight" name="manual_weight" {{ old('manual_weight') ? 'checked' : '' }}
                            onchange="document.getElementById('gross').readOnly = !this.checked">
                        <label class="form-check-label" for="manual_weight">Enter manual weight</label>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="form-group">
                        <label for="gross">Reading</label>
                        <input type="number" step="0.01" class="form-control" id="gross" name="gross" value="{{ old('gross') }}" oninput="net()" required
                            {{ old('manual_weight') ? '' : 'readonly' }}>
                    </div>
                    <div class="row">
                        <div class="col-6 form-group"><label for="tare">Tare</label><input class="form-control" id="tare" value="{{ $defaultTare }}" readonly></div>
                        <div class="col-6 form-group"><label for="net">Net</label><input class="form-control" id="net" readonly></div>
                    </div>
                    <button type="submit" class="btn btn-primary btn-lg btn-prevent-multiple-submits"><i class="fa fa-paper-plane"></i> Save</button>
                </div>
            </div>
        </form>
        <p class="mb-0">Planned {{ number_format($order->planned_kg, 1) }} kg packed,
            about {{ $order->batch_size > 0 ? number_format($order->planned_kg * $order->mass_qty / $order->batch_size, 1) : '-' }} kg of mass.
            <strong>Stuffed so far {{ number_format($order->input_kg, 2) }} kg.</strong>
        </p>
    </div>
</div>
@include('combined._parts', ['part' => 'convert', 'station' => 'stuffing'])
</fieldset>
@if($weighings->isNotEmpty())
@component('combined._stats_accordion', ['statsId' => 'stuffing-weighed-entries', 'statsTitle' => 'Weighed entries ('.$weighings->count().')'])
@foreach($weighings as $w)<p>{{ number_format($w->kg, 2) }} kg — {{ $w->username }} — {{ $w->shift ?: 'No shift' }}</p>@endforeach
@endcomponent
@endif
@endif
@unless($order)
@include('combined._parts', ['part' => 'orders', 'station' => 'stuffing'])
@include('combined._upstream_stuffing_list')
@endunless
</div>
@endsection

@section('scripts')
<script>
    const net = () => {
        const vessel = document.getElementById('vessel_id');
        if (vessel) {
            $('#tare').val(vessel.selectedOptions[0].dataset.tare);
        }
        const gross = parseFloat($('#gross').val());
        $('#net').val(isNaN(gross) ? '' : (gross - parseFloat($('#tare').val())).toFixed(2));
    };
    $(function () {
        $('#orders').DataTable({order: [], pageLength: 25});
        $('.form-prevent-multiple-submits').on('submit', () => $('.btn-prevent-multiple-submits').attr('disabled', true));
        if ($('#gross').length) {
            net();
        }
        $('#weigh').on('click', function () {
            const $btn = $(this).prop('disabled', true);
            $('#scale_message').text('');
            axios.get(@json(route('combined_scale')), {timeout: 8000})
                .then(res => { $('#gross').val(Number(res.data.weight).toFixed(2)); net(); })
                .catch(e => $('#scale_message').text((e.response && e.response.data && e.response.data.message) || 'No response from the scale.'))
                .finally(() => $btn.prop('disabled', false));
        });
    });
</script>
@endsection
