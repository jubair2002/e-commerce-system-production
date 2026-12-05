# `src/Seller/` (`App\Seller`)

Reserved namespace for vendor portal services, handlers, and tenant-scoped query/use-case classes (skeleton only; no vendor features or tables yet).

## Dependency Rules
- May depend **only** on `App\Domain` (`src/Domain/`) and `App\Support` (`src/Support/`).
- Must **never** reference `App\Admin`, `admin/`, `storefront/`, `account/`, or `api/`.
- Every future vendor database query must pass through a single central vendor-scoping layer with automated cross-tenant isolation tests.
