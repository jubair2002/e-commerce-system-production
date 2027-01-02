<?php

declare(strict_types=1);

namespace App\Domain\Order;

use App\Domain\Catalog\Visibility;
use InvalidArgumentException;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;

/**
 * Places orders: checks the details, works out the totals, writes the order with its
 * lines, and takes the stock, all in one transaction.
 *
 * An internal operation, not an API. Callers decide who may order and limit how often.
 * Needs includes/shop_bootstrap.php, and $pdo must be db(), which the stock and cart
 * functions use too.
 *
 * $details are the DETAILS keys below. There is no way to pass a price or a total.
 */
final class OrderPlacementService
{
    private const DETAILS = [
        'customer_id'        => null,
        'customer_name'      => '',
        'customer_phone'     => '',
        'customer_email'     => '',
        'shipping_address'   => '',
        'shipping_city'      => '',
        'shipping_zip'       => '',
        'shipping_method_id' => 0,
        'payment_method'     => '',
        'coupon_code'        => '',
        'notes'              => '',
        'ip_address'         => '',
        'save_address'       => false, // add the address to the customer's address book
        'placed_through'     => '', // name of the system that sent the order, for the order history
        'confirmation_id'    => '', // what that system gives as proof that the customer agreed, kept by placeOnce()
    ];

    private const DEADLOCK = 1213; // MySQL's error number

    public function __construct(private PDO $pdo)
    {
    }

    /**
     * What is wrong with the details, in the order the checkout form shows them.
     *
     * @param array<string, mixed> $cart from cart_load() or cart_price_items()
     * @param array<string, mixed> $details
     * @return string[] empty when the order can be placed
     */
    public function validate(array $cart, array $details): array
    {
        $details = self::normalize($details);
        return $this->check($cart, $details, $this->shippingMethod($details['shipping_method_id']));
    }

    /**
     * What an order would cost now. Writes nothing and sets no stock aside. Unlike checkout,
     * which leaves it off, a coupon that cannot be used is a reason to reject.
     *
     * @param array<string, int> $quantities see placeOnce()
     * @param array<string, mixed> $details
     * @return array{items: array<int, array<string, mixed>>, totals: array<string, mixed>, advance_required: float, price_hash: string}
     *               price_hash stands for every amount in the quote, for placeOnce()
     * @throws OrderRejectedException
     */
    public function quote(array $quantities, array $details): array
    {
        self::requireQuantities($quantities);
        $details = self::normalize($details);
        $cart = cart_price_items($quantities);
        $method = $this->requireAcceptable($cart, $details);
        foreach ($cart['items'] as $line) {
            if ($line['variant_id'] && !$line['variant']) {
                throw new OrderRejectedException(["\"{$line['product_name']}\" has no options to choose from."]);
            }
        }
        $totals = cart_totals($cart, (int)$method['id'], $details['coupon_code'], $details['payment_method']);
        if ($details['coupon_code'] !== '' && !$totals['coupon']) {
            throw new OrderRejectedException([$totals['coupon_error'] ?: 'This coupon cannot be used.']);
        }
        return [
            'items'            => $cart['items'],
            'totals'           => $totals,
            'advance_required' => preorder_advance($cart['items'], (float)$totals['subtotal'], (float)$totals['discount']),
            'price_hash'       => self::priceHash($cart['items'], $totals),
        ];
    }

    /**
     * Place an order for a cart that was priced from the database: cart_load() for a shopper.
     * Code that receives items from outside uses placeOnce().
     *
     * Call announce() with the result afterwards. It is separate so that a failed email
     * cannot look like a failed order.
     *
     * @param array<string, mixed> $cart
     * @param array<string, mixed> $details
     * @return array<string, mixed> order_id, order_number, total, customer_name, customer_phone, customer_email, vendor_orders, replayed
     * @throws OrderRejectedException
     */
    public function place(array $cart, array $details): array
    {
        return $this->write($cart, self::normalize($details));
    }

    /**
     * Place an order for callers without a browser session, such as an API. Takes products
     * and quantities only and prices them here. Any shortage rejects the whole order.
     *
     * Repeating a request with the same key returns the first order with 'replayed' => true
     * and places nothing. A rejected request can be repeated with the same key.
     *
     * @param string $key 8 to 100 visible ASCII characters. Start it with the caller's name,
     *                    so that two callers cannot use the same one.
     * @param array<string, int> $quantities ["productId:variantId" => quantity], variant 0 for simple products
     * @param array<string, mixed> $details
     * @param string|null $agreedPrice The price_hash of the quote() the customer agreed to. The
     *                                 order is rejected if any amount is different by now.
     * @return array<string, mixed> see place()
     * @throws OrderRejectedException
     */
    public function placeOnce(string $key, array $quantities, array $details, ?string $agreedPrice = null): array
    {
        if (!preg_match('/^[\x21-\x7E]{8,100}$/D', $key)) {
            throw new InvalidArgumentException('An order request key has 8 to 100 visible ASCII characters.');
        }
        self::requireQuantities($quantities);
        $details = self::normalize($details);
        ksort($quantities);
        $hash = hash('sha256', json_encode([$quantities, array_diff_key($details, ['ip_address' => 1, 'placed_through' => 1, 'confirmation_id' => 1])], JSON_THROW_ON_ERROR));

        // Repeats that arrive together wait here for the first one
        $lock = 'jp_order:' . sha1($key);
        if ((int)$this->value('SELECT GET_LOCK(?, 10)', [$lock]) !== 1) {
            throw new RuntimeException('This order is still being placed.');
        }
        try {
            $st = $this->pdo->prepare(
                'SELECT r.request_hash, o.id, o.order_number, o.total, o.customer_name, o.customer_phone, o.customer_email
                 FROM order_requests r LEFT JOIN orders o ON o.id = r.order_id
                 WHERE r.idempotency_key = ?'
            );
            $st->execute([$key]);
            $earlier = $st->fetch(PDO::FETCH_ASSOC);
            if ($earlier) {
                if (!hash_equals($earlier['request_hash'], $hash)) {
                    throw new OrderRejectedException(['This request key was already used for a different order.']);
                }
                if ($earlier['id'] === null) {
                    throw new OrderRejectedException(['The order placed with this request key no longer exists.']);
                }
                return [
                    'order_id'       => (int)$earlier['id'],
                    'order_number'   => $earlier['order_number'],
                    'total'          => (float)$earlier['total'],
                    'customer_name'  => $earlier['customer_name'],
                    'customer_phone' => (string)$earlier['customer_phone'],
                    'customer_email' => $earlier['customer_email'],
                    'vendor_orders'  => [],
                    'replayed'       => true,
                ];
            }
            return $this->write(cart_price_items($quantities), $details, $key, $hash, $agreedPrice);
        } finally {
            $this->value('SELECT RELEASE_LOCK(?)', [$lock]);
        }
    }

    /** Whether placeOnce() has already placed an order with this key. */
    public function wasPlaced(string $key): bool
    {
        return (bool)$this->value('SELECT COUNT(*) FROM order_requests WHERE idempotency_key = ?', [$key]);
    }

    /**
     * Tell the rest of the shop about a new order: emails, analytics and vendors.
     * Does nothing for a repeated request, which was announced the first time.
     *
     * @param array<string, mixed> $placed from place() or placeOnce()
     */
    public function announce(array $placed): void
    {
        if ($placed['replayed']) {
            return;
        }
        hook_fire('order.placed', [
            'order_id'       => $placed['order_id'],
            'order_number'   => $placed['order_number'],
            'total'          => $placed['total'],
            'customer_name'  => $placed['customer_name'],
            'customer_phone' => $placed['customer_phone'],
            'customer_email' => $placed['customer_email'],
        ]);
        if (!empty($placed['vendor_orders'])) {
            hook_fire('vendor.order.placed', [
                'order_id'      => $placed['order_id'],
                'order_number'  => $placed['order_number'],
                'vendor_orders' => $placed['vendor_orders'],
            ]);
            OrderSplitService::notifyVendorsNewOrder($this->pdo, $placed['order_number'], $placed['vendor_orders']);
        }
    }

    /** @param array<string, int> $quantities */
    private static function requireQuantities(array $quantities): void
    {
        foreach ($quantities as $line => $quantity) {
            if (!preg_match('/^[1-9]\d*:\d+$/D', (string)$line) || !is_int($quantity) || $quantity < 1) {
                throw new InvalidArgumentException('Quantities look like ["productId:variantId" => 1].');
            }
        }
    }

    /** One value for everything a customer agrees to pay: line prices, discount, fees, total and advance. */
    private static function priceHash(array $items, array $totals): string
    {
        $money = static fn(mixed $amount): string => number_format((float)$amount, 2, '.', '');
        $lines = [];
        foreach ($items as $item) {
            $lines[(int)$item['product_id'] . ':' . (int)$item['variant_id']] = [(int)$item['qty'], $money($item['unit_price']), !empty($item['product']['is_preorder'])];
        }
        ksort($lines);
        $amounts = array_map($money, [
            $totals['subtotal'], $totals['discount'], $totals['shipping_fee'], $totals['cod_fee'], $totals['total'],
            preorder_advance($items, (float)$totals['subtotal'], (float)$totals['discount']),
        ]);
        return hash('sha256', json_encode([$lines, $amounts], JSON_THROW_ON_ERROR));
    }

    /**
     * @param array<string, mixed> $details
     * @return array<string, mixed> every DETAILS key, in that order
     */
    private static function normalize(array $details): array
    {
        if ($unknown = array_diff_key($details, self::DETAILS)) {
            throw new InvalidArgumentException('Unknown order details: ' . implode(', ', array_keys($unknown)));
        }
        $clean = [];
        foreach (self::DETAILS as $key => $default) {
            $value = $details[$key] ?? $default;
            $clean[$key] = match ($key) {
                'customer_id'        => $value ? (int)$value : null,
                'shipping_method_id' => (int)$value,
                'save_address'       => (bool)$value,
                default              => trim((string)$value),
            };
        }
        return $clean;
    }

    /** @return string[] */
    private function check(array $cart, array $details, ?array $method): array
    {
        $errors = [];
        if ($details['customer_name'] === '') {
            $errors[] = 'Full name is required.';
        }

        if ((int)setting('require_phone', '1') === 1) {
            if ($details['customer_phone'] === '') {
                $errors[] = 'Phone number is required.';
            } elseif (!preg_match('/^(\+?88)?01[3-9]\d{8}$/', $details['customer_phone'])) {
                $errors[] = 'Please enter a valid 11-digit Bangladesh phone number (e.g. 01712345678).';
            }
        }

        if ((int)setting('require_email', '0') === 1 && $details['customer_email'] === '') {
            $errors[] = 'Email address is required.';
        } elseif ($details['customer_email'] !== '' && !filter_var($details['customer_email'], FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Please enter a valid email address.';
        }

        if ($details['shipping_address'] === '') {
            $errors[] = 'Delivery address is required.';
        }
        if ($details['shipping_city'] === '') {
            $errors[] = 'City / District is required.';
        }
        if (!$method) {
            $errors[] = 'Please select a valid delivery method.';
        }

        $codEnabled = (int)setting('cod_enabled', '1') === 1;
        $allowedPayments = [];
        if ($codEnabled) {
            $allowedPayments[] = 'cod';
        }
        if ((int)setting('bank_transfer_enabled', '0') === 1) {
            $allowedPayments[] = 'bank_transfer';
        }
        if (!in_array($details['payment_method'], $allowedPayments, true)) {
            $errors[] = 'Please choose a valid and enabled payment method.';
        }

        if ($details['payment_method'] === 'cod') {
            $codMin = (float)setting('cod_min_order', '0');
            $codMax = (float)setting('cod_max_order', '0');
            $subtotal = (float)($cart['subtotal'] ?? 0.0);
            if (!$codEnabled) {
                $errors[] = 'Cash on Delivery is currently disabled.';
            }
            if ($method && empty($method['cod_allowed'])) {
                $errors[] = 'The selected shipping method does not support Cash on Delivery.';
            }
            if ($codMin > 0 && $subtotal < $codMin) {
                $errors[] = 'Minimum order amount for Cash on Delivery is ' . format_price($codMin) . '.';
            }
            if ($codMax > 0 && $subtotal > $codMax) {
                $errors[] = 'Maximum order amount for Cash on Delivery is ' . format_price($codMax) . '.';
            }
        }

        return $errors;
    }

    /**
     * @return array<string, mixed> the shipping method
     * @throws OrderRejectedException when this cart cannot be ordered with these details
     */
    private function requireAcceptable(array $cart, array $details): array
    {
        // Alerts mean the cart no longer holds what the customer asked for
        if (!empty($cart['alerts'])) {
            throw new OrderRejectedException($cart['alerts']);
        }
        if (empty($cart['items'])) {
            throw new OrderRejectedException(['Your cart is empty.']);
        }
        $method = $this->shippingMethod($details['shipping_method_id']);
        if ($errors = $this->check($cart, $details, $method)) {
            throw new OrderRejectedException($errors);
        }
        return $method;
    }

    /** @return array<string, mixed> see place() */
    private function write(array $cart, array $details, ?string $requestKey = null, string $requestHash = '', ?string $agreedPrice = null): array
    {
        $method = $this->requireAcceptable($cart, $details);
        preorder_ensure_columns(); // may alter tables, which would end a transaction

        // An order and, say, a cancellation can each wait for the other. The database then
        // undoes one of them completely, so it is safe to start that one again.
        for ($attempt = 1; ; $attempt++) {
            try {
                return $this->writeOnce($cart, $details, $method, $requestKey, $requestHash, $agreedPrice);
            } catch (PDOException $e) {
                if ($attempt === 5 || ($e->errorInfo[1] ?? 0) !== self::DEADLOCK) {
                    throw $e;
                }
            }
        }
    }

    /** @return array<string, mixed> see place() */
    private function writeOnce(array $cart, array $details, array $method, ?string $requestKey, string $requestHash, ?string $agreedPrice): array
    {
        $this->pdo->beginTransaction();
        try {
            $this->lockStock($cart['items']);
            $totals = cart_totals($cart, (int)$method['id'], $details['coupon_code'], $details['payment_method']);
            if ($agreedPrice !== null && !hash_equals($agreedPrice, self::priceHash($cart['items'], $totals))) {
                throw new OrderRejectedException(['The price has changed since the customer agreed to it.'], 'price_changed');
            }

            // Lines are saved by variant_id / product_id ascending
            $lines = $cart['items'];
            usort($lines, static function (array $a, array $b): int {
                $aKey = ($a['variant_id'] ?? 0) ? (int)$a['variant_id'] : ((int)$a['product_id'] + 1000000);
                $bKey = ($b['variant_id'] ?? 0) ? (int)$b['variant_id'] : ((int)$b['product_id'] + 1000000);
                return $aKey <=> $bKey;
            });

            [$orderId, $orderNumber] = $this->insertOrder($lines, $totals, $method, $details);
            if ($details['customer_id'] && $details['save_address']) {
                $this->saveAddress($details);
            }
            $this->insertLines($orderId, $orderNumber, $lines);

            $this->pdo->prepare("INSERT INTO order_status_history (order_id, status, note) VALUES (:oid, 'pending', :note)")->execute([
                ':oid'  => $orderId,
                ':note' => 'Order placed by customer via ' . ($details['payment_method'] === 'cod' ? 'Cash on Delivery' : 'Bank Transfer')
                    . ($details['placed_through'] !== '' ? " (through {$details['placed_through']})" : ''),
            ]);

            if (!empty($totals['coupon']['id'])) {
                $this->pdo->prepare('UPDATE coupons SET used_count = used_count + 1 WHERE id = :cid')
                    ->execute([':cid' => $totals['coupon']['id']]);
            }

            // No-op if marketplace_enabled=0 or store-only
            $vendorOrders = OrderSplitService::splitOrder($this->pdo, $orderId, (float)($totals['discount'] ?? 0));

            if ($requestKey !== null) {
                $this->pdo->prepare('INSERT INTO order_requests (idempotency_key, request_hash, order_id, confirmation_id) VALUES (?, ?, ?, ?)')
                    ->execute([$requestKey, $requestHash, $orderId, $details['confirmation_id'] !== '' ? $details['confirmation_id'] : null]);
            }

            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return [
            'order_id'       => $orderId,
            'order_number'   => $orderNumber,
            'total'          => $totals['total'],
            'customer_name'  => $details['customer_name'],
            'customer_phone' => $details['customer_phone'],
            'customer_email' => $details['customer_email'],
            'vendor_orders'  => $vendorOrders,
            'replayed'       => false,
        ];
    }

    /**
     * Lock the stock of every line before anything else, so that orders for the same product
     * wait for each other. Without this, each of them shares the product row when it saves
     * its line, none can then take the stock, and the database cancels all but one.
     *
     * Products come before variants, as when an order is cancelled or a product is edited.
     */
    private function lockStock(array $lines): void
    {
        foreach (['products' => 'product_id', 'product_variants' => 'variant_id'] as $table => $column) {
            $ids = array_unique(array_filter(array_map(intval(...), array_column($lines, $column))));
            sort($ids);
            foreach ($ids as $id) {
                $this->value("SELECT id FROM {$table} WHERE id = ? FOR UPDATE", [$id]);
            }
        }
    }

    /** @return array{0: int, 1: string} order id and number */
    private function insertOrder(array $lines, array $totals, array $method, array $details): array
    {
        // Saved on the order, so it stays a pre-order whatever happens to the product later
        $isPreorder = false;
        foreach ($lines as $line) {
            $isPreorder = $isPreorder || !empty($line['product']['is_preorder']);
        }

        $insert = $this->pdo->prepare(
            "INSERT INTO orders
              (order_number, customer_id, customer_name, customer_email, customer_phone,
               shipping_address, shipping_city, shipping_zip, shipping_country,
               subtotal, shipping_fee, discount_total, cod_fee, total,
               payment_method, payment_status, shipping_method_id, shipping_method_name,
               coupon_code, ip_address, notes, status, stock_restored, is_preorder, preorder_stage, advance_required)
             VALUES
              (:order_number, :customer_id, :name, :email, :phone,
               :address, :city, :zip, 'Bangladesh',
               :subtotal, :shipping_fee, :discount_total, :cod_fee, :total,
               :payment_method, 'unpaid', :shipping_method_id, :shipping_method_name,
               :coupon_code, :ip, :notes, 'pending', 0, :is_preorder, :preorder_stage, :advance_required)"
        );
        $row = [
            ':customer_id'          => $details['customer_id'],
            ':name'                 => $details['customer_name'],
            ':email'                => $details['customer_email'],
            ':phone'                => $details['customer_phone'],
            ':address'              => $details['shipping_address'],
            ':city'                 => $details['shipping_city'],
            ':zip'                  => $details['shipping_zip'],
            ':subtotal'             => $totals['subtotal'],
            ':shipping_fee'         => $totals['shipping_fee'],
            ':discount_total'       => $totals['discount'],
            ':cod_fee'              => $totals['cod_fee'],
            ':total'                => $totals['total'],
            ':payment_method'       => $details['payment_method'],
            ':shipping_method_id'   => $method['id'],
            ':shipping_method_name' => $method['name'],
            ':coupon_code'          => $totals['coupon']['code'] ?? null,
            ':ip'                   => $details['ip_address'],
            ':notes'                => $details['notes'],
            ':is_preorder'          => $isPreorder ? 1 : 0,
            ':preorder_stage'       => $isPreorder ? 'awaiting_advance' : null,
            ':advance_required'     => preorder_advance($lines, (float)$totals['subtotal'], (float)$totals['discount']),
        ];

        // The number is random, so try another one if it is taken
        $monthPrefix = (setting('order_number_prefix', 'ORD') ?: 'ORD') . '-' . date('Ym') . '-';
        for ($retry = 0; $retry < 5; $retry++) {
            $orderNumber = $monthPrefix . str_pad((string)mt_rand(1, 99999), 5, '0', STR_PAD_LEFT);
            try {
                $insert->execute([':order_number' => $orderNumber] + $row);
                return [(int)$this->pdo->lastInsertId(), $orderNumber];
            } catch (PDOException $e) {
                if ($e->getCode() !== '23000' || !str_contains($e->getMessage(), 'Duplicate')) {
                    throw $e;
                }
            }
        }
        throw new RuntimeException('Unable to generate unique order number. Please try again.');
    }

    /** Write the order lines and take each from stock. */
    private function insertLines(int $orderId, string $orderNumber, array $lines): void
    {
        $insert = $this->pdo->prepare(
            'INSERT INTO order_items
              (order_id, product_id, product_name, product_sku,
               variant_id, variant_sku, variant_label,
               unit_price, quantity, line_total)
             VALUES
              (:oid, :pid, :pname, :psku,
               :vid, :vsku, :vlabel,
               :price, :qty, :total)'
        );
        $visible = $this->pdo->prepare('SELECT p.id FROM products p WHERE p.id = :pid AND ' . Visibility::publicSql('p') . ' LIMIT 1');
        $sold = $this->pdo->prepare('UPDATE products SET sold_count = sold_count + :q WHERE id = :pid');

        foreach ($lines as $line) {
            $pid = (int)$line['product_id'];
            $vid = $line['variant_id'] ? (int)$line['variant_id'] : null;
            $qty = (int)$line['qty'];

            $visible->execute([':pid' => $pid]);
            if (!$visible->fetchColumn()) {
                throw new OrderRejectedException(['"' . ($line['product_name'] ?? 'Product') . '" is no longer available.']);
            }

            $insert->execute([
                ':oid'    => $orderId,
                ':pid'    => $pid,
                ':pname'  => $line['product_name'],
                ':psku'   => $line['product']['sku'] ?? null,
                ':vid'    => $vid,
                ':vsku'   => $line['sku'] ?? null,
                ':vlabel' => $line['variant_label'] ?: null,
                ':price'  => $line['unit_price'],
                ':qty'    => $qty,
                ':total'  => $line['line_total'],
            ]);

            if (!stock_adjust($pid, $vid, -$qty, 'order', $orderId, "Order {$orderNumber} placed")) {
                throw new OrderRejectedException(["Unable to reserve stock for \"{$line['product_name']}\". It may have just sold out."]);
            }
            $sold->execute([':q' => $qty, ':pid' => $pid]);
        }
    }

    /** Add the address to the customer's address book, up to ten. Never stops the order. */
    private function saveAddress(array $details): void
    {
        try {
            $count = (int)$this->value('SELECT COUNT(*) FROM customer_addresses WHERE customer_id = ?', [$details['customer_id']]);
            if ($count >= 10) {
                return;
            }
            $this->pdo->prepare(
                "INSERT INTO customer_addresses
                  (customer_id, label, full_name, phone, address, city, zip, is_default, created_at)
                 VALUES
                  (:cid, 'Home', :rname, :phone, :addr, :city, :zip, :def, NOW())"
            )->execute([
                ':cid'   => $details['customer_id'],
                ':rname' => $details['customer_name'],
                ':phone' => $details['customer_phone'],
                ':addr'  => $details['shipping_address'],
                ':city'  => $details['shipping_city'],
                ':zip'   => $details['shipping_zip'] ?: null,
                ':def'   => $count === 0 ? 1 : 0,
            ]);
        } catch (Throwable $e) {
            error_log('Order address not saved: ' . $e->getMessage());
        }
    }

    private function shippingMethod(int $id): ?array
    {
        $st = $this->pdo->prepare("SELECT * FROM shipping_methods WHERE id = ? AND status = 'active'");
        $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function value(string $sql, array $args): mixed
    {
        $st = $this->pdo->prepare($sql);
        $st->execute($args);
        return $st->fetchColumn();
    }
}
