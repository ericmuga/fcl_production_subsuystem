@if($packingPlans->isNotEmpty())
<div class="card"><div class="card-header"><h3 class="card-title">BC packing plans</h3></div>
<div class="card-body table-responsive"><table class="table table-sm table-striped">
<thead><tr><th>Plan</th><th>Product</th><th>Workdate</th><th>Planned quantity</th><th>Batches</th><th>Status</th><th></th></tr></thead>
<tbody>@foreach($packingPlans as $p)<tr>
<td>{{ $p->plan_no }}</td><td>{{ $p->item_no }} {{ $p->description }}</td><td>{{ substr($p->plan_date, 0, 10) }}</td>
<td>{{ number_format($p->planned_qty, 3) }} {{ $p->uom }}</td><td>{{ $p->batch_count }}</td><td>{{ ucfirst(str_replace('_', ' ', $p->capture_state)) }}</td>
<td><a class="btn btn-primary btn-sm" href="{{ route($p->section === 'High Care' ? 'planned_orders_weigh' : 'sausage_idt', ['plan' => $p->plan_no, 'date' => substr($p->plan_date, 0, 10), 'section' => ($p->section ?: 'Sausage').':Packing']) }}">Select plan</a>
<small class="d-block text-muted">Combined capture unavailable: {{ $p->capture_note }}</small></td>
</tr>@endforeach</tbody></table></div></div>
@endif
