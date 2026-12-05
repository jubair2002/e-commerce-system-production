# `src/Support/` (`App\Support`)

Small shared infrastructure utilities, panel resolver/guard wrappers, and cross-panel helpers.

## Dependency Rules
- Must **never** reference `App\Admin`, `App\Seller`, `admin/`, `seller/`, `storefront/`, `account/`, or `api/`.
- Keep thin and framework-agnostic so `Admin`, `Seller`, `storefront`, `account`, and `api` can share utilities safely.
