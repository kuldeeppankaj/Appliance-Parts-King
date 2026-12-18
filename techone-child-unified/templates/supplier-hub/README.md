# templates/supplier-hub/ — runtime storefront views

These are **presentation-only view files** for supplier products that are not
native WooCommerce products (currently: Encompass runtime parts). They are
loaded by the **Supplier Hub plugin's** template loader (Theme Phase C), which
passes a single `$hub_data` array of already-resolved, display-ready data.

## Contract

- A view **never** calls supplier APIs or plugin helpers
  (`encompass_*()`, `EncompassWpData`, etc.). All data arrives in `$hub_data`.
- A view **degrades gracefully**: if `$hub_data` is empty/missing (e.g. the
  Hub loader hasn't populated it yet), it renders a safe empty state — no
  fatals, no notices.
- Cart submission uses `$hub_data['cart_action']` / `$hub_data['cart_nonce_field']`
  supplied by the Hub, rather than referencing a plugin class directly.
- URLs (`product_url`, `model_url`, image fallback host, etc.) come from
  `$hub_data` so nothing supplier-specific is hardcoded in the theme.

## Files

| View | Renders | Key `$hub_data` keys |
|---|---|---|
| `search-results.php` | Unified/runtime search results (parts + models tables) | `state`, `parts[]`, `models[]`, `counts`, `cart_action`, `cart_nonce_field`, `home_url` |
| `product-detail.php` | Runtime product detail page | `state`, `product{}`, `warehouses[]`, `cart_action`, `cart_nonce_field` |
| `model-details.php` | Model detail (parts list / variations) | `state`, `model{}`, `parts[]`, `variations[]` |
| `exploded-view-assembly.php` | Exploded-view assembly browser | `state`, `assemblies[]`, `rest_url`, `nonce` |
| `parts/assembly-parts-view.php` | Assembly parts sub-view (loaded via REST) | `parts[]`, `brand` |

`state` is one of `success` | `empty` | `error` (model-details.php adds
`variations`) so the view can pick the right block without inspecting
supplier-specific error codes.

## Full `$hub_data` key contracts (for the Hub loader — Theme Phase C)

**search-results.php** — `state`, `parts[]{ partNumber, partImage, description, brand, product_url, in_stock(bool), price, image, title, detailed_description, cart_fields{} }`, `models[]{ model_url, modelNumber, modelImage, description, num_parts }`, `counts{ parts, models }`, `cart_action`, `cart_nonce_field`, `home_url`.

**product-detail.php** — `state`; `product{ partNum, title, brand, price, image, brand_img, description, weight, dimensions, availability(int), availability_locations[]{ city, state, available }, symptoms[]{ id, description }, compatible_models[]{ id, model } }`; `cart_action`; `cart_nonce_field`; `cart_fields{ product_id, title, price, image, basePN, mfgCode, description, mfgname, symptoms_list }`; `home_url`; `share_url`(optional).

**model-details.php** — `state` (`success`|`variations`|`empty`|`error`); `model{ modelNumber, description, image, brand_img, variation_image }`; `parts[]{ product_url, partNumber, image, description, in_stock(bool), price, cart_fields{} }`; `variations[]{ url, label }`; `exploded_url`; `back_url`.

**exploded-view-assembly.php** — `state`; `assemblies[]{ Id, ParentName, ImageUrl, Name }`; `rest_url`, `nonce`, `brand`, `view_id`, `model` (printed as data-attrs on `.exploded-view-assembly-container`); `back_url`.

**parts/assembly-parts-view.php** (partial, REST-injected, no header/footer) — `parts[]{ product_url, sku, tag, price, image, title }`; `brand`.
