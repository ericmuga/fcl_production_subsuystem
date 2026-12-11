@extends('layouts.sausage_master')

@section('content-header')
<div class="container-fluid"><h1 class="m-0">{{ $title }} <small>one order from stuffing to packing</small></h1></div>
@endsection

@section('content')
@include('combined._packing_plans')
@if($from !== today()->toDateString())<p class="badge badge-warning">{{ $from < today()->toDateString() ? 'Backdated order' : 'Postdated order' }}</p>@endif
<div class="card"><div class="card-body d-flex flex-wrap align-items-end">
    <form method="get" class="form-inline mr-4">
        <label class="mr-2">Workdate</label><input type="date" name="workdate" value="{{ $from }}" class="form-control mr-1" aria-label="Workdate">
        <select name="step" class="form-control mr-1" aria-label="Section" onchange="this.form.status.value = 'all'; this.form.submit()">
            @foreach(['all' => 'Stuffing and packing', 'stuffing' => 'Stuffing only', 'packing' => 'Packing only'] as $k => $v)
                <option value="{{ $k }}" {{ $step === $k ? 'selected' : '' }}>{{ $v }}</option>
            @endforeach
        </select>
        <select name="area" class="form-control mr-1" aria-label="Area">
            <option value="all">All areas</option>
            @foreach($areas as $a)
                <option value="{{ $a }}" {{ $area === $a ? 'selected' : '' }}>{{ $a }}</option>
            @endforeach
        </select>
        <select name="status" class="form-control mr-1" aria-label="Status">
            @foreach(['all' => 'All statuses', 'planned' => 'Planned', 'in_progress' => 'In progress', 'completed' => 'Completed', 'cancelled' => 'Cancelled'] as $k => $v)
                <option value="{{ $k }}" {{ $status === $k ? 'selected' : '' }}>{{ $v }}</option>
            @endforeach
        </select>
        <button class="btn btn-primary">Show</button>
    </form>
    <form method="post" action="{{ route('combined_combine') }}" class="form-inline"
        onsubmit="return confirm('Remake every order not started yet, on all dates, with this many batches each? Their batch numbers will change. Started orders stay as they are.')">
        @csrf
        <label for="multiple" class="mr-1">Batches per order</label>
        <select id="multiple" name="multiple" class="form-control mr-1">
            @for($i = 1; $i <= config('combined.max_multiple'); $i++)
                <option value="{{ $i }}" {{ $multiple === $i ? 'selected' : '' }}>{{ $i }}{{ $i === 1 ? ' (as split by BC)' : ' (80 kg becomes ' . 80 * $i . ' kg)' }}</option>
            @endfor
        </select>
        <button class="btn btn-warning">Combine batches</button>
    </form>
</div></div>

<form method="post" action="{{ route('combined_shift') }}" id="shift-form">
    @csrf
    <div class="card">
        <div class="card-header form-inline">
            <select name="shift" class="form-control form-control-sm mr-1" aria-label="Shift">
                @foreach($shifts as $code => $s)
                    <option value="{{ $code }}" {{ $currentShift === $code ? 'selected' : '' }}>{{ $s['name'] }}</option>
                @endforeach
            </select>
            <button class="btn btn-sm btn-primary">Mark shift on the ticked orders</button>
        </div>
        <div class="card-body table-responsive">
            <table id="orders" class="table table-sm table-striped table-hover" width="100%">
                <thead><tr><th><input type="checkbox" id="all" aria-label="Tick all"></th><th>Order</th><th>Batch</th><th>Date</th><th>Product</th>@if($step !== 'packing')<th>Mass</th>@endif
                    <th>BC order</th><th>Batches</th>
                    @if($step === 'stuffing')<th>Mass to stuff kg</th><th>Stuffed kg</th>
                    @elseif($step === 'packing')<th>Stuffed kg</th><th>Packed kg</th><th>Yield</th>
                    @else<th>Plan kg</th><th>In kg</th><th>Out kg</th><th>Yield</th>@endif
                    <th>Shift</th><th>Status</th>@if($step !== 'stuffing')<th>BC</th>@endif</tr></thead>
                <tbody>
                @foreach($orders as $o)
                    <tr>
                        <td><input type="checkbox" class="tick" value="{{ $o->id }}" aria-label="Tick {{ $o->order_no }}"></td>
                        <td><a href="#" class="lines" data-url="{{ route('combined_lines', $o->id) }}">{{ $o->order_no }}</a> <a class="btn btn-xs btn-primary" href="{{ route('combined_'.($step === 'stuffing' ? 'stuffing' : 'packing'), ['order' => $o->id, 'workdate' => $from]) }}">Capture</a></td>
                        <td>{{ $o->batch_no }}</td>
                        <td>{{ substr($o->plan_date, 0, 10) }}</td>
                        <td>{{ $o->item_no }} {{ $o->description }}@if($o->note)<br><small class="text-muted">{{ $o->note }}</small>@endif</td>
                        @if($step !== 'packing')<td>{{ $o->mass_item }}</td>@endif
                        <td>{{ $o->plan_no ?: 'none' }}</td>
                        <td>{{ $o->batches }}</td>
                        @if($step === 'stuffing')<td>{{ $o->batch_size > 0 ? number_format($o->planned_kg * $o->mass_qty / $o->batch_size, 1) : '-' }}</td>
                        @elseif($step === 'all')<td>{{ number_format($o->planned_kg, 1) }}</td>@endif
                        <td>{{ number_format($o->input_kg, 1) }}</td>
                        @if($step !== 'stuffing')
                        <td>{{ number_format($o->output_kg, 1) }}</td>
                        <td>{{ $o->input_kg > 0 && $o->output_kg > 0 ? number_format(100 * $o->output_kg / $o->input_kg, 1) . '%' : '' }}</td>
                        @endif
                        <td>{{ $shifts[$step === 'stuffing' ? ($o->input_shift ?: $o->shift) : ($step === 'packing' ? $o->output_shift : $o->shift)]['name'] ?? '' }}</td>
                        <td>
                            @if($step === 'stuffing') {{ $o->status === 'pending' ? 'To stuff' : 'Stuffed' }}
                            @elseif($step === 'packing') {{ $o->status === 'closed' ? 'Packed' : ($o->output_kg > 0 ? 'Being packed' : 'Ready to pack') }}
                            @else {{ ['pending' => 'Not stuffed', 'stuffed' => 'Stuffed', 'closed' => 'Closed'][$o->status] ?? $o->status }} @endif
                        </td>
                        @if($step !== 'stuffing')<td title="{{ $o->bc_status_message }}">{{ $o->status === 'closed' ? ($o->bc_status ?: 'queued') : '' }}</td>@endif
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    </div>
</form>

<div class="modal fade" id="linesModal" tabindex="-1" aria-labelledby="linesTitle" aria-hidden="true">
    <div class="modal-dialog modal-lg"><div class="modal-content">
        <div class="modal-header"><h5 class="modal-title" id="linesTitle">Order lines</h5>
            <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button></div>
        <div class="modal-body table-responsive"><table class="table table-sm">
            <thead><tr><th>Order</th><th>Type</th><th>Item</th><th>Quantity</th><th>UOM</th><th>Location</th></tr></thead>
            <tbody id="linesBody"></tbody></table></div>
    </div></div>
</div>
@endsection

@section('scripts')
<script>
    $(function () {
        const table = $('#orders').DataTable({order: [], pageLength: 50, dom: 'Bfrtip', columnDefs: [{targets: 0, orderable: false}],
            buttons: ['excelHtml5', {extend: 'pdfHtml5', orientation: 'landscape'}]});
        // Ticks on other pages of the table count too.
        const ticks = () => $(table.rows({search: 'applied'}).nodes()).find('.tick');
        $('#all').on('change', function () { ticks().prop('checked', this.checked); });
        $('#shift-form').on('submit', function (e) {
            const ids = ticks().filter(':checked').map((i, t) => t.value).get();
            $(this).find('input[name="orders[]"]').remove();
            if (!ids.length) {
                e.preventDefault();
                alert('Tick the orders first.');
                return;
            }
            ids.forEach(id => $('<input type="hidden" name="orders[]">').val(id).appendTo(this));
        });
        $('#orders').on('click', '.lines', function (e) {
            e.preventDefault();
            $('#linesTitle').text('Order ' + $(this).text());
            axios.get($(this).data('url')).then(res => {
                const $b = $('#linesBody').empty();
                res.data.forEach(l => $b.append($('<tr>').append([l.production_order_no, l.line_type, l.item_no + ' ' + (l.description || ''),
                    Number(l.quantity).toFixed(3), l.uom, l.location_code].map(v => $('<td>').text(v)))));
                if (!res.data.length) {
                    $b.append('<tr><td colspan="6">The lines are made when the batch is stuffed.</td></tr>');
                }
                $('#linesModal').modal('show');
            });
        });
    });
</script>
@endsection
