<div class="card"><div class="card-body">
    <strong>Workdate {{ $filter['workdate'] }}</strong>
    @if($filter['workdate'] < today()->toDateString()) <span class="badge badge-warning">Backdated order</span>
    @elseif($filter['workdate'] > today()->toDateString()) <span class="badge badge-info">Postdated order</span> @endif
    <div class="d-flex flex-wrap mt-2">
    @foreach(['planned' => 'Planned', 'in_progress' => 'In progress', 'completed' => 'Completed', 'cancelled' => 'Cancelled'] as $state => $label)
        <a class="btn {{ $filter['status'] === $state ? 'btn-primary' : 'btn-outline-primary' }} mr-2 mb-2"
           href="{{ route('combined_'.$station, ['workdate' => $filter['workdate'], 'area' => $filter['area'], 'status' => $state]) }}">{{ $label }} <strong>{{ $filter['stats'][$state] }}</strong></a>
    @endforeach
    <a class="btn btn-link" href="{{ route('combined_'.$station, ['workdate' => $filter['workdate'], 'area' => $filter['area']]) }}">All statuses</a>
    <a class="btn btn-link" href="{{ route('chopping_orders', ['workdate' => $filter['workdate'], 'derive' => 1]) }}">Derive chopping requirements from packing BOMs</a>
    </div>
</div></div>
