# Supplier Hub

Unified orchestration layer that merges **mSupply** and **Encompass** into a single
WooCommerce shopping experience — **without modifying** either supplier plugin.

The Hub is a *client* of the two existing plugins. It calls their public services /
helper functions through a per-supplier **adapter** so the rest of the code never
knows which supplier it is talking to. Adding a third supplier later = one new adapter,
zero core changes.

> Requires PHP 8.0+, WooCommerce, and the mSupply Commerce Engine + Encompass Engine plugins.
> Boots on `plugins_loaded` priority **30** (after both suppliers).

## Status: Phase 0 — Foundation & Data Spike

Implemented:

- **Bootstrap** — `supplier-hub.php`, PSR-4 autoload (Composer or fallback), activation/deactivation, PHP guard.
- **Container / Plugin** — lazy DI container; composition root fires `supplier_hub_booted`.
- **Contracts** — `SupplierInterface` + immutable DTOs (`ProductRef`, `UnifiedProduct`, `InventoryResult`, `Warehouse`, `PriceQuote`, `SupplierOrder`, `OrderResult`, `OrderStatus`) and the `SupplierKey` enum.
- **Adapters** — `MSupplyAdapter` and `EncompassAdapter` implementing `search()` + `getInventory()` (later methods stubbed per phase).
- **SupplierRegistry** — discovers which suppliers are active + enabled.
- **SupplierFlag** — the durable, uniform `_shub_supplier` marker at cart / order-line / order levels.
- **Dedup** — `MatchKey` (MPN → OEM → Brand+Part, normalized).
- **Spike** — `SpikeRunner` + WP-CLI to measure real cross-supplier match rates.

Not yet built (later phases): unified search UI, PDP, pricing engine, cart/checkout,
supplier selection, order splitting, Zoho.

## Running the Phase 0 spike (on staging)

```bash
# Which suppliers are live?
wp supplier-hub status

# Measure cross-supplier matching on real data
wp supplier-hub spike --terms="ice maker,W10190965,dryer belt,WPW10321304"
wp supplier-hub spike --terms-file=/path/terms.txt --format=json
```

The report shows, per term: product counts per supplier, how many parts cross-matched,
which strategy matched them, and unmatched samples — used to lock the dedup rules
before Phase 1.

## The supplier flag (`_shub_*`)

| Level | Meta key | Value |
|---|---|---|
| Cart item / order line | `_shub_supplier` | `msupply` \| `encompass` |
| Order (whole) | `_shub_suppliers` | e.g. `["msupply","encompass"]` |
| Split refs | `_shub_supplier_orders` | `{ supplier: {reference, status} }` |

All reads/writes go through `SupplierHub\Flag\SupplierFlag`.

## Layout

```
src/
  Plugin.php  Container.php
  Support/    Logger, Settings, Activator, Deactivator
  Contracts/  SupplierInterface, SupplierKey, Dto/*
  Suppliers/  SupplierRegistry, MSupplyAdapter, EncompassAdapter
  Search/     MatchKey
  Flag/       SupplierFlag
  Spike/      SpikeRunner
  Cli/        SpikeCommand
```
