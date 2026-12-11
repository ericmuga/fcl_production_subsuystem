@component('combined._stats_accordion', ['statsId' => 'chopping-statistics'])
<div class="d-flex flex-wrap">
@foreach(['planned' => 'Planned', 'in_progress' => 'In progress', 'completed' => 'Completed', 'cancelled' => 'Cancelled'] as $s => $label)
<a class="btn {{ $status === $s ? 'btn-primary' : 'btn-outline-primary' }} mr-2" href="{{ route('chopping_orders', ['workdate' => $workdate, 'derive' => (int) $derive, 'status' => $s]) }}">{{ $label }} <strong>{{ $stats[$s] ?? 0 }}</strong></a>
@endforeach
</div>
@endcomponent
