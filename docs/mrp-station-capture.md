# Planned order capture

Branch `feature/mrp-planned-order-capture` is based on `upgrade/laravel-13`.

Run the new migration before using the screens:

```sh
php artisan migrate
php artisan config:clear
```

The Planned Orders menu opens separate Stuffing, Packing and Chopping stations. Workdate defaults to today and filters the plan's date, rather than the date a weighing was entered. Other dates show a Backdated or Postdated badge. Select an order to open capture; its back link returns to a listing with the station selected. The section filter on the combined listing can be cleared.

Sausage packing plans open the existing `/sausage/create-idt` transfer form with the selected plan. Choose the incoming stuffing batches belonging to it, then use the existing crate, piece and transfer fields. One or several local batches can be packed in the same entry; two ready 80 kg batches are selected by default. Combined orders already contain their selected BC batch group and are captured one combined order at a time. High Care retains its existing capture route.

Saving completes the selected incoming stuffing orders and their WMS batch statuses by default. Tick “More transfers to come” for a partial entry that keeps them open. The product, batch ownership and weight are checked on the server; output weight is recalculated from crate counts and item unit weight. The selected incoming batch references remain linked to the saved transfer, and posted batches cannot be reused. The registry on a planned packing form shows that plan's transfers.

The four counters at the top use the selected workdate before applying a status filter. Click one to see that status. Stuffing input is received once; the shared production order remains open until its packing transfer completes it. Cancelled and completed orders remain visible and reject further capture.

Stuffing and packing share one combined BOM by default (`COMBINED_ORDERS=true`). An explicit environment override is still respected. The new migration defaults an existing one-batch grouping to two batches; the existing combination controls can still change this. Started orders keep their grouping. Existing recipe preparation, plan sync and WMS batch preparation remain prerequisites.

Chopping opens on its planned-order list. Selecting a plan fixes the template before a run starts, and stores the source plan number and workdate on the run. Open runs from the existing interface can be attached explicitly. Posted runs cannot be attached again or receive more weights. Existing weighing, scales and completion calculations are retained. The demand sidebar and unrelated closed-run registry have been removed from the capture window.

On Stuffing, “Generate stuffing orders from packing” creates local requirements for the workdate from BC packing batches not already owned by a combined order. Each BC batch stays individually selectable. Choose one or multiple compatible batches to weigh together; the weighing is allocated against their remaining planned quantities. Repeating generation does not duplicate orders. Structurally validated recipes with a legacy generator exclusion may supply these local requirements; held/review recipes remain unavailable.

On Chopping, “Generate chopping orders from stuffing” creates linked chopping requirements from those stuffing orders and existing combined stuffing orders. The default is two 80 kg batches, 160 kg nominal; actual quantities follow the source plan. The grouping can be changed before generation. Every run carries the generated requirement ID, parent packing plan and original BC batch references. Generation and the new local order records do not publish new production orders to BC or net against stock. Existing combined-order publishing is retained.

Completed chopping output is received on the existing **Receive IDT → Stuffing** window, `/sausage/stuffing-weights`. Its normal entry point lists unreceived completed runs across workdates, with their dates labelled; choosing a workdate filters that list. “Receive in stuffing” loads the existing form with the mass, plan, and current stuffing batch IDs. The former standalone stuffing capture route redirects here. Closing a linked chopping run also leads directly to this window.

Each receipt links the selected completed chopping order once to its forward stuffing batch IDs and IDT entries. Select all batches covered by that receipt and weigh them together. Actual receipts may differ from the planned target, but cannot exceed the run's unreceived output; the original planned quantities are retained. Once received, the order moves out of Available into Linked / Received, even if an unallocated quantity remains. Both the chopping order and stuffing batch IDs reject further receipts. Chopping screens always show the original planned quantity, including after completion.

The normal `/sausage/create-idt` entry point starts with workdate (today by default), then unlinked stuffed orders ready for packing. Selecting the registered batch IDs loads the usual IDT transfer form. Posting records the transfer and completes the production order by default. Pending stuffing receipt, Completed and Cancelled remain available as status filters for inspection. The optional machine panel is visible on the normal entry point; routing choices load after an existing order is selected.

Linked orders appear in separate accordion lists showing the forward stuffing order/batch IDs or packing/IDT reference. A stuffing batch can link to one forward packing group only. “More transfers” keeps that exact group open; use “Continue existing packing order” from the linked list. The original active batch selection cannot be replaced or linked a second time. A final transfer closes the order and leaves its history read only. Legacy manual issue/edit routes also protect known linked orders. Despatch receipt uses an atomic unreceived-only update so an IDT cannot be received twice.

`station_order_links` has a unique key on stage, source kind and source ID, in addition to transaction locks. The migration registers previous receipts, chopping requirements and packing transfers as already linked without deleting captures or changing recorded quantities. New generation rechecks parent ownership after locking the plan, preventing overlapping chopping requirements.

Optional machine readings are saved separately on each capture window. Choices are read from machine-centre operations on the BC production-order routing. Machine, starting and ending values are stored only in `station_meter_readings`; these fields are not added to any BC posting payload. A starting value must match the preceding captured ending value for that machine; choosing a machine suggests it. A later order protects the ending value it already uses. Machines are optional: unavailable routing access leaves normal weighing available. Save readings before closing the order or run.

Shift selection is optional on stuffing, the planned sausage IDT form and chopping. Day and Night come from `combined.shifts`; “Not specified” leaves the field empty. Transfer entries retain their selected shift in `idt_transfers.shift`, and chopping runs in `choppings.shift`. Existing combined weighing records retain the capture shift too.

Plan statistics and weighed-entry lists use collapsed accordion panels. Workdate and incoming-batch selection remain visible. Capture cards stack on phone/tablet widths, and navigation collapses before its contents overflow. Opening an entry panel recalculates table widths. Responsive browser checks cover packing, stuffing and chopping at 320, 390, 768 and 1280 pixels, with panels both collapsed and expanded.

Validation uses isolated SQLite fixtures and never connects to live WMS or BC:

```sh
php vendor/phpunit/phpunit/phpunit tests/Feature/MrpStationCaptureTest.php
php artisan view:cache
```

Live scale hardware, BC routing access and production SQL Server migration execution require environment validation before rollout.
