# WooCommerce Telegram & Bale Publisher

Independent WordPress/WooCommerce plugin (`woo-telegram-bale-publisher`, v1.1.0) for publishing and keeping product messages in sync across multiple Telegram and Bale channels with a durable, crash-safe queue.

## Highlights

* Multiple independent Telegram and Bale destinations with encrypted bot tokens and connection tests.
* Safe publishing queue: idempotency, leases, controlled retry only for 429/temporary errors, and explicit **Unknown** state (no automatic resend) for timeouts, 5xx, ambiguous or unreadable responses.
* Automatic edit when price, stock or rendered content changes; unavailable product policy (label/delete/keep); pause/resume, republish, permanent unpublish and manual reconciliation.
* Per-provider templates, safe placeholders, per-product caption personalization, photo/video media.
* Short clickable product links (Telegram HTML `parse_mode=HTML` + inline button; Bale Markdown `[label](url)` without `parse_mode`), provider-specific escaping, visible-length limits and no visible raw product URLs.
* Real Media Library photo upload through `multipart/form-data` with MIME/size/dimension validation; invalid local images are rejected with recorded warnings instead of URL bypass.
* Non-blocking public-URL warning when the site/product link is local-only (localhost/private IP).
* Dedicated capabilities + nonces on every action, sanitized inputs, escaped output, redacted logs, no secrets rendered.
* Read-only, chunked, idempotent migration wizard for legacy `osh_*` data; legacy unfinished work is never resumed.
* Isolated uninstall: keep data by default; opt-in delete removes only this plugin's own data.
* Production hardening (1.0.1): destination mutation locks, live-worker-safe recovery, AUTH_KEY/reconnect handling, lock-safe migration batches, UTF-8 helper without required mbstring, separate Telegram/Bale capability gating.

## Documentation

* [User Guide](docs/USER-GUIDE.md)
* [Architecture](docs/ARCHITECTURE.md)
* [Security](docs/SECURITY.md)
* [Migration](docs/MIGRATION.md)
* [Testing & Executed Results](docs/TESTING.md)
* [Production Readiness Audit](docs/PRODUCTION-READINESS-AUDIT.md)

## Installation

Download the release ZIP from the GitHub Releases page, install it via WordPress Plugins → Add New → Upload Plugin, and activate it alongside WooCommerce. See the User Guide for setup.

## Testing

```bash
composer install
composer lint
composer test:unit
composer test:integration   # requires WordPress + WooCommerce + disposable test DB
composer test:stateful      # requires a second disposable test DB
composer build
```

See [docs/TESTING.md](docs/TESTING.md) for executed results and explicit limitations (including that live Bale delivery was not tested without real credentials/channels).

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).
