# Brand logo (mSupply no-image fallback)

Place the fallback brand logo here as **`brand-logo.png`**.

When an mSupply product's supplier CDN image is the Marcone "IMAGE NOT AVAILABLE"
placeholder (a 135×135 `default.jpg`, identical bytes for every part that has no
real photo), the mSupply `ImageUrlResolver` swaps it for this logo instead — so
customers see the brand logo rather than a broken/placeholder image, everywhere
(PDP, shop, cart, REST).

- File name: `brand-logo.png`
- One image for all no-image products (not per-brand).
- Referenced by `MSCE\Products\ImageUrlResolver` via the Hub plugin URL.
