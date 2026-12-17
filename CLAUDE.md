# CLAUDE.md

Website for Amber Techel's Arts, Talents, & Entertainment LLC, live at https://4ambertechel.com (Hostinger).

## Layout

- `docs/` — the website itself: plain static HTML, CSS and WebP images. What is in `docs/` is what goes live. No build step.
  - Pages: `index.html`, `bio/`, `acting/`, `music/`, `modeling/`, `arts/`, `dance/`, `behind-the-scenes/`, `reviews/`, `contact/`, `order/` (store, one folder per product), `404.html`.
  - `styles.css` is shared by every page. `sitemap.xml` and `robots.txt` are hand-maintained now.
- `products/` — product YAML + images, read by `generateQRCodes.ps1` (run by `hooks/post-commit`). The store pages in `docs/order/` are no longer generated from it: edit both when a product changes.

## Store and checkout

- `docs/order/index.html` is the store. Each `docs/order/<CODE>/index.html` is an identical copy (the URL picks the product): after editing the store, copy it over all of them.
- Prices and shipping live only in that page's `PRODUCTS`, `SHIPPING_ZONES` and `SHIPPING_RATES` lines. `docs/api/lib.php` reads them from the page, so what is shown is what is charged. Keep `const PRODUCTS = [...];` on one line.
- Checkout: the page posts the cart + state to `docs/api/checkout.php`, which prices it server-side and returns a Stripe Checkout URL. Stripe collects card, email and US address, then returns to `/order/?paid=<session>`. The page asks `docs/api/order-complete.php` to confirm payment with Stripe, clears the cart, and emails the paid order to Amber via Web3Forms once per order (markers in `domains/4ambertechel.com/orders-notified/`).
- The Stripe secret key is in `domains/4ambertechel.com/stripe-config.php` on the server (`<?php return ['secret_key' => '...'];`), outside `public_html` and never in git. Without it, checkout shows "not set up yet". The same file holds `discord_webhook` (paid-order alerts) and `printify_token`; entries need commas between them, and a syntax error there takes checkout down.
- The store has two tabs: Makeup / Beauty (the `PRODUCTS` line) and Clothing (live from Printify). Clothing is every product *published* to the Printify Pop-Up store "Amber Techel Merch" (`PRINTIFY_SHOP_ID` in `lib.php`), with only enabled, in-stock variants. Published means `visible` and an `external` listing: API-created drafts are `visible` too, so `visible` alone would leak unposted drafts onto the site. Clothing shows Color and Size dropdowns built from Printify's option lists (variants sorted in that order); makeup groups keep the single picker. `docs/api/printify-products.php` serves it, cached 5 minutes in `domains/4ambertechel.com/printify-cache.json`, so publishing or hiding a product in Printify shows on the site within about 5 minutes. Clothing codes are `PF-<product id>-<variant id>`; `docs/order/.htaccess` serves the store page for those URLs.
- Clothing prices are the Printify prices. Shipping: makeup pays the zone rate (Priority Mail), clothing pays Printify's standard rate (quoted live at a fixed Ohio address; about $5.35 first shirt, $2.40 each extra), and a mixed cart pays both. Stripe asks for a phone number when clothing is in the cart (Printify requires it). The checkout pop-up gets the exact amount from `checkout.php` with `{quote: true}` (no Stripe session) and says Priority Mail, Standard shipping, or, for a mixed cart, which items ship each way with each part's cost. After payment, `order-complete.php` creates the Printify order (same order code); it waits on hold in Printify until Amber approves it. Discord and the order email say whether that worked.
- Paid orders also post to Discord (`discord_webhook`): items, totals, full ship-to address, and the Printify status. Pings are disabled.
- Creating products for Amber through the API: upload the design (`POST /v1/uploads/images.json`, base64 `contents`), create (`POST /v1/shops/26496134/products.json`), show the user mockups, and publish (`POST .../products/<id>/publish.json`) only when they say to post it. Run these on the server so the token never leaves it; never copy it into the repo.
  - Her shirts are Bella+Canvas 3001: blueprint 12, print provider 99. Variant ids per color/size: `GET /v1/catalog/blueprints/12/print_providers/99/variants.json`. All four shirts offer the same 8 colors and sizes as the album shirt (67 options). Current prices by size: XS–XL $49.97, 2XL $53.98, 3XL $57.83, 4XL $62.10, 5XL $65.10.
  - Updating `print_areas` with `PUT` must list every variant id of the product (enabled or not), or Printify rejects it. Image `scale` is relative to the print area's width, so a wide design gets small; keep matching text the same size across products by scaling to each image's width. 1.0 is the full print width.
  - Mockups: `https://images-api.printify.com/mockup/<product>/<variant>/<102044 front | 102045 back>/<slug>.jpg?camera_label=front-2|back-2`. The image server rejects Python's default user agent; use curl.
  - Designs so far: pencil line art with the paper background removed, text in Noto Sans (SIL Open Font License, `C:/Windows/Fonts/NotoSansJP-VF.ttf`, weight 900) in charcoal #2b2b2b. Charcoal text disappears on dark shirts, so the shirts use two print areas: one set of artwork with charcoal text for White, Fuchsia, Heather Raspberry and Red, and one with white text (#f2f2f2) for Black, Dark Grey, Team Navy and Maroon. A product can have several `print_areas`, each with its own `variant_ids`. Check mockups in every color before publishing.
- `.github/workflows/contact-form.yml` — turns contact-form submissions (`repository_dispatch`) into GitHub issues.

## Editing

- Header, navigation and footer are copied into every page. A nav or footer change must be made in every `index.html` (and `404.html`).
- Pages link CSS as `styles.css?v=<id>`. After changing `styles.css`, bump the `?v=` value in every page so browsers refetch it.
- New images: just add the .jpg/.png under `docs/` and link it. `hooks/pre-commit` (`hooks/optimize_images.py`, needs Python + Pillow) converts staged images to WebP (max 2048 px, quality 82, EXIF rotation applied), deletes the original, and repoints links in `docs/`. Oversized .webp files are resized in place.
- Preview locally: `python -m http.server -d docs 8000`, open http://127.0.0.1:8000. The PHP endpoints in `docs/api/` don't run there, so the Clothing tab and checkout need the real server (or a stand-in that serves a saved feed).
- Store tests are not in the repo. The PHP code was tested on the server with `php-cgi` and a fake Stripe/Printify/Discord transport (`'transport'` in a test config), never against the live config.

## History

The site used to be generated by a Rust static generator from `templates/` (originals of all photos are there). That layer was removed; it is kept at git tag `rust-generator`. Restore a file with `git checkout rust-generator -- <path>`.

## Deploy

- `git push` of `main` deploys via `hooks/pre-push` (git uses `hooks/` via `core.hooksPath`; set it on a fresh clone: `git config core.hooksPath hooks`).
- The hook uploads `docs/` from the pushed commit over SSH (alias `amber-hostinger` in `~/.ssh/config`) to `domains/4ambertechel.com/public_html`, only files changed since the last deploy, and removes deleted ones. The deploy record is `domains/4ambertechel.com/.deploy-manifest` on the server.
- A failed upload aborts the push. Machines without the SSH alias push without deploying.
- Commit and push only when asked: pushing publishes the site.
