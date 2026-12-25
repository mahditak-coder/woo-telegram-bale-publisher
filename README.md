# WooCommerce Telegram & Bale Publisher

Independent WordPress/WooCommerce plugin (`woo-telegram-bale-publisher`, v1.2.0) for publishing and keeping product messages in sync across multiple Telegram and Bale channels with a durable, crash-safe queue and a complete Persian RTL admin experience.

## Highlights

### v1.2.0 — commercial UX and publishing upgrades

* **Persian RTL admin redesign (Jahan design):** 4-section main navigation (خانه، محصولات، کانال‌ها، تنظیمات) plus advanced tools (قالب‌ها، صف عملیات، تاریخچه، مهاجرت و عیب‌یابی); all legacy page slugs preserved. Responsive/mobile-friendly tables, designed empty/loading/error/success states, keyboard/focus accessibility and full no-JavaScript fallbacks.
* **Dashboard cards:** channel connection status, published count, pending operations, errors needing review, recent activity and dynamic next steps.
* **Products workspace:** fast search by product name, SKU, numeric product/variation ID, variation name, variation SKU and variation attribute values (both normal GET and AJAX); category/status/type filters; product image, price, stock, type and status; per-channel status badges; multi-select of simple products **and** variations; destination selection; live total operation count; explicit confirmation for destructive bulk operations; visual Telegram/Bale message bubble built from the exact server renderer (photo, title, description, price, stock, SKU, CTA, single purchase path, button or short text link, hashtags, warnings).
* **Single primary purchase path:** when the provider supports inline buttons and the template/caption does not explicitly contain `{link}` or a product URL, the «مشاهده محصول و ثبت سفارش» button is the only purchase path (no duplicate text link). When a custom template/caption contains `{link}` or a raw product URL, exactly one short clickable text link is kept and no redundant button is added. If the provider definitively rejects the button, delivery retries without `reply_markup` using a server-rendered text-link fallback so users never lose the purchase path.
* **New concise default templates** (`standard`, `sale`, `short`) based on `{price_block}` without `{link}`; untouched v1.1.0 system templates are upgraded automatically once on upgrade, while edited system templates and all custom templates are preserved. The sale template shows old/current price and discount only when a real discount exists.
* **Consistent variation handling:** preview, personalization and publishing keep `variation_id`, show the variation title/price/SKU/attributes/image and never silently substitute the variable parent; variable parents require an explicit variation.
* **Inactive channels are clearly labeled and blocked from publishing** in the domain, admin handlers and UI (bulk and single), while preview remains possible with an explicit warning; `inactive` is visually distinct from `needs_reconnect`, `failed` and `unverified`.
* **Stepwise channel setup:** messenger → channel name → channel ID → token → save → real connection test → result/status. Tokens are never redisplayed; low-use options live under «گزینه‌های پیشرفته».
* **Templates page:** clear default templates, clickable variable chips, live preview using the exact publishing renderer (AJAX, with no-JS fallback), separated shared CTA settings, and «بازنشانی قالب‌های سیستمی» that preserves custom templates.
* **Queue & history in Persian:** در انتظار، در حال ارسال، موفق، ناموفق، نیازمند بررسی; humanized result codes and causes/remedies; safe retry only for definitive failures; unknown outcomes show reconciliation guidance and require explicit acknowledgement before any resend.

### Preserved v1.0.x/1.1.0 capabilities

* Multiple independent Telegram and Bale destinations with encrypted bot tokens and real connection tests.
* Safe publishing queue: idempotency, leases, controlled retry only for rate-limit/temporary errors, and explicit **Unknown** state (no automatic resend) for timeouts, 5xx, ambiguous or unreadable responses.
* Automatic edit when price, stock or rendered content changes; unavailable product policy (label/delete/keep); pause/resume, republish, permanent unpublish and manual reconciliation.
* Per-provider templates, safe placeholders, per-product caption personalization, photo/video media.
* Provider-specific message markup: Telegram HTML (`parse_mode=HTML`) and Bale Markdown links without `parse_mode`; visible-length limits (1024/4096) and no visible raw product URLs.
* Real Media Library photo upload through `multipart/form-data` with MIME/size/dimension validation; invalid local images are rejected with recorded warnings instead of URL bypass.
* Non-blocking public-URL warning when the site/product link is local-only (localhost/private IP).
* Dedicated capabilities + nonces on every action, sanitized inputs, escaped output, redacted logs, no secrets rendered.
* Read-only, chunked, idempotent migration wizard for legacy `osh_*` data; legacy unfinished work is never resumed.
* Isolated uninstall: keep data by default; opt-in delete removes only this plugin's own data.

## Documentation

* [User Guide](docs/USER-GUIDE.md)
* [Architecture](docs/ARCHITECTURE.md)
* [Security](docs/SECURITY.md)
* [Migration](docs/MIGRATION.md)
* [Testing & Executed Results](docs/TESTING.md)
* [Production Readiness Audit](docs/PRODUCTION-READINESS-AUDIT.md)

## Installation

Download the release ZIP from the GitHub Releases page, install it via WordPress Plugins → Add New → Upload Plugin, and activate it alongside WooCommerce. Upgrading from v1.1.0 is in-place and preserves all channels, encrypted tokens, product states, queue/history and custom templates. See the User Guide for setup, backup and downgrade notes.

## Testing

```bash
composer install
composer lint
composer test:unit
composer test:integration   # requires WordPress + WooCommerce + disposable test DB
composer test:stateful      # requires a second disposable test DB
composer pot:check
composer build
```

See [docs/TESTING.md](docs/TESTING.md) for executed results and explicit limitations (including live Telegram/Bale delivery not being tested without authorized private destinations/credentials, and browser verification scope).

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).
