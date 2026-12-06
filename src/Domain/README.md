# `src/Domain/` (`App\Domain`)

Shared, framework-agnostic business rules and domain logic:
- Stock & inventory allocation rules
- Order lifecycle & calculations
- Coupons & pricing rules
- Shipping calculation rules
- Commission & vendor payouts (reserved)

## Dependency Rules
- **Depends on nothing** (`Admin`, `Seller`, `Support`, `storefront`, `account`, `api`, and HTTP globals are forbidden).
- Pure PHP 8.0+ classes/functions only, keeping future framework (e.g. Laravel) migration low-cost.
