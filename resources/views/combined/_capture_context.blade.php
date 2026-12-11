<p><a href="{{ route('combined_orders', ['workdate' => $filter['workdate'], 'step' => $station]) }}">Back to planned orders — {{ ucfirst($station) }}</a></p>
@if(in_array($order->status, ['closed', 'cancelled']))
<div class="alert alert-info">This order is {{ $order->status }}. Capture is read only.</div>
@endif
