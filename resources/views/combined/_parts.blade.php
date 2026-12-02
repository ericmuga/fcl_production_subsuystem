{{-- Shared by the two stations: $part = orders | shift | convert --}}
@if($part === 'orders')
<div class="card">
    <div class="card-header">
        <form method="get" action="{{ route('combined_' . $station) }}" class="form-inline" id="station-filter">
            <strong class="mr-3">{{ $station === 'stuffing' ? 'Batches to stuff' : 'Batches to pack' }}</strong>
            <label class="mr-1" for="area">Area</label>
            <select class="form-control form-control-sm mr-3" id="area" name="area" onchange="this.form.submit()">
                <option value="all">All</option>
                @foreach($filter['areas'] as $a)
                    <option value="{{ $a }}" {{ $filter['area'] === $a ? 'selected' : '' }}>{{ $a }}</option>
                @endforeach
            </select>
            <label class="mr-3"><input type="checkbox" class="mr-1" name="later" value="1" {{ $filter['later'] ? 'checked' : '' }} onchange="this.form.submit()"> Include later days</label>
            @if($station === 'packing')
                <label><input type="checkbox" class="mr-1" name="upcoming" value="1" {{ $filter['upcoming'] ? 'checked' : '' }} onchange="this.form.submit()"> Show batches not stuffed yet</label>
            @endif
        </form>
    </div>
    <div class="card-body table-responsive">
        @if($filter['total'] > $list->count())
            <div class="alert alert-info py-1">Showing the first {{ $list->count() }} of {{ $filter['total'] }} batches, oldest first. Choose an area to see fewer.</div>
        @endif
        <table id="orders" class="table table-sm table-hover table-striped" width="100%">
            <thead><tr><th>Batch</th>
                @if($station === 'stuffing')
                    <th>Mass</th><th>For product</th><th class="text-right">Mass to stuff kg</th><th class="text-right">Stuffed kg</th>
                @else
                    <th>Product</th><th class="text-right">Stuffed kg</th><th class="text-right">Packed kg</th>
                @endif
                <th>Date</th><th>Shift</th><th>Status</th><th></th></tr></thead>
            <tbody>
            @foreach($list as $o)
                <tr class="{{ $order && $order->id === $o->id ? 'table-primary' : '' }}">
                    <td><strong>{{ $o->batch_no }}</strong>@if($o->batches > 1) <small>({{ $o->batches }} BC batches)</small>@endif</td>
                    @if($station === 'stuffing')
                        <td>{{ $o->mass_item }}</td>
                        <td>{{ $o->item_no }} {{ $o->description }}@if($o->converted_at) <span class="badge badge-warning" title="{{ $o->note }}">changed</span>@endif</td>
                        <td class="text-right">{{ $o->batch_size > 0 ? number_format($o->planned_kg * $o->mass_qty / $o->batch_size, 1) : '-' }}</td>
                        <td class="text-right">{{ $o->input_kg > 0 ? number_format($o->input_kg, 1) : '' }}</td>
                    @else
                        <td>{{ $o->item_no }} {{ $o->description }}@if($o->converted_at) <span class="badge badge-warning" title="{{ $o->note }}">changed</span>@endif</td>
                        <td class="text-right">{{ $o->input_kg > 0 ? number_format($o->input_kg, 1) : '' }}</td>
                        <td class="text-right">{{ $o->output_kg > 0 ? number_format($o->output_kg, 1) : '' }}</td>
                    @endif
                    <td>{{ substr($o->production_date, 0, 10) }}</td>
                    <td>{{ $shifts[$o->shift]['name'] ?? '' }}</td>
                    <td>
                        @if($station === 'stuffing') {{ $o->status === 'stuffed' ? 'Stuffed, can add more' : 'To stuff' }}
                        @else {{ $o->status === 'pending' ? 'Not stuffed yet' : ($o->output_kg > 0 ? 'Being packed' : 'Ready to pack') }} @endif
                    </td>
                    <td>
                        @if($station === 'stuffing' || $o->status === 'stuffed')
                            <a class="btn btn-xs btn-primary" href="{{ route('combined_' . $station, ['order' => $o->id]) }}">Select</a>
                        @endif
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
</div>
@elseif($part === 'shift')
<div class="form-group">
    <label for="shift">Shift</label>
    <select class="form-control" id="shift" name="shift" required>
        @foreach($shifts as $code => $s)
            <option value="{{ $code }}" {{ old('shift', $currentShift) === $code ? 'selected' : '' }}>{{ $s['name'] }} ({{ $s['from'] }}-{{ $s['to'] }})</option>
        @endforeach
    </select>
</div>
@elseif($part === 'convert' && $alternatives->count())
<div class="card">
    <div class="card-header"><h3 class="card-title">Make another product from {{ $order->mass_item }}</h3></div>
    <form class="card-body" action="{{ route('combined_convert', $order->id) }}" method="post">
        @csrf
        <input type="hidden" name="station" value="{{ $station }}">
        <div class="row">
            <div class="col-md-5">
                <select class="form-control select2" name="item_no" required aria-label="New product">
                    <option value="">Select product</option>
                    @foreach($alternatives as $a)
                        <option value="{{ $a->item_no }}" {{ old('item_no') === $a->item_no ? 'selected' : '' }}>{{ $a->item_no }} {{ $a->description }}{{ $a->same_filling ? '' : ' (different filling)' }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-4"><input class="form-control" name="reason" maxlength="150" placeholder="reason" value="{{ old('reason') }}"></div>
            <div class="col-md-3"><button class="btn btn-warning">Change product</button></div>
        </div>
        @if(session('confirmable') && old('item_no'))
            <div class="form-check mt-2 text-danger">
                <input type="checkbox" class="form-check-input" id="convert_confirmed" name="confirmed" value="1" required>
                <label class="form-check-label" for="convert_confirmed">{{ session('confirmable') }}</label>
            </div>
        @endif
    </form>
</div>
@endif
