# Encompass Engine

Self-contained WordPress/WooCommerce plugin for the **Encompass** third-party parts API. Extracts the Encompass logic that currently lives in the `techone-child` theme into an isolated, OOP, testable engine with minimal theme dependency.

## Why this plugin exists

The theme currently:

- Re-implements the Encompass HTTP client and **re-declares credentials** (`customerNumber 307510`, `"King123!"`) in 6+ files.
- Caches API responses as JSON files under `techone-child/include/db/`, which **only grows** (cleanup is lazy + 1% random).
- Stores the custom cart in raw `$_SESSION`.
- Mixes routing, templates, cart, orders, Zoho and Stripe into `functions.php` (59 KB) and `appliance-custom-functions.php` (52 KB).

This plugin replaces all of that, one layer at a time (strangler-fig migration).

## Migration phases

| Phase | Scope | Status |
|------|-------|--------|
| **0** | Scaffold: bootstrap, autoloader, container, Plugin, Logger, lifecycle, bounded cache table | ✅ Done |
| **1** | Config + API client (encrypted creds, single transport, admin settings) | ✅ Done |
| **2** | Cache layer (object cache → table fallback, GC, admin tools) | ✅ Done |
| **3** | Repositories + DTOs (search, model, part, assembly, brand) | ✅ Done |
| **4** | Routing + overridable templates + REST (search, model, PDP, exploded view) | ✅ Done |
| **5** | Cart endpoint (direct WC cart) + WooCommerce bridge | ✅ Done |
| **6** | Orders: create, status sync (Action Scheduler), cancel, return, custom statuses | ✅ Done |
| **7** | Zoho integrated into plugin (gated). Theme cleanup + Stripe still pending. | ◑ In progress |

## Logic vs. presentation split

The plugin owns **logic, data, routing, REST and order/cart/Zoho lifecycle**. The **theme owns the markup**. The bridge is a small, namespace-free helper API (`helpers.php`) that theme templates call:

```php
$part   = encompass_final_part( $basePN, $mfgCode, $partNumber ); // ?Part
$result = encompass_search( $term );                             // ?SearchResult
$model  = encompass_model( $id, $variation );                    // ?ModelDetail
$brands = encompass_brands();                                    // Brand[]
// also: encompass_part(), encompass_parts(), encompass_live_stock(),
//        encompass_model_exploded_reference(), encompass_assemblies(),
//        encompass_assembly_view()
```

Template resolution (`Frontend\TemplateLoader`) is **theme-first**: the active templates live in `wp-content/themes/techone-child/encompass-engine/` (`product-detail.php`, `search-results.php`, `model-details.php`, `exploded-view-assembly.php`, `parts/assembly-parts-view.php`) and use only the helper API — pure presentation. The copies under the plugin's `templates/` are **fallbacks** (so the plugin still renders if a theme override is missing).

Routing stays in the plugin (it's logic): the plugin maps the URL → template, then loads the theme's template for it. It also intercepts the legacy page URLs (`/search-results/?en_search_key=…`, etc.).

## Architecture

- **Namespace:** `EncompassEngine\`  •  **Text domain:** `encompass-engine`
- **Autoload:** Composer PSR-4 (`src/`) with an SPL fallback so it runs without `composer install`.
- **Composition root:** `src/Plugin.php` — owns the `Container` and boots on `plugins_loaded` (priority 20, after WooCommerce). Feature layers register against the container via the `encompass_engine_booted` action.

```
encompass-engine/
├── encompass-engine.php          # Bootstrap: constants, autoloader, lifecycle hooks, boot
├── composer.json                 # PSR-4: EncompassEngine\ => src/
├── uninstall.php                 # Drops cache table + options on delete
└── src/
    ├── Plugin.php                # Singleton orchestrator / composition root
    ├── Container.php             # Tiny lazy DI container
    └── Support/
        ├── Logger.php            # PSR-3-style; routes to WC logger, source "encompass-engine"
        ├── Schema.php            # Bounded cache table: create/drop/purge_expired
        ├── Activator.php         # Create table, schedule GC, flush rewrites
        └── Deactivator.php       # Unschedule GC, flush rewrites (non-destructive)
```

## What Phase 0 already gives you

- A plugin that activates cleanly and creates the **bounded cache table** `{prefix}_encompass_cache` (replacement for the disk-filling JSON folder).
- A **daily GC cron** (`encompass_engine_cache_gc`) that reaps expired rows — usage stays bounded.
- A shared **container** and **logger** ready for the feature layers.

Nothing in the theme is touched yet; activating this plugin has no visible front-end effect until Phase 1+.

## What Phase 1 adds

- **One credential source.** `Config\Settings` resolves every value with precedence **wp-config constant → encrypted option**. It honors the theme's existing `ENCOMPASS_USERNAME` / `ENCOMPASS_PASSWORD` / `API_ROOT_URL` / `LIVE_MODE` constants, plus new `ENCOMPASS_CUSTOMER_NUMBER` / `ENCOMPASS_CUSTOMER_PASSWORD`. Secrets stored in the DB are encrypted (`Support\Encryptor`, key derived from WP salts).
- **One HTTP client.** `Api\Client::call( $operation, $data, $opts )` builds the auth envelope, posts JSON, retries transport failures, logs, and returns a typed `Api\Response` (`is_success()`, `error_code()`, `data()`, `get('parts.0.basePN')`). Operations + program names live only in `Api\Endpoints`.
- **Admin screen** at **Settings → Encompass Engine**: manage URL/mode/timeout/credentials and run a live **Test connection**. Constant-pinned fields render read-only.

### Using the client from the theme during migration

Until repositories land (Phase 3), the theme can already route calls through the engine:

```php
$client   = \EncompassEngine\Plugin::instance()->container()->get( \EncompassEngine\Api\Client::class );
$response = $client->call( \EncompassEngine\Api\Endpoints::SEARCH, array( 'searchTerm' => $term ) );
if ( $response->is_success() ) {
    $parts = $response->get( 'parts', array() );
}
```

`Api\Endpoints` constants: `BRAND_LIST`, `SEARCH`, `MODEL_PART_LIST`, `LIST_ASSEMBLIES`, `VIEW_ASSEMBLY`, `PARTS_INFORMATION`, `CREATE_ORDER`, `ORDER_STATUS`, `CANCEL_ORDER`, `RETURN_REQUEST`, `SHIP_TO`.

## What Phase 2 adds — the disk-fill fix

- **Two pluggable backends** behind `Cache\CacheInterface`:
  - `Cache\ObjectCacheStore` — Redis/Memcached via `wp_cache_*`, with **version-stamped group invalidation** (O(1) group flush, no key scanning). Payloads never touch disk/DB.
  - `Cache\TableStore` — the single bounded `{prefix}_encompass_cache` table. Every row has `expires_at`; the daily GC reaps them; it's queryable and size-introspectable.
- **`Cache\Cache` manager** picks the backend automatically (`wp_using_ext_object_cache()`, filterable via `encompass_engine_use_object_cache`) and exposes `remember( $key, $callback, $ttl, $group )` — the method repositories will use in Phase 3. Empty/null results are **not** cached, so a transient API failure can't get pinned.
- **`Cache\Groups`** — one group per payload kind (`brands`, `search`, `model`, `assemblies`, `assembly_details`, `parts`), mirroring the theme's old `/include/db/` subfolders.
- **Admin → Settings → Encompass Cache**: shows active backend, row count, **table size**, expired-row count, per-group breakdown, and flush/purge controls.

> Why this kills the disk problem: rows are bounded by TTL + scheduled GC and can be flushed per-group from the UI — the opposite of the theme's ever-growing folder whose only cleanup was lazy-on-read plus a 1 % random sweep.

## What Phase 3 adds — the data layer (retires `EncompassWpData`)

Five repositories return typed `Model\*` objects and cache through `Cache::remember()`. **Nonce checks are intentionally gone from this layer** — verification moves to the request boundary (REST/AJAX) in Phase 4; repositories are pure data access.

| Repository | Replaces (theme) | Key methods → returns |
|---|---|---|
| `Repository\BrandRepository` | `fetch_encompass_brands()` | `all()` → `Brand[]` |
| `Repository\SearchRepository` | `get_encompass_search_data()` | `search($term)` → `?SearchResult` |
| `Repository\ModelRepository` | `get_model_detail_bymodelId()`, `get_model_exploded_brand_...()` | `find($id,$variation)` → `?ModelDetail`; `exploded_reference($id)` → `?array` |
| `Repository\AssemblyRepository` | `get_assemblylistviewby()`, `get_assembliesviewsdetails()` | `list_for($brand,$viewId)` → `array`; `view($brand,$viewId,$assemblyId)` → `?AssemblyView` |
| `Repository\PartRepository` | `get_enccompass_part_info()`, `get_final_part_details()`, `get_enccompass_part_stock_live()` | `find()` / `final_part()` → `?Part`; `live_stock()` → `int` (never cached) |

DTOs (`Model\*`, all extend `DataObject` with `raw()` + dot-path `get()`):
`Brand` (`id`,`name`), `Part` (`basePN`,`partNumber`,`mfgCode`,`mfgName`,`description`,`price`,`availability`,`isInStock`,`availabilityByLocation`,`imageUrl`,`symptoms`,`compatibleModels`,`subPart`…), `SearchResult` (`parts(): Part[]`,`models()`,`number_of_parts()`,`is_success()`), `ModelDetail` (`parts()`,`exploded_view_id()`), `AssemblyView` (`parts()`,`image_url()`).

### Using a repository (from the theme during migration, or Phase 4 templates)

```php
$parts = encompass_engine()->service( \EncompassEngine\Repository\PartRepository::class );
$part  = $parts->final_part( $basePN, $mfgCode, $partNumber ); // ?Part
if ( $part && $part->isInStock() ) {
    echo esc_html( $part->description() );
    $price = get_markup_price( $part->price() ); // markup stays a view concern
}
```

> **N+1 note:** search/PDP previously called part-info thousands of times (4,266 in the logs). The repositories now share one cache + one request-memo, which collapses duplicate lookups within a request.

## What Phase 4 adds — front-end ownership (gated cutover)

The plugin can now own the catalogue routes/templates, **but it's off by default**. Activating the plugin changes nothing on the live site until you flip **Encompass Engine → Settings → Front-end routing** on (or define `ENCOMPASS_ENGINE_FRONTEND`). URL structures are kept **identical** to the theme, so links/SEO are preserved.

| Piece | File | Notes |
|---|---|---|
| Rewrites | `Routing\Rewrites` | Same patterns as the theme, but resolve to an `ee_route` query var — no hand-created WP pages needed. Self-flushes when the toggle changes. |
| Dispatcher | `Routing\TemplateRouter` | On `template_redirect`, maps `ee_route` → template and renders it. |
| Template loader | `Frontend\TemplateLoader` | Override order: child theme → parent theme → plugin `templates/`. |
| Assets | `Frontend\Assets` | Enqueues only on plugin routes; localizes `EncompassEngine` (REST base, nonce, home URL). Loads Leaflet + Slick on the exploded view. |
| REST | `Rest\RestController` | `GET encompass/v1/stock`, `POST encompass/v1/assembly-parts` — replace the `check_part_stock` / `load_exploded_assembly_parts` admin-ajax handlers. Nonce via `X-WP-Nonce`. |
| Templates | `templates/{search-results,model-details,product-detail,exploded-view-assembly}.php` + `templates/parts/assembly-parts-view.php` | Ported 1:1 from the theme; data source swapped to repositories; markup preserved. |

### Cutover checklist (when ready to go live with the plugin front-end)
1. Configure credentials + **Test connection** (Phase 1).
2. Turn **Front-end routing** ON. The plugin flushes rewrites automatically.
3. **Remove the duplicate rewrite rules from the theme** (`appliance_*_rewrite_rules` / `*_query_vars` in `functions.php`) and re-save permalinks, so the theme and plugin don't both claim the URLs.
4. Verify `/search/{term}`, `/model-detail/{id}`, `/product/{mfg}/{partNumber}/{basePN}/{mfgCode}`, `/exploded/{model}/{brand}/{viewId}`.

> **Known carry-over (intentional):** the model page's exploded-view thumbnail still uses a theme image path.

## What Phase 5 adds — the cart

The custom cart leaves raw `$_SESSION` behind. Gated by **Settings → Cart integration** (`cart_enabled`, or `ENCOMPASS_ENGINE_CART`).

| Piece | File | Notes |
|---|---|---|
| Add-to-cart endpoint | `Cart\CartEndpoint` | `admin-post` action `encompass_cart` (priv + nopriv). Runs inside WP, calls `wc_load_cart()`, and adds the custom line **directly** to the WooCommerce cart — no `$_SESSION`, no staging bridge. WooCommerce auto-merges identical lines via a stable `unique_key`. The ported PDP/search forms now POST here (with a nonce). |
| WooCommerce bridge | `Cart\WooBridge` | Price/name enforcement, image prepend, checkout symptom append, in-cart symptom dropdown + AJAX (`encompass_update_cart_symptom`), live-stock validation on load + qty-change, inline errors, and the checkout summary. |
| Settings | `Config\Settings` | `cart_enabled`, `cart_product_id` (default 41519, was hardcoded in the theme). |

**Checkout summary handoff:** `WooBridge` writes the order summary to `WC()->session` (`encompass_cart_summary`) and saves it to order meta `custom_cart_summary`. It also writes a **temporary** `$_SESSION['custom_cart_summary']` shim so the *theme's* not-yet-removed order creation keeps working; the plugin's own order layer (Phase 6) no longer reads `$_SESSION`. The shim is deleted in the Phase 7 theme cleanup.

## What Phase 6 adds — the order lifecycle

Gated by **Settings → Order lifecycle** (`orders_enabled`, or `ENCOMPASS_ENGINE_ORDERS`). Replaces `EncompassOrderCreate`, `CronEncompass_OrderStatusUpdate`, `Encompass_CancelOrder`, `Encompass_ReturnOrder` and the custom-status code.

| Piece | File | Notes |
|---|---|---|
| Custom statuses | `WooCommerce\CustomStatuses` | `wc-shipped`, `wc-return-initiated` + bulk actions |
| Reference number | `Order\ReferenceNumber` | One source of truth — **fixes** the theme's create-vs-cron case mismatch (`appliance-` vs `APPLIANCE-`) |
| Status mapping | `Order\StatusMapper` | Pure, testable: type detection, delivery, ORDER/RETURN → WC status |
| Order creation | `Order\OrderCreator` | `woocommerce_checkout_order_processed`; reads the summary from the WC session/order meta (not `$_SESSION`); ship-to validation won't block checkout on a transport error |
| Status sync | `Order\StatusSync` | **Action Scheduler** recurring job (WP-Cron fallback) replacing the 10-min `wp_schedule_event` + the `add_action('wp', …)` every-pageload hack; saves tracking |
| Cancellation | `Order\Canceller` | `woocommerce_order_status_cancelled`; **fixes** the theme bug where an early `return` cancelled only the first record and never set the guard meta |
| Return | `Order\Returner` | Ported; trigger left unwired (as the theme had it), callable via `return_order()` |

**Bugs fixed vs. the theme:** (1) reference-number case mismatch between create and status lookup; (2) cancel processing only the first record + never marking the dedupe guard; (3) status sync no longer re-runs on every front-end page load.

### Order cutover
1. Turn **Order lifecycle** ON. The status-sync job schedules itself (Action Scheduler → **WooCommerce → Status → Scheduled Actions**, action `encompass_engine_status_sync`).
2. Remove the theme order classes (`EncompassOrderCreate.php`, `CronEncompassOrderStatusUpdate.php`, `class-encompass-cancel-order.php`, `class-encompass-return-order-old.php`) and the custom-status/cron blocks in `appliance-custom-functions.php`.
3. Verify: place a test order → `encompass_reference_number` meta set + Encompass create logged; the sync job flips statuses and stores `_encompass_tracking_number`; cancelling an order calls the cancel API once and sets `encompass_cancelled`.

## Zoho CRM (integrated into the plugin, gated)

The theme's Zoho integration is now **part of the plugin** and continues to use the exact same logic:
- `src/Zoho/class-zoho-sync.php` — the original `Zoho_Syncing_Order_Contact` class, copied **verbatim** (same methods, same behaviour).
- `src/Zoho/ZohoModule` — reproduces the trigger wiring that lived in the theme: the seven contact hooks (from `functions.php`) and the two sales-order hooks (from `appliance-custom-functions.php`); the class's own constructor still registers its REST routes + `woocommerce_thankyou`.

Gated by **Settings → Zoho CRM sync** (`zoho_enabled`), **OFF by default**. This is deliberate and important:
> While the theme still loads `Zoho_Syncing_Order_Contact`, turning this ON would (a) write **duplicate** records to your live CRM and (b) cause a **fatal class redeclare**. So the plugin only requires its bundled copy when enabled *and* the class isn't already defined.

**Zoho cutover:** remove the theme's `functions/ZohoSyncingOrderContact.php`, its `require`, the seven `add_action(... create_contact ...)` blocks in `functions.php`, and the two `createSalesOrder` blocks in `appliance-custom-functions.php` — *then* enable **Zoho CRM sync**. Behaviour is identical afterwards. (The hardcoded Zoho client id/secret/refresh-token remain in the bundled class for now; we can move them to encrypted settings like the Encompass creds in a follow-up.)

## Phase 7 cutover — APPLIED

The cutover has been applied to this site:
- **Plugin enabled** via `wp-config.php` constants: `ENCOMPASS_ENGINE_FRONTEND`, `_CART`, `_ORDERS`, `_ZOHO` = `true`.
- **Theme Encompass code disabled** with reversible guards (`if ( ! function_exists( 'encompass_engine' ) ) : … endif;`) — if the plugin is ever deactivated, the theme automatically resumes its old behaviour. Nothing was deleted.
  - `functions.php`: order-create / cancel / Zoho `require`s commented; the catalogue rewrite rules, the 7 Zoho contact bindings, and the whole custom-cart/symptom/stock region guarded off.
  - `appliance-custom-functions.php`: custom-status block, the 10-minute status cron, and the 2 Zoho order bindings guarded off. The guest-cancel REST flow now calls `Order\Canceller::cancel_now()` (plugin) instead of the theme class.
- The `$_SESSION['custom_cart_summary']` shim was removed from `Cart\WooBridge`; the order layer reads the WC session/order meta.
- Rewrites self-heal: `Routing\Rewrites` flushes once on the next load when it detects its rules aren't registered (no WP-CLI needed).

**Kept in the theme on purpose (still used / not Encompass-order concerns):**
- `include/custom-run-functions.php` (`EncompassWpData`) — non-migrated pages (brands listing, taxonomies, repair center) still use it.
- `assets/css/encompass-custom.css` enqueue — the plugin templates reuse these styles.
- `CronEncompassOrderStatusUpdate.php` `require` (class only, no self-instantiation; harmless).
- The standalone `include/encompass-cart-api.php` file — now dormant (nothing posts to it); safe to delete later.
- The guest-cancel REST endpoint + `apk_process_auto_refund` (Stripe) — Stripe is not an Encompass concern; left in the theme pending your decision.

### Post-cutover verification
1. Load the site — confirm no error (the rewrite flush + Action Scheduler job initialize automatically).
2. `/search/{term}`, `/model-detail/{id}`, `/product/...`, `/exploded/...` render from the plugin.
3. Add to cart → WC cart shows correct price/name/image/symptom → checkout places an Encompass order (`encompass_reference_number` meta) → **WooCommerce → Status → Scheduled Actions** shows `encompass_engine_status_sync`.
4. Zoho: register a user / place an order → contact + sales order appear in Zoho (single, not duplicated).

> Note: `LIVE_MODE` is `true`, so this talks to **production** `encompass.com` and live Zoho. Behaviour matches the theme's previous live behaviour — just relocated.

### Cart cutover
1. Turn **Cart integration** ON (set the placeholder product id if not 41519).
2. Remove the theme's cart hooks (`add_session_cart_items`, `create_custom_checkout_session`, `save_custom_cart_to_order_meta`, `update_cart_symptom`, the price/name/image filters, the stock validators, `my_custom_start_session`) and the standalone `include/encompass-cart-api.php`.
3. Verify: add a part → it lands in the WC cart with the right price/name/image; symptom dropdown updates; out-of-stock/over-qty handling works; the order gets `custom_cart_summary` meta.

## Old theme code → new home (target map)

| Theme code (today) | Moves to (plugin) |
|---|---|
| Credentials in `wp-config.php` + every class ctor | `Config\Credentials` + `Config\Settings` (Phase 1) |
| `api_request()` duplicated in 6 files | `Api\Client` (Phase 1) |
| `EncompassWpData` (`include/custom-run-functions.php`) | `Repository\*` + `Model\*` DTOs (Phase 3) |
| `include/db/*.json` file cache | `Cache\*` (object cache + this table) (Phase 2) |
| Rewrite rules / query vars in `functions.php` | `Routing\Rewrites` (Phase 4) |
| `templates-parts/encompass-*.php` | `templates/` (theme-overridable) (Phase 4) |
| `$_SESSION['custom_cart']` + `encompass-cart-api.php` | `Cart\CartManager` (WC session) + `WooBridge` (Phase 5) |
| `Encompass_CreateOrder` | `Order\OrderCreator` + `Order\ShipToValidator` (Phase 6) |
| `CronEncompass_OrderStatusUpdate` + 10-min `wp_schedule_event` | `Order\StatusSync` (Action Scheduler) + `Order\StatusMapper` (Phase 6) |
| `Encompass_CancelOrder` / `Encompass_ReturnOrder` | `Order\Canceller` / `Order\Returner` (Phase 6) |
| `ZohoSyncingOrderContact.php`, Stripe refund | Separate plugin (Phase 7) |

## Requirements

- PHP ≥ 7.4, WordPress ≥ 6.0, WooCommerce active.
