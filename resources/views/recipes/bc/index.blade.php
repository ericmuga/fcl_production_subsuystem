@extends('layouts.sausage_master')

@section('content-header')
<div class="container-fluid">
    <div class="row mb-2">
        <div class="col-sm-12">
            <h1 class="m-0">{{ $title }} | <small>read-only copy of the recipes BC uses</small></h1>
        </div>
    </div>
</div>
@endsection

@section('content')
@php
    $query = array_filter($filters);
    $switchTo = fn($view) => route('bc_recipes', array_merge($query, ['view' => $view]));
@endphp

<div class="col-md-12">
    <div class="alert {{ $refresh ? 'alert-info' : 'alert-warning' }} d-flex justify-content-between align-items-center flex-wrap">
        <div>
            @if($refresh)
                Copied from <strong>{{ $refresh->source }}</strong>
                on <strong>{{ \Carbon\Carbon::parse($refresh->refreshed_at)->format('d M Y H:i') }}</strong>
                @if($refresh->refreshed_by) by {{ $refresh->refreshed_by }} @endif
                &mdash; {{ number_format($refresh->recipes) }} recipes, {{ number_format($refresh->boms) }} BOMs,
                {{ number_format($refresh->lines) }} lines.
                Changes made in BC since then are not shown until the next refresh.
            @else
                Nothing has been copied from BC yet. @if($admin) Press <strong>Refresh from BC</strong>. @else Ask an administrator to refresh it. @endif
            @endif
        </div>
        @if($admin)
            <div class="mt-1">
                <form action="{{ route('bc_recipes_refresh', $query) }}" method="POST" class="d-inline"
                      onsubmit="this.querySelector('button').disabled = true; this.querySelector('button').innerHTML = 'Refreshing...';">
                    @csrf
                    <button type="submit" class="btn btn-primary btn-sm"><i class="fas fa-sync"></i> Refresh from BC</button>
                </form>
                <a href="{{ route('bc_recipes_export', $query) }}" class="btn btn-success btn-sm">
                    <i class="fas fa-file-excel"></i> Download Excel
                </a>
            </div>
        @endif
    </div>
</div>

<div class="card m-3">
    <div class="card-header">
        <ul class="nav nav-pills">
            <li class="nav-item"><a class="nav-link py-1 {{ $filters['view'] === 'recipes' ? 'active' : '' }}" href="{{ $switchTo('recipes') }}">Recipes</a></li>
            <li class="nav-item"><a class="nav-link py-1 {{ $filters['view'] === 'lines' ? 'active' : '' }}" href="{{ $switchTo('lines') }}">Lines</a></li>
        </ul>
    </div>
    <div class="card-body">
        <form method="GET" action="{{ route('bc_recipes') }}" class="mb-3">
            <input type="hidden" name="view" value="{{ $filters['view'] }}">
            <div class="row">
                <div class="col-md-3 form-group">
                    <label for="f_item" class="small mb-1">Item or BOM</label>
                    <input type="text" class="form-control form-control-sm" id="f_item" name="item" value="{{ $filters['item'] }}" placeholder="no. or description contains...">
                </div>
                <div class="col-md-3 form-group">
                    <label for="f_component" class="small mb-1">Has component</label>
                    <input type="text" class="form-control form-control-sm" id="f_component" name="component" value="{{ $filters['component'] }}" placeholder="no. or description contains...">
                </div>
                <div class="col-md-2 form-group">
                    <label for="f_location" class="small mb-1">BOM for location</label>
                    <select class="form-control form-control-sm" id="f_location" name="location">
                        <option value="">All</option>
                        <option value="-" @if($filters['location'] === '-') selected @endif>Item card (no SKU BOM)</option>
                        @foreach($locations as $location)
                            <option value="{{ $location }}" @if($filters['location'] === $location) selected @endif>{{ $location }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-2 form-group">
                    <label for="f_version" class="small mb-1">Version in use</label>
                    <select class="form-control form-control-sm" id="f_version" name="version">
                        <option value="">All</option>
                        <option value="COMBINED" @if($filters['version'] === 'COMBINED') selected @endif>COMBINED</option>
                        <option value="any" @if($filters['version'] === 'any') selected @endif>Any version</option>
                        <option value="base" @if($filters['version'] === 'base') selected @endif>The BOM itself (no version)</option>
                    </select>
                </div>
                <div class="col-md-2 form-group">
                    <label for="f_status" class="small mb-1">Certified</label>
                    <select class="form-control form-control-sm" id="f_status" name="status">
                        <option value="">All</option>
                        <option value="certified" @if($filters['status'] === 'certified') selected @endif>Certified</option>
                        <option value="not" @if($filters['status'] === 'not') selected @endif>Not certified (BC can't use it)</option>
                    </select>
                </div>
                <div class="col-md-2 form-group">
                    <label for="f_repl" class="small mb-1">Replenishment</label>
                    <select class="form-control form-control-sm" id="f_repl" name="replenishment">
                        <option value="">All</option>
                        @foreach($replenishments as $r)
                            <option value="{{ $r }}" @if($filters['replenishment'] === $r) selected @endif>{{ $r }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-2 form-group d-flex align-items-end">
                    <button type="submit" class="btn btn-primary btn-sm mr-2"><i class="fas fa-search"></i> Filter</button>
                    @if(array_filter(\Illuminate\Support\Arr::except($filters, 'view')))
                        <a href="{{ route('bc_recipes', ['view' => $filters['view']]) }}" class="small">Clear</a>
                    @endif
                </div>
            </div>
        </form>

        <p class="small text-muted mb-2">
            {{ number_format($rows->total()) }} {{ $filters['view'] === 'lines' ? 'lines' : 'recipes' }}.
            A blank location means the item card's BOM, used wherever the item has no stockkeeping unit with its own BOM.
            The version is the one BC uses today: the latest certified version that has started, otherwise the BOM itself.
            @if($admin) The download has the filtered recipes and their lines. @endif
        </p>

        <div class="table-responsive">
            @if($filters['view'] === 'recipes')
                <table class="table table-sm table-striped table-bordered table-hover">
                    <thead><tr>
                        <th>Item</th><th>Description</th><th>Location</th><th>Variant</th><th>Replenishment</th>
                        <th>BOM</th><th>Version</th><th>Starting</th><th>Unit</th><th>Status</th><th class="text-right">Lines</th>
                    </tr></thead>
                    <tbody>
                    @forelse($rows as $r)
                        @php $certified = $r->version_code !== '' || $r->bom_status === 'Certified'; @endphp
                        <tr>
                            <td>{{ $r->item_no }} @if($r->item_blocked)<span class="badge badge-secondary">Blocked</span>@endif</td>
                            <td>{{ $r->item_description }}</td>
                            <td>{{ $r->location_code !== '' ? $r->location_code : 'Item card' }}</td>
                            <td>{{ $r->variant_code }}</td>
                            <td>{{ $r->replenishment }}</td>
                            <td>{{ $r->bom_no }}</td>
                            <td>@if($r->version_code !== '')<span class="badge {{ $r->version_code === 'COMBINED' ? 'badge-primary' : 'badge-info' }}">{{ $r->version_code }}</span>@else &mdash; @endif</td>
                            <td>{{ $r->starting_date ? \Carbon\Carbon::parse($r->starting_date)->format('d/m/Y') : '' }}</td>
                            <td>{{ $r->unit_of_measure }}</td>
                            <td>@if($certified) Certified @else <span class="text-danger">{{ $r->bom_status ?? 'Missing' }}</span> @endif</td>
                            <td class="text-right">
                                <a href="{{ route('bc_recipes', ['view' => 'lines', 'item' => $r->item_no, 'location' => $r->location_code !== '' ? $r->location_code : '-']) }}">{{ $r->line_count }}</a>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="11" class="text-center text-muted">No recipes match.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            @else
                <table class="table table-sm table-striped table-bordered table-hover">
                    <thead><tr>
                        <th>Item</th><th>Location</th><th>BOM</th><th>Version</th><th class="text-right">Line</th><th>Type</th>
                        <th>Component</th><th>Description</th><th class="text-right">Quantity per</th><th>Unit</th><th>Per BOM unit</th>
                        <th>Line location</th><th>Routing link</th>
                    </tr></thead>
                    <tbody>
                    @forelse($rows as $l)
                        <tr>
                            <td title="{{ $l->item_description }}">{{ $l->item_no }}</td>
                            <td>{{ $l->item_location !== '' ? $l->item_location : 'Item card' }}</td>
                            <td>{{ $l->bom_no }}</td>
                            <td>{{ $l->version_code }}</td>
                            <td class="text-right">{{ $l->line_no }}</td>
                            <td>{{ $l->type }}</td>
                            <td>{{ $l->component_no }}</td>
                            <td>{{ $l->description }}</td>
                            <td class="text-right">{{ rtrim(rtrim(number_format((float) $l->quantity_per, 5, '.', ','), '0'), '.') }}</td>
                            <td>{{ $l->unit_of_measure }}</td>
                            <td>{{ $l->bom_unit }}</td>
                            <td>{{ $l->location_code }}</td>
                            <td>{{ $l->routing_link_code }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="13" class="text-center text-muted">No lines match.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            @endif
        </div>
        {{ $rows->links() }}
    </div>
</div>
@endsection
