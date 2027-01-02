<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Domain\Order\OrderPlacementService;
use App\Domain\Order\OrderRejectedException;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Throwable;

/**
 * Answers the requests of other systems of the business, such as Jinishpotro AI, and logs
 * each one. docs/PRIVATE_API.md describes it for those who call it.
 *
 * Nothing in a request is trusted: products, prices, stock, delivery and coupons are looked
 * up here. An order takes two steps. The first prices it and returns a signed quote for the
 * customer to agree to. The second places it, if it is the order that was quoted and every
 * amount is still the same.
 */
final class PrivateApi
{
    private const QUOTE_SECONDS = 1800;
    private const MAX_BODY = 65536;
    private const MAX_LINES = 50;
    private const MAX_QUANTITY = 999;

    /** path => method, scope, function */
    private const ROUTES = [
        '/checkout-options' => ['GET', 'orders.quote', 'checkoutOptions'],
        '/quotes'           => ['POST', 'orders.quote', 'quote'],
        '/orders'           => ['POST', 'orders.create', 'order'],
    ];

    /** @var array<string, mixed> what goes into the log about this request */
    private array $entry = [];
    private bool $keepEntry = true;

    public function __construct(
        private PDO $pdo,
        private ApiClients $clients,
        private OrderPlacementService $orders,
        private string $appKey,
    ) {
    }

    /**
     * @param array{method: string, path: string, authorization: string, body: string, ip: string, secure: bool} $request
     * @return array{0: int, 1: array<string, mixed>, 2: array<string, string>} status, body and headers
     */
    public function handle(array $request): array
    {
        $started = hrtime(true);
        $this->keepEntry = true;
        $this->entry = [
            'request_id' => APP_REQUEST_ID,
            'client_id'  => null,
            'key_id'     => null,
            'method'     => substr((string)preg_replace('/[^A-Z]/', '', $request['method']), 0, 10),
            'path'       => substr((string)preg_replace('/[^\x21-\x7E]/', '?', $request['path']), 0, 100),
            'error_code' => null,
            'order_id'   => null,
            'detail'     => null,
            'ip_address' => $request['ip'],
        ];
        $headers = [];
        try {
            [$status, $data] = $this->answer($request);
            $body = ['data' => $data, 'request_id' => APP_REQUEST_ID];
        } catch (Throwable $e) {
            [$status, $error] = $this->describe($e);
            $body = ['error' => $error + ['request_id' => APP_REQUEST_ID]];
            if ($e instanceof ApiError && $e->retryAfter > 0) {
                $headers['Retry-After'] = (string)$e->retryAfter;
            }
            $this->entry['error_code'] = $error['code'];
            $this->entry['detail'] = mb_substr($this->entry['detail'] ?? implode(' ', $error['details'] ?? [$error['message']]), 0, 500);
        }
        if ($this->keepEntry) {
            try {
                $this->clients->log($this->entry + ['status' => $status, 'duration_ms' => intdiv(hrtime(true) - $started, 1000000)]);
            } catch (Throwable $e) {
                // An order is still traceable: order_requests has the client's id, in its key, and the confirmation
                error_log('[req:' . APP_REQUEST_ID . '] Private API request not logged: ' . $e->getMessage());
            }
        }
        return [$status, $body, $headers];
    }

    /** @return array{0: int, 1: array<string, mixed>} status and error */
    private function describe(Throwable $e): array
    {
        if ($e instanceof ApiError) {
            return [$e->status, ['code' => $e->errorCode, 'message' => $e->getMessage()]];
        }
        if ($e instanceof OrderRejectedException) {
            if ($e->reason === 'price_changed') {
                return [409, ['code' => 'PRICE_CHANGED', 'message' => 'The price, a fee or the advance has changed. Ask for a new quote and show it to the customer.']];
            }
            // These were written for the cart page
            $reasons = preg_replace(['/^An item in your cart /', '/ and was removed( from your cart)?\.$/', '/ Cart quantity updated\.$/'], ['An item ', '.', ''], $e->errors);
            return [422, ['code' => 'ORDER_REJECTED', 'message' => 'This cannot be ordered.', 'details' => array_values($reasons)]];
        }
        error_log(sprintf('[req:%s] Private API: %s: %s in %s:%d', APP_REQUEST_ID, get_class($e), $e->getMessage(), $e->getFile(), $e->getLine()));
        return [500, ['code' => 'INTERNAL_ERROR', 'message' => 'Something went wrong here. The same request can safely be sent again.']];
    }

    /** @return array{0: int, 1: array<string, mixed>} status and data */
    private function answer(array $request): array
    {
        if (!$request['secure']) {
            throw $this->refusal($request['ip'], new ApiError(403, 'HTTPS_REQUIRED', 'Use https. Replace a key that was sent without it.'));
        }
        $client = $this->authenticate($request['authorization'], $request['ip']);

        $route = self::ROUTES[$request['path']] ?? throw new ApiError(404, 'NOT_FOUND', 'There is nothing at this address.');
        [$method, $scope, $function] = $route;
        if ($request['method'] !== $method) {
            throw new ApiError(405, 'METHOD_NOT_ALLOWED', "Use {$method} here.");
        }
        if (!in_array($scope, explode(',', $client['scopes']), true)) {
            throw new ApiError(403, 'FORBIDDEN', "This key may not do that. It needs {$scope}.");
        }
        if ((int)setting('maintenance_mode', '0') === 1) {
            throw new ApiError(503, 'STORE_CLOSED', 'The store is closed for maintenance.', 300);
        }
        return $this->{$function}($client, $method === 'GET' ? [] : $this->json($request['body']), $request['ip']);
    }

    /** @return array<string, mixed> the client */
    private function authenticate(string $authorization, string $ip): array
    {
        $client = null;
        if (preg_match('/^(?i:Bearer) +jp_([0-9a-f]{16})_([0-9a-f]{64})$/D', $authorization, $key)) {
            $this->entry['key_id'] = $key[1];
            $client = $this->clients->find($key[1], $key[2]);
        }
        $this->entry['client_id'] = $client ? (int)$client['id'] : null;
        if (!$client || $client['revoked_at'] !== null) {
            $this->entry['detail'] = match (true) {
                $client !== null                   => 'The key is revoked.',
                $this->entry['key_id'] !== null    => 'The key is wrong.',
                default                            => 'There is no key, or it is malformed.',
            };
            throw $this->refusal($ip, new ApiError(401, 'UNAUTHORIZED', 'Send a valid key as "Authorization: Bearer <key>".'));
        }
        if ($client['allowed_ips'] !== '' && !ip_in_cidrs($ip, explode(',', $client['allowed_ips']))) {
            throw $this->refusal($ip, new ApiError(403, 'IP_NOT_ALLOWED', 'This key may not be used from this address.'));
        }

        $limit = (int)$client['rate_per_minute'];
        $requests = \RateLimiter::hit("api:client:{$client['id']}", 60);
        if ($requests > $limit) {
            $this->keepEntry = $requests === $limit + 1;
            throw new ApiError(429, 'RATE_LIMITED', "This key may send {$limit} requests a minute.", 60);
        }
        return $client;
    }

    /** Callers without a valid key cannot fill the log: after 20 tries they are only turned away. */
    private function refusal(string $ip, ApiError $error): ApiError
    {
        if (\RateLimiter::hit("api:refused:{$ip}", 900) <= 20) {
            return $error;
        }
        $this->keepEntry = false;
        return new ApiError(429, 'RATE_LIMITED', 'Too many refused requests from this address.', 900);
    }

    // ------------------------------------------------------------------ Requests

    /** @return array{0: int, 1: array<string, mixed>} */
    private function checkoutOptions(): array
    {
        $delivery = [];
        foreach ($this->pdo->query("SELECT * FROM shipping_methods WHERE status = 'active' ORDER BY position, id") as $method) {
            $delivery[] = [
                'id'          => (int)$method['id'],
                'name'        => $method['name'],
                'zone'        => $method['zone'],
                'cost'        => self::money($method['cost']),
                'free_over'   => (float)$method['free_over'] > 0 ? self::money($method['free_over']) : null,
                'min_days'    => $method['min_days'] === null ? null : (int)$method['min_days'],
                'max_days'    => $method['max_days'] === null ? null : (int)$method['max_days'],
                'cod_allowed' => (bool)$method['cod_allowed'],
            ];
        }
        $payment = [];
        if ((int)setting('cod_enabled', '1') === 1) {
            [$min, $max] = [(float)setting('cod_min_order', '0'), (float)setting('cod_max_order', '0')];
            $payment[] = [
                'id'        => 'cod',
                'fee'       => self::money(setting('cod_fee', '0')),
                'min_order' => $min > 0 ? self::money($min) : null,
                'max_order' => $max > 0 ? self::money($max) : null,
            ];
        }
        if ((int)setting('bank_transfer_enabled', '0') === 1) {
            $payment[] = ['id' => 'bank_transfer', 'instructions' => (string)setting('bank_transfer_instructions', '')];
        }
        return [200, [
            'currency'         => 'BDT',
            'shipping_methods' => $delivery,
            'payment_methods'  => $payment,
            'email_required'   => (int)setting('require_email', '0') === 1,
            'accepts_orders'   => $this->acceptsGuests(),
        ]];
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function quote(array $client, array $input): array
    {
        [$quantities, $details] = $this->orderFrom($input);
        $this->requireGuests();
        $quote = $this->orders->quote($quantities, $details);
        $totals = $quote['totals'];
        $expires = time() + self::QUOTE_SECONDS;

        return [200, [
            'quote_token' => $this->sign([
                'client'  => (int)$client['id'],
                'id'      => bin2hex(random_bytes(16)),
                'expires' => $expires,
                'order'   => self::fingerprint($quantities, $details),
                'price'   => $quote['price_hash'],
            ]),
            'expires_at' => gmdate('Y-m-d\TH:i:s\Z', $expires),
            'currency'   => 'BDT',
            'items'      => array_map(fn(array $line): array => [
                'product_id'  => (int)$line['product_id'],
                'variant_id'  => $line['variant_id'] ? (int)$line['variant_id'] : null,
                'name'        => $line['product_name'],
                'option'      => $line['variant_label'] ?: null,
                'unit_price'  => self::money($line['unit_price']),
                'quantity'    => (int)$line['qty'],
                'line_total'  => self::money($line['line_total']),
                'is_preorder' => !empty($line['product']['is_preorder']),
            ], $quote['items']),
            'subtotal'         => self::money($totals['subtotal']),
            'discount'         => self::money($totals['discount']),
            'shipping_fee'     => self::money($totals['shipping_fee']),
            'cod_fee'          => self::money($totals['cod_fee']),
            'total'            => self::money($totals['total']),
            'advance_required' => self::money($quote['advance_required']),
            'shipping_method'  => $totals['shipping_method']['name'],
            'payment_method'   => $details['payment_method'],
        ]];
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function order(array $client, array $input, string $ip): array
    {
        $input = self::fields($input, '', ['quote_token', 'confirmation_id', 'order']);
        $confirmation = self::text($input, '', 'confirmation_id', 200);
        if (!preg_match('/^[\x21-\x7E]+$/D', $confirmation)) {
            throw self::invalid('confirmation_id is the id of the message in which the customer agreed, without spaces.');
        }
        [$quantities, $details] = $this->orderFrom($input['order'], 'order.');
        $quote = $this->open(self::text($input, '', 'quote_token', 1000), (int)$client['id']);
        if (!hash_equals($quote['order'], self::fingerprint($quantities, $details))) {
            throw new ApiError(409, 'QUOTE_MISMATCH', 'This is not the order that was quoted. Ask for a new quote and show it to the customer.');
        }

        // One quote is one order. A repeat gets the first order back, however late it comes.
        $key = "api:{$client['id']}:{$quote['id']}";
        if (!$this->orders->wasPlaced($key)) {
            if ($quote['expires'] < time()) {
                throw new ApiError(409, 'QUOTE_EXPIRED', 'The quote has expired. Ask for a new one and show it to the customer.');
            }
            $this->requireGuests();
            $this->limitOrdersPerPhone($details['customer_phone']);
        }
        $placed = $this->orders->placeOnce($key, $quantities, $details + [
            'ip_address' => $ip, 'placed_through' => $client['name'], 'confirmation_id' => $confirmation,
        ], $quote['price']);
        $this->entry['order_id'] = $placed['order_id'];
        $this->entry['detail'] = ($placed['replayed'] ? 'Repeat, already placed. ' : '') . "Customer's confirmation: {$confirmation}";
        try {
            $this->orders->announce($placed);
        } catch (Throwable $e) {
            // The order is placed, so a failed email must not look like a failed order
            error_log('[req:' . APP_REQUEST_ID . "] Order {$placed['order_number']} not announced: " . $e->getMessage());
        }

        $st = $this->pdo->prepare(
            'SELECT order_number, status, created_at, subtotal, discount_total, shipping_fee, cod_fee, total, advance_required, payment_method FROM orders WHERE id = ?'
        );
        $st->execute([$placed['order_id']]);
        $order = $st->fetch(PDO::FETCH_ASSOC);
        return [$placed['replayed'] ? 200 : 201, [
            'order_number'     => $order['order_number'],
            'status'           => $order['status'],
            'placed_at'        => (new DateTimeImmutable($order['created_at']))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
            'currency'         => 'BDT',
            'subtotal'         => self::money($order['subtotal']),
            'discount'         => self::money($order['discount_total']),
            'shipping_fee'     => self::money($order['shipping_fee']),
            'cod_fee'          => self::money($order['cod_fee']),
            'total'            => self::money($order['total']),
            'advance_required' => self::money($order['advance_required']),
            'payment_method'   => $order['payment_method'],
            'already_placed'   => $placed['replayed'],
        ]];
    }

    // ------------------------------------------------------------------ Rules of the store

    /** The API cannot prove that a customer owns an account, so its orders are guest orders. */
    private function acceptsGuests(): bool
    {
        return (int)setting('guest_checkout', '1') === 1;
    }

    private function requireGuests(): void
    {
        if (!$this->acceptsGuests()) {
            throw new ApiError(403, 'ACCOUNT_REQUIRED', 'The store only takes orders from customers who are signed in on the website.');
        }
    }

    /** Checkout limits orders per address. All API orders come from one address, so here it is per phone. */
    private function limitOrdersPerPhone(string $phone): void
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM orders WHERE created_at >= NOW() - INTERVAL 30 MINUTE AND RIGHT(customer_phone, 11) = ?');
        $st->execute([substr($phone, -11)]);
        if ((int)$st->fetchColumn() >= (int)setting('antispam_orders_limit', '5')) {
            throw new ApiError(429, 'ORDER_LIMIT_REACHED', 'Too many orders for this phone number in the last 30 minutes.', 1800);
        }
    }

    // ------------------------------------------------------------------ Reading a request

    /** @return array<string, mixed> */
    private function json(string $body): array
    {
        if (strlen($body) > self::MAX_BODY) {
            throw new ApiError(413, 'REQUEST_TOO_LARGE', 'The request body may be up to 64 KB.');
        }
        $input = json_decode($body, true, 16);
        if (!is_array($input)) {
            throw self::invalid('The request body must be a JSON object.');
        }
        return $input;
    }

    /** @return array{0: array<string, int>, 1: array<string, mixed>} quantities and details for OrderPlacementService */
    private function orderFrom(mixed $order, string $at = ''): array
    {
        $order = self::fields($order, $at, ['items', 'customer', 'shipping', 'payment_method'], ['coupon_code', 'notes']);
        if (!is_array($order['items']) || !array_is_list($order['items']) || !$order['items'] || count($order['items']) > self::MAX_LINES) {
            throw self::invalid("{$at}items must be a list of 1 to " . self::MAX_LINES . ' items.');
        }
        $quantities = [];
        foreach ($order['items'] as $i => $item) {
            $item = self::fields($item, "{$at}items[{$i}].", ['product_id', 'quantity'], ['variant_id']);
            $line = self::number($item['product_id'], "{$at}items[{$i}].product_id", 4294967295) . ':'
                . (isset($item['variant_id']) ? self::number($item['variant_id'], "{$at}items[{$i}].variant_id", 4294967295) : 0);
            if (isset($quantities[$line])) {
                throw self::invalid("{$at}items[{$i}] is in the list twice. Add the quantities.");
            }
            $quantities[$line] = self::number($item['quantity'], "{$at}items[{$i}].quantity", self::MAX_QUANTITY);
        }
        ksort($quantities);

        $customer = self::fields($order['customer'], "{$at}customer.", ['name', 'phone'], ['email']);
        $shipping = self::fields($order['shipping'], "{$at}shipping.", ['address', 'city', 'method_id'], ['zip']);
        $details = [
            'customer_name'      => self::text($customer, "{$at}customer.", 'name', 150),
            'customer_phone'     => self::text($customer, "{$at}customer.", 'phone', 40),
            'customer_email'     => self::text($customer, "{$at}customer.", 'email', 150),
            'shipping_address'   => self::text($shipping, "{$at}shipping.", 'address', 1000),
            'shipping_city'      => self::text($shipping, "{$at}shipping.", 'city', 100),
            'shipping_zip'       => self::text($shipping, "{$at}shipping.", 'zip', 20),
            'shipping_method_id' => self::number($shipping['method_id'], "{$at}shipping.method_id", 4294967295),
            'payment_method'     => self::text($order, $at, 'payment_method', 40),
            'coupon_code'        => self::text($order, $at, 'coupon_code', 40),
            'notes'              => self::text($order, $at, 'notes', 1000),
        ];
        // Checkout can be set to do without a phone number. Here it is how orders are limited.
        if (!preg_match('/^(\+?88)?01[3-9]\d{8}$/D', $details['customer_phone'])) {
            throw new OrderRejectedException(['Please enter a valid 11-digit Bangladesh phone number (e.g. 01712345678).']);
        }
        return [$quantities, $details];
    }

    /**
     * An object with these fields and no others, so that a price or total is refused, not ignored.
     *
     * @param string[] $required
     * @param string[] $optional
     * @return array<string, mixed>
     */
    private static function fields(mixed $value, string $at, array $required, array $optional = []): array
    {
        if (!is_array($value) || ($value && array_is_list($value))) {
            throw self::invalid(($at === '' ? 'The request body' : rtrim($at, '.')) . ' must be an object.');
        }
        foreach (array_keys($value) as $name) {
            if (!in_array($name, [...$required, ...$optional], true)) {
                throw self::invalid($at . mb_substr((string)$name, 0, 50) . ' is not a field of this request.');
            }
        }
        foreach ($required as $name) {
            if (!isset($value[$name])) {
                throw self::invalid("{$at}{$name} is required.");
            }
        }
        return $value;
    }

    private static function text(array $from, string $at, string $name, int $max): string
    {
        $text = $from[$name] ?? '';
        if (!is_string($text) || mb_strlen($text) > $max) {
            throw self::invalid("{$at}{$name} must be text of up to {$max} characters.");
        }
        return trim($text);
    }

    private static function number(mixed $value, string $name, int $max): int
    {
        if (!is_int($value) || $value < 1 || $value > $max) {
            throw self::invalid("{$name} must be a whole number from 1 to {$max}.");
        }
        return $value;
    }

    private static function invalid(string $message): ApiError
    {
        return new ApiError(400, 'INVALID_REQUEST', $message);
    }

    // ------------------------------------------------------------------ Quotes

    /** The same for the same order, however it was written down. */
    private static function fingerprint(array $quantities, array $details): string
    {
        return hash('sha256', json_encode([$quantities, $details], JSON_THROW_ON_ERROR));
    }

    /** @param array<string, mixed> $quote */
    private function sign(array $quote): string
    {
        $text = rtrim(strtr(base64_encode(json_encode($quote, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
        return $text . '.' . $this->signature($text);
    }

    /** @return array<string, mixed> a quote that this store gave to this client */
    private function open(string $token, int $clientId): array
    {
        [$text, $signature] = explode('.', $token . '.');
        $quote = hash_equals($this->signature($text), $signature)
            ? json_decode((string)base64_decode(strtr($text, '-_', '+/')), true)
            : null;
        if (!is_array($quote) || $quote['client'] !== $clientId) {
            throw new ApiError(422, 'QUOTE_INVALID', 'quote_token is not a quote that was given to this key.');
        }
        return $quote;
    }

    private function signature(string $text): string
    {
        return hash_hmac('sha256', $text, hash_hmac('sha256', 'private-api-quote', $this->appKey, true));
    }

    private static function money(mixed $amount): string
    {
        return number_format((float)$amount, 2, '.', '');
    }
}
