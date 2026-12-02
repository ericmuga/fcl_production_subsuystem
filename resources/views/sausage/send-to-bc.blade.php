@extends('layouts.sausage_master')

@section('content')
@php $fmt = fn($v) => number_format((float) $v, 2); @endphp
<div class="container-fluid pt-3">
    <div class="d-flex flex-wrap align-items-center mb-2">
        <a href="{{ route('stuffing_weights') }}" class="mr-3">&larr; Stuffing</a>
        <h4 class="mb-0 mr-auto"><i class="fa fa-paper-plane mr-2"></i>Send stuffing to BC</h4>
    </div>

    <div class="alert {{ $holds ? 'alert-info' : 'alert-secondary' }} py-2 small">
        Each batch ID is one floor batch of one product (year, batch, product). All its weighings are added up into one production order per step,
        and <strong>Send to BC</strong> gives the selection a send ID that marks every order and weighing sent with it.
        @if(!$installed)
            <strong>Run the migration first</strong> (<code>php artisan migrate</code>).
        @elseif($holds)
            Stuffing orders wait here: they are not sent one weighing at a time.
        @else
            <code>PRODUCTION_ORDERS_AGGREGATE</code> is off: orders with a BC plan may still go one weighing at a time; what is sent here is not sent again.
        @endif
    </div>

    <form method="GET" action="{{ route('stuffing_send') }}" class="form-inline mb-2">
        <label class="mr-1 small" for="sFrom">From</label>
        <input id="sFrom" type="date" name="from" value="{{ $from }}" class="form-control form-control-sm mr-2">
        <label class="mr-1 small" for="sTo">To</label>
        <input id="sTo" type="date" name="to" value="{{ $to }}" class="form-control form-control-sm mr-2">
        <input type="search" name="q" value="{{ request('q') }}" placeholder="Batch ID, batch or product" class="form-control form-control-sm mr-2" aria-label="Search">
        <button class="btn btn-sm btn-primary">Show</button>
    </form>

    <form method="POST" action="{{ route('stuffing_send_post') }}" id="sendForm">
        @csrf
        <input type="hidden" name="from" value="{{ $from }}">
        <input type="hidden" name="to" value="{{ $to }}">
        <div class="card mb-3">
            <div class="card-header py-2 d-flex align-items-center">
                <strong class="mr-auto">Not sent ({{ $batches->count() }} batch IDs)</strong>
                <button type="submit" class="btn btn-sm btn-success" id="sendBtn" disabled><i class="fa fa-paper-plane"></i> Send selected to BC</button>
            </div>
            <div class="card-body p-0 table-responsive">
                <table class="table table-sm table-hover mb-0">
                    <thead><tr>
                        <th><input type="checkbox" id="allBatches" aria-label="Select all"></th>
                        <th>Batch ID</th><th>Product</th><th>Date</th><th class="text-right">Weighings</th>
                        <th class="text-right">Stuffed kg</th><th class="text-right">Packed kg</th><th>BC plan</th><th>Orders to send</th>
                    </tr></thead>
                    <tbody>
                    @forelse($batches as $b)
                        <tr>
                            <td><input type="checkbox" class="batch" name="batches[]" value="{{ $b->uid }}" aria-label="Send {{ $b->uid }}"></td>
                            <td><strong>{{ $b->uid }}</strong><br><small class="text-muted">floor batch {{ $b->batch_no }}</small></td>
                            <td>{{ $b->packed_item }} <small class="text-muted">{{ $b->description }}</small></td>
                            <td>{{ $b->first_date }}</td>
                            <td class="text-right">{{ $b->weighings }}</td>
                            <td class="text-right">{{ $fmt($b->stuffed_kg) }}</td>
                            <td class="text-right">{{ $fmt($b->packed_kg) }}</td>
                            <td>{{ implode(', ', $b->plans) ?: 'none' }}</td>
                            <td>
                                <details><summary>{{ count($b->orders) }} order(s)</summary>
                                @foreach($b->orders as $o)
                                    <div class="small mt-1"><strong>Step {{ $o['step'] }} {{ $o['process'] }}</strong>: {{ $o['item_no'] }} {{ $fmt($o['quantity']) }} {{ $o['uom'] }}
                                        from {{ $o['weighings'] }} weighing(s){{ $o['plan_order_no'] ? ', plan ' . $o['plan_order_no'] : '' }}</div>
                                    <table class="table table-sm table-bordered small mb-1">
                                        <thead><tr><th>Line</th><th>Type</th><th>Item</th><th class="text-right">Qty</th><th>UOM</th><th>Location</th></tr></thead>
                                        @foreach($o['lines'] as $l)
                                            <tr><td>{{ $l['line_no'] }}</td><td>{{ $l['line_type'] }}</td><td>{{ $l['item_no'] }}</td>
                                                <td class="text-right">{{ number_format($l['quantity'], 3) }}</td><td>{{ $l['uom'] }}</td><td>{{ $l['location_code'] }}</td></tr>
                                        @endforeach
                                    </table>
                                @endforeach
                                </details>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="9" class="text-muted">Nothing left to send between these dates.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </form>

    <div class="card mb-3">
        <div class="card-header py-2 d-flex align-items-center">
            <strong class="mr-auto">Sent (last 20 send IDs)</strong>
            <form method="POST" action="{{ route('stuffing_send_refresh') }}" class="mr-2">@csrf
                <button class="btn btn-sm btn-outline-primary"><i class="fa fa-sync"></i> Read BC status</button></form>
            <form method="POST" action="{{ route('stuffing_send_refresh') }}">@csrf <input type="hidden" name="retry" value="1">
                <button class="btn btn-sm btn-outline-warning">Send failed ones again</button></form>
        </div>
        <div class="card-body p-0 table-responsive">
            <table class="table table-sm mb-0">
                <thead><tr><th>Send ID</th><th>When</th><th>By</th><th class="text-right">Batches</th><th class="text-right">Orders</th><th>Orders in BC</th></tr></thead>
                <tbody>
                @forelse($sends as $s)
                    <tr>
                        <td><strong>{{ $s->send_id }}</strong></td><td>{{ $s->created_at }}</td><td>{{ $s->sent_by }}</td>
                        <td class="text-right">{{ $s->batches }}</td><td class="text-right">{{ $s->orders }}</td>
                        <td class="small">
                            @foreach($sent[$s->send_id] ?? [] as $o)
                                <div>{{ $o->production_order_no }} · {{ $o->batch_uid }} · step {{ $o->step }} · {{ $o->item_no }} {{ $fmt($o->quantity) }}
                                    <span class="badge {{ in_array($o->bc_status, ['completed', 'processed']) ? 'badge-success' : (in_array($o->bc_status, ['rejected', 'error']) ? 'badge-danger' : 'badge-secondary') }}">{{ $o->bc_status }}</span>
                                    {{ $o->finished_order_no }} <span class="text-muted">{{ $o->bc_status_message }}</span></div>
                            @endforeach
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="text-muted">Nothing sent yet.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
<script>
document.addEventListener('DOMContentLoaded', function () {
    const boxes = () => Array.from(document.querySelectorAll('.batch'));
    const update = () => {
        const n = boxes().filter(b => b.checked).length;
        document.getElementById('sendBtn').disabled = !n;
        document.getElementById('sendBtn').innerHTML = '<i class="fa fa-paper-plane"></i> Send ' + (n || 'selected') + ' to BC';
    };
    document.getElementById('allBatches').addEventListener('change', e => { boxes().forEach(b => { b.checked = e.target.checked; }); update(); });
    boxes().forEach(b => b.addEventListener('change', update));
    document.getElementById('sendForm').addEventListener('submit', e => {
        const n = boxes().filter(b => b.checked).length;
        if (!confirm('Send ' + n + ' batch ID(s) to BC under one new send ID? They cannot be sent again.')) {
            e.preventDefault();
            return;
        }
        document.getElementById('sendBtn').disabled = true;
    });
});
</script>
@endsection
