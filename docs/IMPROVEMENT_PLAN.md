# Improvement Plan — Jinispotro E-commerce

_Prepared 2026-12-17 from a read-only review of the codebase (storefront, customer account, admin, seller portal, API, cron, Docker/CI)._
_File references point to where the issue is; line numbers are as of commit `8efd855`._

**Priority:** P0 = fix now (security / imminent risk) · P1 = core business, next 1–2 months · P2 = growth & usability · P3 = engineering health · P4 = later / optional
**Effort:** S = ≤ 1 day · M = 2–5 days · L = 1–3 weeks

---

## P0 — Fix now (security & deadlines)

| # | Item | Why | Where | Effort |
|---|------|-----|-------|--------|
| 0.1 | Sanitize vendor product descriptions (HTML allowlist sanitizer on save + output) | **Stored XSS**: `strip_tags` keeps attributes, so a vendor can inject `onmouseover` / `javascript:` links on the public product page | `storefront/shop/product.php:508`, `seller/product_form.php:49` | S |
| 0.2 | Escape search-suggestion output (`textContent` / escape helper) | **XSS** for every shopper who searches — product names (vendor-controlled) and the query go raw into `innerHTML` | `assets/js/shop.js:80-104` | S |
| 0.3 | Remove forced `display_errors` on tracking page | Public page leaks paths/SQL on error in production | `storefront/track/index.php:2-4` | S |
| 0.4 | Server-side rate limit on order tracking (IP + order no.) | Session-based limit is bypassed by dropping the cookie; sequential order numbers → customer PII enumeration | `storefront/track/index.php:29-41` (use `includes/RateLimiter.php`) | S |
| 0.5 | Permission gaps: analytics feed, dashboard revenue, orders CSV export | Any logged-in staff can read revenue data or export all customer PII | `admin/ajax/analytics_data.php:7`, `admin/dashboard.php`, `admin/orders.php:196` | S |
| 0.6 | CSRF + POST-only on admin gallery actions and cart API | Delete/reorder images and cart changes can be triggered cross-site | `admin/ajax/gallery_action.php:12`, `api/cart_ajax.php:11` | S |
| 0.7 | Refuse to boot in production with default/short `APP_KEY` | Default key is public; it protects SMTP/S3 credentials and order-confirmation tokens on non-Docker installs | `config/config.php:39`, `storefront/cart/confirmation.php:6` | S |
| 0.8 | Block SSRF in CSV image import (reject private/metadata IPs, no redirects, size cap) | Import can be used to hit EC2 metadata / Redis / MySQL | `admin/product_import.php:586-594` | S |
| 0.9 | **Upgrade PHP 8.2 → 8.3/8.4** and pin it everywhere | PHP 8.2 security support ends **2026-12-31** | `Dockerfile:1`, `deploy.yml`, `composer.json` | M |
| 0.10 | Commit `composer.lock` + `composer audit` in CI | Lockfile is git-ignored → every prod build pulls unpinned dependency versions | `.gitignore:34`, `Dockerfile:59` | S |
| 0.11 | Run the 27 test suites in CI before deploy | Today any push to `main` that passes `php -l` goes straight to production | `.github/workflows/deploy.yml` | M |
| 0.12 | Version-control backups, ship off-server, do a restore drill | Backup script lives only on the server; restores never tested | `monitoring/host/backup_db.sh.snippet` | M |
| 0.13 | Reset emails stuck in `sending` | A worker crash leaves emails stuck forever; alert only watches `pending` | `includes/mailer.php:390`, `cron/process_mail_queue.php:73,88` | S |

## P1 — Core business for COD stores (next 1–2 months)

| # | Item | Why | Where | Effort |
|---|------|-----|-------|--------|
| 1.1 | **Courier integration** (Steadfast, Pathao first): book consignment single/bulk, auto tracking ID, status sync | Courier + tracking are typed by hand today | `admin/order_view.php:517-532` | L |
| 1.2 | **COD-friendly order statuses**: Confirmed, On-hold, Delivered, Returned/RTO with restock; one shared transition map | Current flow has no confirm/return; returns are modelled as cancel; map defined twice | `admin/orders.php:15,45`, `admin/order_view.php:19-25` | M |
| 1.3 | **COD settlement page**: match courier payouts to orders, bulk mark paid, record delivery/COD fees, "outstanding with courier" | Payment status is set one order at a time; no reconciliation | missing | M |
| 1.4 | **SMS gateway** (SSL Wireless / BulkSMSBD): order placed/confirmed/shipped SMS + checkout OTP for first-time or high-value COD | No SMS at all; cuts fake orders and refused deliveries | missing (`includes/mailer.php` is the only channel) | M |
| 1.5 | **Online / prepaid payment**: quick win = bKash/Nagad manual + TrxID field; then SSLCommerz or bKash Tokenized | COD + bank transfer only; pre-order advance (৳500 hard-coded) collected offline | `storefront/cart/checkout.php:241-264`, `storefront/shop/product.php:345` | M → L |
| 1.6 | Normalise phone numbers (strip spaces/dashes, `+880`, Bangla digits) | Valid numbers like `01712-345678` are rejected; needed for SMS & lookup | `storefront/cart/checkout.php:162-165,209` | S |
| 1.7 | Bulk print invoices + separate packing slip / courier label | Print is one order at a time | `admin/order_print.php:5`, `admin/orders.php:535` | S–M |
| 1.8 | Manual order creation & edit (phone / Facebook / WhatsApp orders) | Staff can't create or correct orders | missing | M |
| 1.9 | Customer risk check on order: past orders, delivered vs returned ratio by phone, block phone | No fraud signal for COD | `admin/order_view.php`, `admin/customers.php` | M |
| 1.10 | Facebook Pixel (+ Conversions API) and GA4 with e-commerce events | No tracking at all; most traffic is FB ads | `includes/layout/coza/head.php` | M |
| 1.11 | Dashboard as an action queue: to confirm, to ship, overdue, low stock, failed mail | Dashboard is KPI-only and not role-aware | `admin/dashboard.php` | M |

## P2 — Growth & usability

| # | Item | Why | Where | Effort |
|---|------|-----|-------|--------|
| 2.1 | Open Graph + canonical tags; fix sitemap to clean URLs; robots.txt → https | Shared links show no image/price; duplicate URLs hurt SEO | `includes/layout/coza/head.php:57`, `storefront/seo/sitemap.php:58`, `robots.txt` | S |
| 2.2 | Turn on existing WebP/responsive image pipeline; lazy-load + width/height | `includes/images.php` is built but never called; big mobile speed gain | `storefront/shop/product.php:263`, `index.php:245` | M |
| 2.3 | Trim per-page CSS/JS (~16 CSS, ~14 JS incl. moment/daterangepicker everywhere), `defer`, minify; upgrade jQuery 3.2.1 | Slow first load on mobile; old jQuery has known CVEs | `includes/layout/coza/head.php:87`, `scripts.php:2-65` | M |
| 2.4 | Add Content-Security-Policy (Report-Only first) | Second line of defence for XSS | `config/config.php:256-270` | S–M |
| 2.5 | Admin sidebar regroup (~42 links → Sales / Catalog / Sourcing / Marketplace / Finance / Content / Settings) | Hard to find things; Vendors sits above Orders | `admin/includes/sidebar.php` | S |
| 2.6 | Split `settings.php` (2,885 lines): move Coupons → Marketing, Shipping → own page | Huge page, day-to-day data mixed with config | `admin/settings.php` | M |
| 2.7 | Product form in tabs (General / Pricing & Stock / Variants / Images / SEO / Internal) | 1,626-line single scroll | `admin/product_form.php` | M |
| 2.8 | Orders list: status tabs with counts, courier/tracking/age columns | Status is a dropdown only | `admin/orders.php:370,465` | S |
| 2.9 | Products CSV export (round-trip with import) + bulk edit price/category/stock | Only activate/deactivate/delete in bulk | `admin/products.php:33-60` | M |
| 2.10 | Persistent DB cart → abandoned-cart SMS/WhatsApp reminders | Cart is session-only; lost on expiry / device change | `includes/shop_bootstrap.php:192-250` | M |
| 2.11 | Bangla UI for checkout, cart, tracking | English only; many COD buyers prefer Bangla | `includes/layout/coza/head.php:55` | M–L |
| 2.12 | Login with phone (OTP) as well as email | Email-only login | `includes/customer_auth.php:384` | M |
| 2.13 | Back-in-stock "Notify me" | Sold-out items are a dead end | `includes/partials/product_card.php:63` | M |
| 2.14 | Checkout `autocomplete` attributes; searchable district select tied to delivery charge | Faster mobile checkout | `storefront/cart/checkout.php` | S |
| 2.15 | Mail: per-order email history + Resend on order page; failed-mail alert; sender/login domain mismatch warning; SPF/DKIM check | Support load and silent mail failures | `admin/order_view.php`, `admin/mail_settings.php` | S–M |
| 2.16 | Seller portal: pagination, payout request, statement export, real dashboard | Lists unbounded; earnings read-only | `seller/orders.php`, `seller/products.php`, `seller/earnings.php` | M |
| 2.17 | Search: FULLTEXT + synonyms/keywords; log zero-result searches | LIKE-only; no typo/transliteration tolerance | `api/search_suggest.php:65-106` | M |

## P3 — Engineering health

| # | Item | Why | Where | Effort |
|---|------|-----|-------|--------|
| 3.1 | Safe deploy: build image in CI, health-check `readyz.php` after deploy, automatic rollback | Image built on prod server, no rollback, downtime per deploy | `.github/workflows/deploy.yml` | M–L |
| 3.2 | CI auth hardening: GitHub OIDC instead of static AWS keys; pin SSH host key | Long-lived keys; `StrictHostKeyChecking=no` | `deploy.yml:119` | S–M |
| 3.3 | Cron: lock helper (no overlapping runs), heartbeat in every job, output to logs not `/dev/null` | Silent cron failures; only 3 jobs report heartbeat | `cron/*`, `docker/cron/crontab` | S |
| 3.4 | Log rotation (Docker `logging:` limits, container log files) | Logs grow without bound | `docker-compose.yml` | S |
| 3.5 | Move runtime `CREATE/ALTER` (~45 statements, `*_ensure_*` helpers) into migrations; app DB user DML-only | Schema changes from page requests bypass migrations | `includes/functions.php`, `includes/recycle_bin.php`, etc. | M |
| 3.6 | One schema source of truth (`schema.sql` is missing ~25 migration tables) | Fresh installs from `schema.sql` are incomplete | `sql/schema.sql`, `migrations/` | M |
| 3.7 | PHPStan (level 3–5, baseline) + php-cs-fixer in CI | No static analysis | missing | S–M |
| 3.8 | Test runner script + docs; remove hard-coded prod hostnames from tests | 27 standalone scripts, no single entry point | `tests/` | M |
| 3.9 | Global exception/error handler with request ID + error tracking (Sentry/GlitchTip) | Errors scattered across ~87 catch blocks | missing | M |
| 3.10 | Activity log: filters, export, entity id + before/after diff | Hard to audit price/permission changes | `admin/activity.php`, `includes/functions.php:765` | M |
| 3.11 | Split large files (`includes/functions.php` 1,733 lines / 63 functions, etc.); remove duplicate `settings_save` | Maintainability | `includes/functions.php`, `admin/settings.php:13-19` | L |
| 3.12 | Block web access to `bin/ src/ migrations/ monitoring/ docker/ tests/`, `*.md`, `*.sql` | Whole repo is copied into the web root | `.htaccess`, `Dockerfile` | S |
| 3.13 | Separate login rate-limit scopes per panel | Storefront failed logins can lock out an admin | `includes/customer_auth.php:866`, `admin/includes/auth.php:29` | S |

## P4 — Later / optional

- Consistent confirmation modals (`data-confirm`) on every destructive action; shared page-header partial — `admin/vendor_commissions.php:174` has none
- Persistent notifications list (new order, pending vendor product, payout request) — `admin/includes/header.php:62`
- Profit report CSV / printable P&L — `admin/profitability.php`
- Pagination on vendors, suppliers, users, pages, banners lists
- Category delete: block or reassign when products exist — `admin/categories.php:16`
- Breadcrumb / Organization / ItemList structured data
- Unify import paths (CSV / Google Sheet / research) into one Import hub
- README / deploy-doc cleanup (README says "no Composer required" — not true); merge `Deployment.txt`, `DEPLOY.md`, `docs/DOCKER_DEPLOYMENT.md`
- Remove legacy partials (`product_card.legacy.php`, `footer.legacy.php`)
- Pin MySQL/Redis image patch versions; Dependabot/Renovate
- Remove literal password from the backup example in `docs/DOCKER_DEPLOYMENT.md:152-158` (rotate if it was ever used)

---

## Suggested sequence

| Phase | Timeline | Scope |
|-------|----------|-------|
| 1 | This week – Dec 31 | All **P0** (security fixes are ~1–2 days total; PHP upgrade, CI tests, backups in parallel) |
| 2 | January | P1.1 courier, P1.2 statuses, P1.6 phone, P1.7 bulk print, P1.4 SMS |
| 3 | February | P1.3 COD settlement, P1.5 payments, P1.8 manual orders, P1.9 risk check, P1.10 Pixel/GA4, P1.11 dashboard |
| 4 | March → | P2 items by business value (SEO/speed 2.1–2.3 first, then admin UX 2.5–2.9); P3 items alongside each sprint |

## Already solid (no action needed)

- SQL: prepared statements throughout; no injection found
- CSRF helpers used on nearly every form; sessions are HttpOnly/Secure/SameSite with per-panel names
- Login / reset / OTP rate limits; secure reset tokens (hashed, expiring, single-use)
- Seller and customer data isolation (vendor/customer scoping on every query)
- Fine-grained RBAC (83 permissions)
- Order status history, stock restore on cancel, inventory ledger, recycle bin
- Checkout anti-spam (honeypot, timing, one-time token), guest checkout, saved addresses, coupons, COD rules
- No N+1 queries in listings; file cache on shop/home; dynamic sitemap; clean product/category URLs
- Migrations with lock + up/down; monitoring stack with 27 alerts; health endpoints; no secrets committed

## Notes

- Mail System page redesign (Settings → Mail System) is done locally but **not yet committed**.
- Not verified: live dependency advisories, server-side backup state, and anything requiring the running app.
