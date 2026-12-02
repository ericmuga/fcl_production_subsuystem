# Combined production orders (stuffing to packing) and the chopping plan

One production order covers stuffing to packing. The stuffing station records the input, the packing station records the
output with the transfer to dispatch, and closing it sends the order to BC. Everything is off until `COMBINED_ORDERS=true`.

## Flow

1. A BC plan for a packed item is released and pushed. Its free batches become **pending** orders (`WC<id>`), numbered
   as on the floor: day + month letter + running number per mass (`30L14`). Numbers typed on the old screen are skipped.
   Both stations list them.
2. **Stuffing station** (`/combined/stuffing`): weigh the mass. It is saved to `idt_transfers` as today and the order is
   **stuffed**. Order lines are a preview: no plan no. or transaction id, so they are not sent or counted as produced.
   A batch made on another day than planned takes that day's number.
3. **Packing station** (`/combined/packing`): same crate fields as the despatch IDT. It writes the `idt_transfers` line.
   *Save, more to come* keeps the order open; *Save and close order* closes it and sends it to BC. The sausage despatch
   IDT screen does the same when batch **and** product match a stuffed order (tick *More transfers to come* to keep it open).
4. Closing rebuilds the lines: mass and casings from the weighed input, packaging from the packed weight. Local (3535)
   and export (3600) are packed differently, so an order sent to both gives two BC postings (`WC12`, `WC12-2`) that
   share the input. When the last batch of a plan closes, WMS asks BC to close the plan (`COMBINED_CLOSE_PLAN`).

Output above input asks for a confirmation and never blocks at the packing station; the despatch IDT screen does not ask.

| Need | Where |
|---|---|
| Mark the shift | On both stations, or tick orders on **Orders, Shifts & Batches** (`/combined`). Shifts are in `config/combined.php`. The shift stays in WMS: BC staging has no field for it. |
| Make another product from the same mass | *Change product* on either station, until packing starts. A different filling (casing) after stuffing needs a confirmation. The first plan's batch goes back to pending. The order takes over the new product's next pending order, or goes to BC without a plan. |
| Combine batches | *Combine batches* on `/combined`: 2 makes 160 kg orders from 80 kg batches, for all orders not started. BC's batches are unchanged, so set it back to 1 at any time. An order covering several BC batches is netted on the plan, not on a batch. |

Each section sees only its own work, although both use the same order:

| Screen | Stuffing | Packing |
|---|---|---|
| Station | Batches to stuff | Batches ready to pack (tick *Show batches not stuffed yet* for the rest) |
| Order list (`/combined`) | *Stuffing only*: mass, stuffed kg, stuffing shift | *Packing only*: stuffed and packed kg, yield, packing shift |
| Demand | Choose one or more sections; only those are shown and exported | same |

Both stations can be limited to an area (`areas` in `config/combined.php`) and show what is due by today unless
*Include later days* is ticked. They list up to 500 batches and say when there are more. On **Planned Orders**, the filter
*Sausage - Stuffing* also finds packed items made on combined orders. End of Day, Purge and the weighing station do not:
they act on what the filter finds.

While combined orders are on, the old stuffing screen and Chopping V2 offer only what ends in a packed product that is
not blocked. Templates in `keep_templates` (`config/combined.php`) have no packing recipe but were in use: complete
their recipes, then remove them from the list. Recipe edits on the draft screen refresh the selections; after other
changes, run `php artisan cache:clear`.

One order makes one product. If a mass batch is packed as two products, use an order for each.

## Combined recipes

`php artisan recipes:combine [--dry-run] [--excel=file.xlsx]` rebuilds `combined_recipes`, `combined_recipe_lines` (the
combined recipe, "To") and `combined_recipe_sources` (the lines it comes from, "From"). It only reads the source table:
`COMBINED_RECIPE_SOURCE`, by default the table stuffing orders are generated from. Run it after recipe changes. It is the
only step that updates the combined recipes.

- Stuffing, Filling, Smoking, Cooking and Slicing are folded into Packing. The chain must include Stuffing or Filling.
  Chopping is not folded: the mass stays a stocked item.
- Factor of a step = factor of the line it replaces x that line's quantity / the step's batch size.
- A repeated line counts once, and a zero line gives way to a real quantity.
- `ok` is used for orders. `review` needs a recipe decision. `excluded` is on the existing exclusion list. Products
  without an `ok` recipe stay on the current flow.

`config/combined_held.php` lists the recipes held back when they were loaded in BC; WMS does not use them either. After
a recipe is corrected and loaded in BC, delete its line and run `php artisan recipes:combine`.

In BC each recipe is version `COMBINED` of the packed item's BOM (mrp tool, `npm run combined`).

**BC must adopt the same recipes first.** With today's BOMs, BC still plans and expects the stuffed items (G23xx) that
combined orders no longer make or consume.

## Demand and chopping

**Demand per Section** (`/combined/demand`, and the right side of Chopping V2) breaks the day's J and K plans down through
the recipes: Packing, Stuffing, High Care, Chopping, Mincing, Spices, Butchery, Dry materials. Click a slice or row to go
section > item > product. Each table exports to Excel and PDF; *All levels to Excel* exports everything.

- Firm planned orders count. Plans of items in between do not (the same demand again). Stock is not deducted.
- Sections follow one another, so the same kg is in several. Only kg is charted; pieces and metres are in the tables.
- Mincing recipes list alternative cuts, each at the full quantity. They are one Butchery line ("any of ..."), not added up.
- Fulfilment is captured for Packing, Stuffing and Chopping. The rest shows "not captured". Butchery is the next step.
- *Recipe notes* lists what could not be broken down, and where the first of several recipes was used.

**Plan chopping runs** makes the day's runs: 2 recipe batches each (about 160 kg, as weighed on the floor) and a smaller
last run. Press it again after plan changes; started and closed runs stay and count. Operators use Chopping V2 as before:
starting a run takes the next planned run of that mass, and closing records its output. A planned run preselects its batch
size. Runs without a plan are recorded too. Set up vessels for `Chopping` and `Stuffing` under Planned Orders > Vessels;
with none, the tare is as before (40 kg on Chopping, the scale's tare on Stuffing).

## Importing the plans again

`php artisan bc:reimport-plans` is a dry run; `--commit` backs the plans up to `storage/app/backups`, drops the ones nobody
has worked on and reads them again from BC in one transaction. It stops without changing anything when BC cannot be
read, has no WMS plan fields or returns no orders. It warns about active orders that will not come back.

BC 2023 wave 2 (v23) and later keep extension fields in one `...$ext` table. `BcExtension` reads both layouts. Before,
the SQL route fell back to pilot mode on such a database, so it left out pushed orders with a Description 2 (most
packed items).

## Go live

1. Settle the Review sheet, and adopt the combined BOMs in BC.
2. Check `DB_*_BC240` points to the BC database with the MRP build. Otherwise closed orders stay queued in WMS.
3. Back up, deploy, then run
   `php artisan migrate --path=database/migrations/2026_11_30_090000_create_combined_orders.php` (new tables only).
4. `php artisan recipes:combine`.
5. Run `tools/sql-agent-jobs/changes/2026-11-30-processproduction-skip-combined-orders.sql` on FCL-WMS10. **Without it
   the ProcessProduction job sends every combined batch to BC a second time.**
6. Set `COMBINED_ORDERS=true`, then run `php artisan config:clear`, `route:clear` and `view:clear`.
7. Move a product over with no batch half way: a batch stuffed on the old screen has no combined order. From then on use
   the stuffing station for it; the old screen still saves weights but makes no orders for combined products.

To go back: close the stuffed orders, check they reached BC, set `COMBINED_ORDERS=false` and clear the caches. Leave the
job change in place: it only skips combined transfers, and undoing it within two days could post them again.
Keep the tables; orders already sent are in BC.
