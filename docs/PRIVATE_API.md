# Private API

Lets another system of the business, such as Jinishpotro AI, price and place orders in this
store. It is for servers only: a key must never reach a browser, an app or a language model.

Base address: `https://jinishpotro.store/api/v1`

## Keys

An admin creates a key in **Admin > API Access**. It is shown once; the store keeps only a
hash. Send it with every request:

```
Authorization: Bearer jp_<id>_<secret>
```

| A key may have | Allows |
|---|---|
| `orders.quote` | `GET /checkout-options`, `POST /quotes` |
| `orders.create` | the same, and `POST /orders` |

A key can be tied to IP addresses and has a limit of requests per minute. To replace one, create
a new key, switch over, then revoke the old one. A revoked key stops working immediately.

## Placing an order

1. Collect what the customer wants.
2. `POST /quotes` and show the customer the items, delivery, `total` and `advance_required` **from
   the answer**, not from the conversation.
3. Wait for the customer to agree.
4. `POST /orders` with the same order, the `quote_token` and the id of the message in which the
   customer agreed.
5. Tell the customer the order is placed only after a `200` or `201`, with the `order_number` from
   the answer.

The store checks the products, prices, stock, delivery, payment method and coupon itself. It
places the order only if it is exactly the one that was quoted to the same key, and every amount
is still the same: each price, the discount, the fees, the total and the advance.

A quote lasts 30 minutes and does not set stock aside.

### The customer's agreement

`confirmation_id` is required. The store saves it with the order and keeps it. It is evidence
supplied by the caller, **not** something the store has verified: the store cannot see the
conversation, so it cannot check that the message exists or that the customer really agreed. That
is the caller's responsibility. Decide it in code, not in the model, and keep the message.

### Repeating a request

One quote is at most one order. If the answer to `POST /orders` does not arrive, send the same
request again: it returns the first order with `already_placed: true`, also after the quote has
expired. Do not ask for a new quote in that case, because that would be a second order.
The `confirmation_id` of the first request is the one that is kept.

## `GET /checkout-options`

Delivery methods (their `id` is the `shipping.method_id` of an order), payment methods, and whether
the store takes orders through the API at the moment.

## `POST /quotes`

```json
{
  "items": [
    {"product_id": 12, "quantity": 2},
    {"product_id": 15, "variant_id": 31, "quantity": 1}
  ],
  "customer": {"name": "Rahima Khatun", "phone": "01712345678", "email": "rahima@example.com"},
  "shipping": {"address": "House 1, Road 2", "city": "Dhaka", "zip": "1207", "method_id": 1},
  "payment_method": "cod",
  "coupon_code": "EID10",
  "notes": "Call first"
}
```

Optional: `variant_id` (required for products with options), `email` (unless the store requires
it), `zip`, `coupon_code`, `notes`. Any other field, such as a price, is refused.

```json
{
  "data": {
    "quote_token": "eyJjbGllbnQi...",
    "expires_at": "2027-01-02T10:30:00Z",
    "currency": "BDT",
    "items": [
      {"product_id": 12, "variant_id": null, "name": "Mug", "option": null, "unit_price": "500.00",
       "quantity": 2, "line_total": "1000.00", "is_preorder": false}
    ],
    "subtotal": "1000.00",
    "discount": "0.00",
    "shipping_fee": "60.00",
    "cod_fee": "10.00",
    "total": "1070.00",
    "advance_required": "0.00",
    "shipping_method": "Inside Dhaka",
    "payment_method": "cod"
  },
  "request_id": "9f0c2a7be41d5e63"
}
```

Amounts are text with two decimals, in taka. Times are UTC. `advance_required` is what the
customer pays in advance for pre-order items; it is part of `total`.

## `POST /orders`

```json
{
  "quote_token": "eyJjbGllbnQi...",
  "confirmation_id": "wamid.HBgNODgwMTcxMjM0NTY3OA",
  "order": { "...": "exactly what was sent to /quotes" }
}
```

`201` for a new order, `200` for a repeat:

```json
{
  "data": {
    "order_number": "ORD-202701-04821",
    "status": "pending",
    "placed_at": "2027-01-02T10:04:12Z",
    "currency": "BDT",
    "subtotal": "1000.00",
    "discount": "0.00",
    "shipping_fee": "60.00",
    "cod_fee": "10.00",
    "total": "1070.00",
    "advance_required": "0.00",
    "payment_method": "cod",
    "already_placed": false
  },
  "request_id": "4be1f6a09c3d7721"
}
```

Orders are guest orders. The API cannot link one to a customer account, because it cannot prove
that the customer owns it.

## Errors

```json
{"error": {"code": "ORDER_REJECTED", "message": "This cannot be ordered.",
  "details": ["Only 2 units of \"Mug\" are available."], "request_id": "0d5c..."}}
```

| Status | Code | What to do |
|---|---|---|
| 400 | `INVALID_REQUEST` | Fix the request. `message` names the field. |
| 401 | `UNAUTHORIZED` | The key is missing, wrong or revoked. |
| 403 | `HTTPS_REQUIRED`, `IP_NOT_ALLOWED`, `FORBIDDEN` | Fix the setup, or the key's permissions. |
| 403 | `ACCOUNT_REQUIRED` | The store does not take guest orders. Send the customer to the website. |
| 404, 405 | `NOT_FOUND`, `METHOD_NOT_ALLOWED` | Fix the address or method. |
| 409 | `PRICE_CHANGED`, `QUOTE_EXPIRED`, `QUOTE_MISMATCH` | Ask for a new quote and show it to the customer again. |
| 413 | `REQUEST_TOO_LARGE` | At most 64 KB. |
| 422 | `ORDER_REJECTED` | `details` can be shown to the customer: sold out, invalid phone, unusable coupon. |
| 422 | `QUOTE_INVALID` | The token is damaged or belongs to another key. |
| 429 | `RATE_LIMITED`, `ORDER_LIMIT_REACHED` | Wait for `Retry-After` seconds. The second is per phone number. |
| 500 | `INTERNAL_ERROR` | Send the same request again. Report the `request_id` if it stays. |
| 503 | `STORE_CLOSED` | Maintenance. Try again later. |

## The log

Every request is listed in **Admin > API Access** with its key, result, order and confirmation,
without the customer's details, and is kept for a year. Repeated requests over a limit are not
all listed. Use the `request_id` to find one.
