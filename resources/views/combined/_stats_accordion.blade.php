<div class="accordion mrp-statistics mb-3" id="{{ $statsId }}-accordion">
    <div class="card mb-0">
        <div class="card-header p-0" id="{{ $statsId }}-heading">
            <button type="button" class="btn mrp-stats-toggle {{ ($expanded ?? false) ? '' : 'collapsed' }}" data-toggle="collapse" data-target="#{{ $statsId }}"
                aria-expanded="{{ ($expanded ?? false) ? 'true' : 'false' }}" aria-controls="{{ $statsId }}">{{ $statsTitle ?? 'Plan statistics' }}</button>
        </div>
        <div id="{{ $statsId }}" class="collapse{{ ($expanded ?? false) ? ' show' : '' }}" aria-labelledby="{{ $statsId }}-heading" data-parent="#{{ $statsId }}-accordion">
            <div class="card-body">{{ $slot }}</div>
        </div>
    </div>
</div>
