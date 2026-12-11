@if(session('upstream_message'))<div class="alert alert-success">{{ session('upstream_message') }}</div>@endif
<form class="form-inline mb-3" method="post" action="{{ route('upstream_generate', $generationProcess) }}">
@csrf
<input type="hidden" name="workdate" value="{{ $generationDate }}">
@if($generationProcess === 'chopping')
<label class="mr-2">Batches per chopping run</label><select class="form-control mr-2" name="batches_per_run">
@foreach([1, 2, 3, 4] as $n)<option value="{{ $n }}" {{ $n === 2 ? 'selected' : '' }}>{{ $n }} × 80 kg ({{ $n * 80 }} kg nominal)</option>@endforeach
</select>
@endif
<button class="btn btn-outline-primary">Generate {{ $generationProcess }} orders from {{ $generationProcess === 'stuffing' ? 'packing' : 'stuffing' }}</button>
</form>
