<?php

/*
|--------------------------------------------------------------------------
| Combined production orders (stuffing -> packing as ONE order)
|--------------------------------------------------------------------------
| See docs/combined-production-orders.md. Off by default: nothing changes on the floor until COMBINED_ORDERS=true.
*/

return [
    'enabled' => (bool) env('COMBINED_ORDERS', false),

    // Recipe table the combined recipes are built from. Default: the table stuffing orders are generated from today.
    'source_table' => env('COMBINED_RECIPE_SOURCE', env('PRODUCTION_ORDERS_RECIPE_TABLE', env('RECIPE_DATA_TABLE', 'RecipeData'))),

    // Processes folded into the packing recipe. A chain must contain one of trigger_processes: its mass is what the
    // stuffing station weighs. Chopping is not folded: the mass stays a stocked item.
    'fold_processes' => ['Stuffing', 'Filling', 'Smoking', 'Cooking', 'Slicing'],
    'trigger_processes' => ['Stuffing', 'Filling'],

    // Shifts offered on both stations; the one covering the current time is preselected. May cross midnight.
    'shifts' => [
        'DAY' => ['name' => 'Day', 'from' => '06:00', 'to' => '18:00'],
        'NIGHT' => ['name' => 'Night', 'from' => '18:00', 'to' => '06:00'],
    ],

    // Areas the stations can be limited to, by the location packing draws the product from.
    'areas' => ['Sausage' => ['2055'], 'High Care' => ['2500', '2595']],

    // Dispatch locations whose transfer records the output.
    'dispatch_locations' => ['3535', '3600'],

    // Pending orders are made for plans due from days_back days ago to days_ahead days ahead.
    'days_back' => (int) env('COMBINED_DAYS_BACK', 7),
    'days_ahead' => (int) env('COMBINED_DAYS_AHEAD', 7),

    // A batch number repeats every year: dispatch only looks back this many days for its order.
    'match_days' => (int) env('COMBINED_MATCH_DAYS', 10),

    // Output above input by more than this (kg) needs a confirmation at the packing station (never blocked).
    'output_tolerance_kg' => (float) env('COMBINED_OUTPUT_TOLERANCE_KG', 0.5),

    // Ask BC to close the plan once every batch of it is closed in WMS.
    'close_plan_when_done' => (bool) env('COMBINED_CLOSE_PLAN', true),

    /*
    | Demand per section: the day's packing plans are broken down through the recipes to butchery meat and dry materials.
    | Planned (firm planned) orders count too, so chopping can be prepared before release.
    */
    'demand_statuses' => ['firm_planned', 'released', 'open', 'closing', 'closed'],
    'section_by_process' => [
        'Packing' => 'Packing', 'Stuffing' => 'Stuffing', 'Filling' => 'Stuffing', 'Chopping' => 'Chopping',
        'Semi Lean Veg Emul Ln/Beef Mix' => 'Chopping', 'Mincing' => 'Mincing', 'Mince Leg for Ref Pork AlT 1' => 'Mincing',
        'Spice premixing' => 'Spices', 'Salt-Mixture' => 'Spices', 'Spicing' => 'Spices',
    ],
    // Any other process (smoking, cooking, slicing, curing ...)
    'section_default' => 'High Care',
    // Meat drawn from these locations is butchery demand and is not broken down further (the butchery step comes next).
    'butchery_locations' => ['1570', '1020'],
    'utility_items' => ['G8900', 'G8901'],              // water and ice: left out of the demand
    // Fixed order = fixed chart colours.
    'sections' => ['Packing', 'Stuffing', 'High Care', 'Chopping', 'Mincing', 'Spices', 'Butchery', 'Dry materials'],

    // A full chopping run is this many recipe batches (Chopping V2 doubles the template; a full run weighs about 160 kg).
    'chopping_batches_per_run' => 2,

    /*
    | Selections (stuffing products, Chopping V2 templates) leave out what no packing recipe leads from. These templates
    | have no packing recipe either, but were run in November 2026: they stay until their recipes are completed.
    */
    'keep_templates' => [
        '1230M32', // Mix for Pork Brawn (G2234), 104 runs
        '1230K67', // Bratwurst with Herbs Mix (G2259), 21 runs
        '1230L95', // Mix for Non-Spicy Russian (G2179), 12 runs
        '1230M85', // Cooked Beef Bacon Mix (G22821), 4 runs
        '1230E08', // Spice Mix for Bratwurst (G2104), 1 run
        '1230G32', // All Beef Semi-Lean Emulsion Mix (G2163), 1 run
        '1230G45', // S-Lean Veg Emulsion, Poultry Smokies (G2171), 1 run
        '1230N19', // Fill Boerewors 700 gms (G2348), 1 run
    ],

    // Largest multiple the combine function accepts (2 = two 80 kg batches per order).
    'max_multiple' => 10,
];
