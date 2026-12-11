@extends('layouts.sausage_master')

@section('content-header')
<div class="container-fluid"><h1 class="m-0">Sausage | {{ $title }} <small>transfer to despatch and close the order</small></h1></div>
@endsection

@section('content')
<div class="mrp-capture">
@include('combined._station_stats', ['station' => 'packing'])
@if($order)
@include('combined._capture_context', ['station' => 'packing'])
@include('combined._meter', ['meterStation' => 'packing', 'meterOrder' => $order, 'meterPlan' => $order->plan_no, 'meterLocked' => in_array($order->status, ['closed', 'cancelled'])])
<fieldset {{ in_array($order->status, ['closed', 'cancelled']) ? 'disabled' : '' }}>
{{-- Same three cards and fields as the despatch IDT screen; product and batch come from the order. --}}
<form class="form-prevent-multiple-submits" action="{{ route('combined_output', $order->id) }}" method="post" id="form-output">
    @csrf
    @foreach($errors->all() as $e)<div class="alert alert-danger py-1">{{ $e }}</div>@endforeach
    <div class="card-group">
        <div class="card"><div class="card-body">
            <div class="form-group"><label>Product Name</label>
                <input class="form-control" readonly value="{{ $order->item_no }} {{ $item->description ?? $order->description }}"></div>
            <div class="form-group"><label for="unit_crate_count">Unit Count Per Crate</label>
                <input type="number" class="form-control crates" id="unit_crate_count" name="unit_crate_count" readonly
                    data-standard="{{ (int) ($item->unit_count_per_crate ?? 0) }}" value="{{ old('unit_crate_count', (int) ($item->unit_count_per_crate ?? 0)) }}"></div>
            <div class="form-group"><label>Item Unit Measure</label>
                <input class="form-control" id="unit_measure" readonly value="{{ (float) ($item->qty_per_unit_of_measure ?? 0) }}"></div>
            <div class="form-group"><label>Batch No</label><input class="form-control" readonly value="{{ $order->batch_no }}"></div>
        </div></div>
        <div class="card"><div class="card-body">
            <div class="form-group"><label for="chiller_code">Transfer To</label>
                <div class="row">
                    <div class="col-md-6"><select class="form-control select2" name="chiller_code" id="chiller_code" required>
                        <option value="">Select chiller</option>
                        @foreach($chillers as $c)
                            <option value="{{ $c->chiller_code }}" {{ old('chiller_code') === $c->chiller_code ? 'selected' : '' }}>{{ $c->location_code }} {{ $c->description }}</option>
                        @endforeach
                    </select></div>
                    <div class="col-md-6"><select class="form-control" name="for_export" id="for_export" required aria-label="Transfer type">
                        <option value="0" {{ old('for_export') === '1' ? '' : 'selected' }}>Local</option>
                        <option value="1" {{ old('for_export') === '1' ? 'selected' : '' }}>Export</option>
                    </select></div>
                </div></div>
            <div class="form-group"><label for="total_crates">Total Crates</label>
                <input type="number" min="1" class="form-control crates" id="total_crates" name="total_crates" required value="{{ old('total_crates') }}"></div>
            <div class="form-group"><label for="full_crates">No. of full Crates</label>
                <input type="number" min="0" class="form-control crates" id="full_crates" name="full_crates" required value="{{ old('full_crates') }}"></div>
            <div class="form-group incomplete_pieces"><label for="incomplete_pieces">Pieces in incomplete Crate</label>
                <input type="number" min="0" class="form-control crates" id="incomplete_pieces" name="incomplete_pieces" value="{{ old('incomplete_pieces', 0) }}" onclick="this.select()"></div>
            <span class="text-danger" id="crate_error" role="alert"></span>
        </div></div>
        <div class="card"><div class="card-body">
            <div class="form-group"><label>Calc Pieces | Weight (Kgs)</label>
                <div class="row">
                    <div class="col-6"><input class="form-control" id="pieces" readonly value="0"></div>
                    <div class="col-6"><input class="form-control" id="weight" readonly value="0"></div>
                </div></div>
            <div class="form-group"><label for="desc">Description</label>
                <div class="row">
                    <div class="col-6"><input class="form-control" id="desc" name="desc" placeholder="customer code" value="{{ old('desc') }}"></div>
                    <div class="col-6"><input class="form-control" id="order_no" name="order_no" placeholder="order number" value="{{ old('order_no') }}"></div>
                </div></div>
            @include('combined._parts', ['part' => 'shift'])
            <table class="table table-sm text-center mb-2">
                <tr><th>Stuffed</th><th>Packed with this</th><th>Yield</th></tr>
                <tr><td>{{ number_format($order->input_kg, 2) }}</td><td id="sum_output"></td><td id="sum_yield"></td></tr>
            </table>
            @if(session('confirmable') && old('total_crates'))
                <div class="form-check text-danger mb-2">
                    <input type="checkbox" class="form-check-input" id="confirmed" name="confirmed" value="1" required>
                    <label class="form-check-label" for="confirmed">{{ session('confirmable') }}</label>
                </div>
            @endif
            <button type="submit" name="last" value="1" class="btn btn-primary btn-lg"><i class="fa fa-paper-plane"></i> Save and close order</button>
            <button type="submit" name="last" value="0" class="btn btn-outline-primary btn-lg">Save, more to come</button>
        </div></div>
    </div>
</form>
<br>
@include('combined._parts', ['part' => 'convert', 'station' => 'packing'])
</fieldset>
@if($weighings->isNotEmpty())
@component('combined._stats_accordion', ['statsId' => 'packing-weighed-entries', 'statsTitle' => 'Weighed entries ('.$weighings->count().')'])
@foreach($weighings as $w)<p>IDT {{ $w->idt_transfer_id }}: {{ number_format($w->kg, 2) }} kg to {{ $w->location_code }} — {{ $w->username }} — {{ $w->shift ?: 'No shift' }}</p>@endforeach
@endcomponent
@endif
@endif
@unless($order)
@include('combined._parts', ['part' => 'orders', 'station' => 'packing'])
@include('combined._packing_plans')
@endunless
</div>
@endsection

@section('scripts')
<script>
    const stuffed = {{ (float) ($order->input_kg ?? 0) }}, packed = {{ (float) ($order->output_kg ?? 0) }};
    // Same crate rules as the despatch IDT screen; the server checks and calculates again.
    const calculate = () => {
        const num = id => parseInt($('#' + id).val()) || 0;
        const total = num('total_crates'), full = num('full_crates'), loose = num('incomplete_pieces'), per = num('unit_crate_count');
        const diff = total - full;
        $('.incomplete_pieces').toggle(diff > 0);
        if (diff <= 0 && loose) {
            $('#incomplete_pieces').val(0);
            return calculate();
        }
        let error = '';
        if (total > 0) {
            if (diff < 0 || diff > 1) {
                error = 'invalid crates';
            } else if (diff === 1 && loose < 1) {
                error = 'please enter incomplete pieces';
            } else if (loose >= per) {
                error = 'invalid incomplete crate pieces';
            }
        }
        const pieces = error ? 0 : full * per + loose;
        const weight = pieces * (parseFloat($('#unit_measure').val()) || 0);
        $('#crate_error').text(error);
        $('#pieces').val(pieces);
        $('#weight').val(weight.toFixed(2));
        $('#sum_output').text((packed + weight).toFixed(2));
        $('#sum_yield').text(stuffed > 0 ? (100 * (packed + weight) / stuffed).toFixed(1) + '%' : '');
        return !error && weight > 0;
    };
    const transferType = () => {
        const isExport = $('#for_export').val() === '1';
        $('#desc, #order_no').prop('required', isExport);
        $('#unit_crate_count').prop('readonly', !isExport);
        if (!isExport) {
            $('#unit_crate_count').val($('#unit_crate_count').data('standard'));
        }
        calculate();
    };
    $(function () {
        $('#orders').DataTable({order: [], pageLength: 25});
        if (!$('#form-output').length) {
            return;
        }
        let sent = false;
        $('.crates').on('keyup change', calculate);
        $('#for_export').on('change', transferType);
        transferType();
        // The pressed button carries "last", so it is not disabled: a second submit is stopped instead.
        $('#form-output').on('submit', e => {
            if (sent || !calculate()) {
                e.preventDefault();
                return;
            }
            sent = true;
        });
    });
</script>
@endsection
