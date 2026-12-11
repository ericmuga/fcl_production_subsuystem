<div class="form-group">
    <label for="capture_shift">Shift (optional)</label>
    <select class="form-control" id="capture_shift" name="shift">
        <option value="">Not specified</option>
        @foreach(config('combined.shifts') as $code => $details)
        <option value="{{ $code }}" {{ old('shift', '') === $code ? 'selected' : '' }}>{{ $details['name'] }} ({{ $details['from'] }}–{{ $details['to'] }})</option>
        @endforeach
    </select>
</div>
