{{-- Plan and fulfilment per section: click a slice or a row to go section > item > products. Used on Chopping V2 and Demand per Section. --}}
@php $chopping = $chopping ?? false; @endphp
<div id="demand">
    <div class="card mb-2">
        <div class="card-body py-2 d-flex flex-wrap align-items-center">
            <input type="date" id="dm_date" class="form-control form-control-sm mr-2" style="width:auto" value="{{ $date }}" aria-label="Day">
            <select id="dm_basis" class="form-control form-control-sm mr-2" style="width:auto" aria-label="Plans included"
                title="Due or worked: also the plans of other days worked on this day, at what was left of them in the morning, and all work done on the day">
                <option value="due">Plans due this day</option>
                <option value="worked">Plans due or worked this day</option>
            </select>
            <button type="button" id="dm_plan" class="btn btn-sm btn-primary mr-2"><i class="fas fa-sync"></i> Plan chopping runs</button>
            <a id="dm_excel" class="btn btn-sm btn-outline-success" href="#"><i class="fas fa-file-excel"></i> All levels to Excel</a>
            <small id="dm_message" class="text-muted ml-2" role="status"></small>
        </div>
    </div>

    <div class="mb-2" role="group" aria-label="Sections shown">
        <button type="button" class="btn btn-xs btn-outline-secondary dm-section" data-section="">All</button>
        @foreach(config('combined.sections') as $s)
            <button type="button" class="btn btn-xs btn-outline-secondary dm-section" data-section="{{ $s }}">{{ $s }}</button>
        @endforeach
    </div>

    @if($chopping)
    <div class="card mb-2">
        <div class="card-header py-2"><strong>Stuffing batches waiting for mass</strong>
            <small class="text-muted">combined orders not yet stuffed, due up to this day; short = waiting + stuffed today - chopped today</small></div>
        <div class="card-body p-0 table-responsive" style="max-height: 260px">
            <table class="table table-sm table-hover mb-0">
                <thead><tr><th>Mass</th><th class="text-right">Batches</th><th class="text-right">Waiting kg</th><th class="text-right">Stuffed today kg</th>
                    <th class="text-right">Chopped today kg</th><th class="text-right">Short kg</th><th>Batch numbers</th></tr></thead>
                <tbody id="dm_stuffing"></tbody>
            </table>
        </div>
    </div>
    <div class="card mb-2">
        <div class="card-header py-2"><strong>Planned chopping runs</strong> <small id="dm_runs_summary" class="text-muted"></small></div>
        <div class="card-body p-0 table-responsive" style="max-height: 260px">
            <table class="table table-sm table-hover mb-0">
                <thead><tr><th>Mass</th><th>Recipe</th><th class="text-right">Runs left</th><th class="text-right">Plan kg</th><th class="text-right">Done kg</th><th></th></tr></thead>
                <tbody id="dm_runs"></tbody>
            </table>
        </div>
    </div>
    @endif

    <nav aria-label="Level" class="mb-1"><span id="dm_crumbs"></span></nav>
    <div class="{{ $chopping ? '' : 'row' }}">
        @foreach(['plan' => 'Plan', 'done' => 'Fulfilment'] as $side => $label)
        <div class="{{ $chopping ? '' : 'col-lg-6' }}">
            <div class="card mb-2">
                <div class="card-header py-2"><strong>{{ $label }}</strong> <small class="text-muted" id="dm_{{ $side }}_caption"></small></div>
                <div class="card-body py-2">
                    <div style="position:relative; height:200px"><canvas id="dm_{{ $side }}_chart" role="img" aria-label="{{ $label }} chart; the table below has the same figures"></canvas></div>
                    <div class="table-responsive mt-2"><table id="dm_{{ $side }}_table" class="table table-sm table-hover" width="100%"></table></div>
                </div>
            </div>
        </div>
        @endforeach
    </div>
    <details class="mb-3"><summary><small>Recipe notes (<span id="dm_warning_count">0</span>)</small></summary><ul id="dm_warnings" class="small mb-0"></ul></details>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const chopping = @json($chopping);
    // Fixed colour per section, whatever is filtered or sorted.
    const COLOURS = ['#2a78d6', '#eb6834', '#1baf7a', '#eda100', '#e87ba4', '#008300', '#6250d6', '#e34948'];
    const OTHER = '#8a8984';
    const MAX = 7;
    const fmt = n => Number(n).toLocaleString(undefined, {maximumFractionDigits: 1});
    const charts = {}, tables = {};
    let data = null, path = [];   // [], [section], [section, item]

    // Sections shown (none chosen = all), remembered on this PC. One section opens straight away.
    const STORE = chopping ? 'demand_sections_chopping' : 'demand_sections';
    const known = @json(config('combined.sections'));
    let chosen = [];
    try {
        const asked = new URLSearchParams(location.search).get('section');
        chosen = (asked ? asked.split(',') : JSON.parse(localStorage.getItem(STORE) || '[]')).filter(s => known.includes(s));
    } catch (e) { /* no storage: all sections */ }
    const shown = s => !chosen.length || chosen.includes(s);
    const root = () => chosen.length === 1 ? [chosen[0]] : [];

    const say = (text, bad) => $('#dm_message').text(text).toggleClass('text-danger', !!bad);
    const measured = section => Object.prototype.hasOwnProperty.call(data.done, section);
    const isKg = r => String(r.uom).toUpperCase() === 'KG';

    // Rows of the current level: {key, name, uom, plan, done, colour}; done null = not captured.
    const rows = () => {
        if (path.length === 0) {
            return data.sections.map((s, i) => {
                const items = data.plan.filter(r => r.section === s && isKg(r));
                const codes = new Set(items.map(r => r.item));
                return {key: s, name: s, uom: 'KG', colour: COLOURS[i], plan: items.reduce((t, r) => t + r.qty, 0),
                    done: measured(s) ? Object.entries(data.done[s]).reduce((t, [k, v]) => t + (codes.has(k) ? v : 0), 0) : null};
            }).filter(r => (r.plan > 0 || r.done > 0) && shown(r.name));
        }
        const [section, item] = path;
        const items = data.plan.filter(r => r.section === section);
        if (path.length === 1) {
            return items.map(r => ({key: [r.item, r.location, r.uom].join('|'), name: r.item + ' ' + (r.description || '') + (r.qty ? '' : ' (no plan)'), uom: r.uom, plan: r.qty,
                done: measured(section) ? (data.done[section][r.item] || 0) : null}));
        }
        const r = items.find(x => [x.item, x.location, x.uom].join('|') === item);
        return r ? Object.entries(r.for).map(([p, q]) => ({key: p, name: p, uom: r.uom, plan: q, done: null})) : [];
    };

    const open = row => {
        if (row && row.key !== undefined && path.length < 2) {
            path = path.concat([row.key]);
            render();
        }
    };

    const draw = (side, all) => {
        // Only kg can share a pie; pieces, metres and litres stay in the table.
        let slices = all.filter(r => isKg(r) && r[side] > 0).sort((a, b) => b[side] - a[side]);
        if (path.length === 0) {
            slices = all.filter(r => r[side] > 0);
        } else if (slices.length > MAX + 1) {
            slices = slices.slice(0, MAX).concat([{name: 'Other', colour: OTHER, [side]: slices.slice(MAX).reduce((t, r) => t + r[side], 0)}]);
        }
        const total = slices.reduce((t, r) => t + r[side], 0);
        const none = all.length && all.every(r => r.done === null);
        $('#dm_' + side + '_caption').text(side === 'done' && none
            ? (path.length === 2 ? 'is captured per item, not per product' : 'is not captured for this section yet')
            : (path.length === 0 ? 'kg per section; sections follow one another, so the same kg is in several' : fmt(total) + ' kg'));
        if (charts[side]) {
            charts[side].destroy();
        }
        charts[side] = new Chart(document.getElementById('dm_' + side + '_chart'), {
            type: 'doughnut',
            data: {
                labels: slices.map(r => r.name.length > 30 ? r.name.slice(0, 29) + '…' : r.name),
                datasets: [{data: slices.map(r => r[side]), borderWidth: 2, borderColor: '#ffffff',
                    backgroundColor: slices.map((r, i) => r.colour || COLOURS[i])}],
            },
            options: {
                maintainAspectRatio: false, cutoutPercentage: 55, animation: {duration: 250},
                legend: {position: 'right', labels: {boxWidth: 12, fontColor: '#343a40'}},
                tooltips: {callbacks: {label: (t, d) => d.labels[t.index] + ': ' + fmt(d.datasets[0].data[t.index]) + ' kg ('
                    + fmt(100 * d.datasets[0].data[t.index] / total) + '%)'}},
                onClick: (e, hit) => hit.length && open(slices[hit[0]._index]),
                onHover: (e, hit) => { e.target.style.cursor = hit.length && path.length < 2 ? 'pointer' : 'default'; },
            },
        });
    };

    const table = (side, all) => {
        const id = '#dm_' + side + '_table';
        if (tables[side]) {
            tables[side].destroy();
            $(id).empty();
        }
        const text = $.fn.dataTable.render.text();
        const number = (v, type) => type === 'display' ? (v === null ? 'not captured' : fmt(v)) : (v === null ? -1 : v);
        const name = path.length === 0 ? 'Section' : (path.length === 1 ? 'Item' : 'For product');
        const columns = [{title: name, data: 'name', render: text}, {title: 'UOM', data: 'uom', render: text},
            {title: 'Plan', data: 'plan', className: 'text-right', render: number}];
        if (side === 'done') {
            columns.push({title: 'Done', data: 'done', className: 'text-right', render: number},
                {title: '%', data: null, className: 'text-right', render: (d, type, r) => r.done === null || !r.plan ? (type === 'display' ? '' : -1)
                    : (type === 'display' ? Math.round(100 * r.done / r.plan) + '%' : r.done / r.plan)});
        }
        const heading = (side === 'plan' ? 'Plan' : 'Fulfilment') + ' ' + data.date + (data.basis === 'worked' ? ' (due or worked)' : '') + ' ' + label().join(' - ');
        tables[side] = $(id).DataTable({
            data: all, columns: columns, pageLength: 8, lengthChange: false, autoWidth: false,
            order: path.length === 0 ? [] : [[2, 'desc']], dom: 'Bfrtip',
            buttons: [{extend: 'excelHtml5', className: 'btn-sm', title: heading},
                {extend: 'pdfHtml5', className: 'btn-sm', title: heading, orientation: 'landscape'}],
            createdRow: tr => { if (path.length < 2) { $(tr).css('cursor', 'pointer').attr('tabindex', 0); } },
        });
        $(id).off('.demand').on('click.demand keydown.demand', 'tbody tr', function (e) {
            if (e.type === 'click' || e.key === 'Enter') {
                open(tables[side].row(this).data());
            }
        });
    };

    const label = () => [chosen.length > 1 ? known.filter(shown).join(' and ') : 'All sections'].concat(path.map((p, i) => i === 0 ? p : p.split('|')[0]));

    const choose = () => {
        $('.dm-section').each(function () {
            const s = $(this).data('section');
            const on = s ? chosen.includes(s) : !chosen.length;
            $(this).toggleClass('btn-primary', on).toggleClass('btn-outline-secondary', !on).attr('aria-pressed', on);
        });
        $('#dm_excel').attr('href', @json(route('combined_demand_export')) + '?date=' + $('#dm_date').val() + '&basis=' + $('#dm_basis').val()
            + (chosen.length ? '&sections=' + encodeURIComponent(chosen.join(',')) : ''));
    };

    $('.dm-section').on('click', function () {
        const s = $(this).data('section');
        chosen = !s ? [] : (chosen.includes(s) ? chosen.filter(x => x !== s) : chosen.concat([s]));
        try { localStorage.setItem(STORE, JSON.stringify(chosen)); } catch (e) { /* not remembered */ }
        path = root();
        choose();
        if (data) {
            render();
        }
    });

    const crumbs = () => {
        const $c = $('#dm_crumbs').empty();
        label().forEach((text, i, all) => {
            if (i < root().length) {
                return;   // one section chosen: there is no "All sections" to go back to
            }
            if (i > root().length) {
                $c.append(' / ');
            }
            $c.append(i === all.length - 1 ? $('<strong>').text(text)
                : $('<a href="#">').text(text).on('click', e => { e.preventDefault(); path = path.slice(0, i); render(); }));
        });
    };

    const render = () => {
        const all = rows();
        crumbs();
        ['plan', 'done'].forEach(side => { draw(side, all); table(side, all); });
    };

    const runs = () => {
        if (!chopping) {
            return;
        }
        const groups = {};
        data.runs.forEach(r => {
            const g = groups[r.mass_item] = groups[r.mass_item] || {mass: r.mass_item, template: r.template_no, left: 0, plan: 0, done: 0, open: []};
            g.template = r.status === 'pending' ? r.template_no : g.template;
            g.left += r.status === 'pending' ? 1 : 0;
            g.plan += Number(r.planned_kg);
            g.done += r.status === 'done' ? Number(r.actual_kg) : 0;
            if (r.status === 'started') {
                g.open.push(r.chopping_id);
            }
        });
        const $b = $('#dm_runs').empty();
        Object.values(groups).forEach(g => {
            const $tr = $('<tr>').append($('<td>').text(g.mass), $('<td>').text(g.template || 'no template'),
                $('<td class="text-right">').text(g.left), $('<td class="text-right">').text(fmt(g.plan)), $('<td class="text-right">').text(fmt(g.done)));
            const $act = $('<td>');
            g.open.forEach(id => $act.append($('<span class="badge badge-info mr-1">').text(id + ' open')));
            if (g.left && g.template) {
                $act.append($('<button type="button" class="btn btn-xs btn-success">').text('Select').on('click', () => {
                    // The run itself is started with the button the operators already use.
                    const option = $('#template_no option').filter((i, o) => o.value.split('-')[0] === g.template).first();
                    if (!option.length) {
                        say('Recipe ' + g.template + ' is not in the recipe list.', true);
                        return;
                    }
                    $('#template_no').val(option.val()).trigger('change');
                    say(g.template + ' selected: press Start Chopping Run.');
                }));
            }
            $b.append($tr.append($act));
        });
        if (!data.runs.length) {
            $b.append('<tr><td colspan="6" class="text-muted">No runs planned for this day. Press Plan chopping runs.</td></tr>');
        }
        $('#dm_runs_summary').text(data.runs.filter(r => r.status === 'pending').length + ' left of ' + data.runs.length);
    };

    // Stuffing batches as demand on chopping (read only).
    const stuffing = () => {
        if (!chopping) {
            return;
        }
        const $b = $('#dm_stuffing').empty();
        (data.stuffing || []).forEach(s => {
            $b.append($('<tr>').toggleClass('table-warning', s.short_kg > 0.5).append(
                $('<td>').text(s.mass + ' ' + (s.description || '')), $('<td class="text-right">').text(s.waiting),
                $('<td class="text-right">').text(fmt(s.waiting_kg)), $('<td class="text-right">').text(fmt(s.stuffed_kg)),
                $('<td class="text-right">').text(fmt(s.chopped_kg)), $('<td class="text-right font-weight-bold">').text(fmt(s.short_kg)),
                $('<td class="small">').text(s.batches.join(', '))));
        });
        if (!(data.stuffing || []).length) {
            $b.append('<tr><td colspan="7" class="text-muted">No stuffing batches waiting for this day.</td></tr>');
        }
    };

    // Batch size of a planned run that is open now, for the Complete Chopping Run window.
    window.plannedBatchSize = id => {
        const r = data && data.runs.find(x => x.chopping_id === id && x.status === 'started' && Number(x.planned_kg) > 0);
        return r ? r.batch_size : null;
    };

    window.loadDemand = () => {
        const date = $('#dm_date').val();
        choose();
        return axios.get(@json(route('combined_demand_data')), {params: {date: date, basis: $('#dm_basis').val()}}).then(res => {
            data = res.data;
            $('#dm_warning_count').text(data.warnings.length);
            $('#dm_warnings').empty().append(data.warnings.map(w => $('<li>').text(w)));
            if (!path.length) {
                path = root();
            }
            if (!data.plan.length) {
                say(data.basis === 'worked' ? 'No BC plans of packed items due or worked on this day.' : 'No BC plans of packed items for this day.');
            }
            render();
            runs();
            stuffing();
        }).catch(() => say('The demand could not be loaded. Try again.', true));
    };

    // Plans included, remembered on this PC (?basis=worked in the address wins).
    const BASIS = chopping ? 'demand_basis_chopping' : 'demand_basis';
    try {
        const b = new URLSearchParams(location.search).get('basis') || localStorage.getItem(BASIS);
        $('#dm_basis').val(b === 'worked' ? 'worked' : 'due');
    } catch (e) { /* no storage: due this day */ }
    $('#dm_basis').on('change', function () {
        try { localStorage.setItem(BASIS, this.value); } catch (e) { /* not remembered */ }
        path = root(); say(''); window.loadDemand();
    });
    $('#dm_date').on('change', () => { path = root(); say(''); window.loadDemand(); });
    $('#dm_plan').on('click', function () {
        const $btn = $(this).prop('disabled', true);
        axios.post(@json(route('combined_plan_chopping')), {date: $('#dm_date').val()}, {headers: {'X-CSRF-TOKEN': @json(csrf_token())}})
            .then(res => window.loadDemand().then(() => say(res.data.message)))
            .catch(() => say('The chopping runs could not be planned. Try again.', true))
            .finally(() => $btn.prop('disabled', false));
    });
    window.loadDemand();
});
</script>
