# `src/Admin/` (`App\Admin`)

Admin-panel-only services, controllers, request handlers, and presenters.

## Dependency Rules
- May depend **only** on `App\Domain` (`src/Domain/`) and `App\Support` (`src/Support/`).
- Must **never** reference `App\Seller`, `seller/`, `storefront/`, `account/`, or `api/`.
- Existing `admin/*.php` files stay in place and migrate here incrementally only when a module is worked on.
