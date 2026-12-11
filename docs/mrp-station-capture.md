# Planned order capture

Branch `feature/mrp-planned-order-capture` is based on `upgrade/laravel-13`.

Run the new migration before using the screens:

```sh
php artisan migrate
php artisan config:clear
```

The Planned Orders menu opens separate Stuffing, Packing and Chopping stations. Workdate defaults to today and filters the plan's date, rather than the date a weighing was entered. Other dates show a Backdated or Postdated badge. Select an order to open capture; its back link returns to a listing with the station selected. The section filter on the combined listing can be cleared.

Packing plans from BC remain visible even if no combined order exists. They appear under “BC packing plans”, contribute to the status counters, and link to the existing plan weighing screen. The recipe issue is shown alongside the selection link. This preserves legacy recipe exclusions and held/review recipes while keeping pushed plans accessible; plans already represented by a combined order are not repeated.

The four counters at the top use the selected workdate and area, before applying a status filter. Click one to see that status. Stuffing is completed when its input is captured; packing becomes in progress when stuffing has been captured and is completed when the order closes. Cancelled and completed orders remain visible. Closed/cancelled orders reject further capture. Stuffing may accept more input until packing starts, as in the existing flow.

Stuffing and packing share one combined BOM by default (`COMBINED_ORDERS=true`). An explicit environment override is still respected. Existing recipe preparation, plan sync and WMS batch preparation remain prerequisites; this change does not run BC sync or change deployed configuration.

Chopping opens on its planned-order list. Selecting a plan fixes the template before a run starts, and stores the source plan number and workdate on the run. Open runs from the existing interface can be attached explicitly. Posted runs cannot be attached again or receive more weights. Existing weighing, scales and completion calculations are retained. The demand sidebar and unrelated closed-run registry have been removed from the capture window.

Enable “Derive requirements from packing BOMs” on the chopping list to traverse the existing recipe chain from each packing plan. Requirements retain the packing plan number. Explicit active chopping orders for the mass take priority, preventing duplicate requirements. Stuffing requirements already come from the combined packing BOM. Derivation creates WMS requirements, not BC production orders, and does not net stock.

Optional machine readings are saved separately on each capture window. Choices are read from machine-centre operations on the BC production-order routing. Machine, starting and ending values are stored only in `station_meter_readings`; these fields are not added to any BC posting payload. A starting value must match the preceding captured ending value for that machine; choosing a machine suggests it. A later order protects the ending value it already uses. Machines are optional: unavailable routing access leaves normal weighing available. Save readings before closing the order or run.

Validation uses isolated SQLite fixtures and never connects to live WMS or BC:

```sh
php vendor/phpunit/phpunit/phpunit tests/Feature/MrpStationCaptureTest.php
php artisan view:cache
```

Live scale hardware, BC routing access and production SQL Server migration execution require environment validation before rollout.
