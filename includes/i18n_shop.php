<?php
/**
 * Storefront Bilingual Helper (English / Bangla) for Cart, Checkout & Order Tracking (P2.11).
 */

declare(strict_types=1);

if (!function_exists('shop_lang')) {
    function shop_lang(): string
    {
        if (isset($_GET['lang']) && in_array($_GET['lang'], ['en', 'bn'], true)) {
            $lang = (string)$_GET['lang'];
            if (PHP_SAPI !== 'cli' && !headers_sent()) {
                setcookie('jp_lang', $lang, [
                    'expires'  => time() + 365 * 86400,
                    'path'     => '/',
                    'secure'   => function_exists('is_https') ? is_https() : false,
                    'httponly' => false,
                    'samesite' => 'Lax',
                ]);
            }
            $_COOKIE['jp_lang'] = $lang;
            return $lang;
        }
        $c = $_COOKIE['jp_lang'] ?? 'en';
        return in_array($c, ['en', 'bn'], true) ? $c : 'en';
    }
}

if (!function_exists('shop_t')) {
    function shop_t(string $key, ?string $fallback = null): string
    {
        static $dict = [
            'bn' => [
                'checkout.title'         => 'চেকআউট',
                'checkout.delivery_info' => 'ডেলিভারি ও যোগাযোগের তথ্য',
                'checkout.full_name'     => 'পূর্ণ নাম',
                'checkout.phone'         => 'মোবাইল নম্বর',
                'checkout.email'         => 'ইমেইল ঠিকানা',
                'checkout.address'       => 'সম্পূর্ণ ঠিকানা',
                'checkout.city'          => 'জেলা / শহর',
                'checkout.place_order'   => 'অর্ডার কনফার্ম করুন',
                'cart.title'             => 'শপিং কার্ট',
                'cart.proceed'           => 'চেকআউটে যান',
                'track.title'            => 'অর্ডার ট্র্যাক করুন',
                'track.order_no'         => 'অর্ডার নম্বর',
                'track.contact'          => 'ফোন অথবা ইমেইল',
                'track.submit'           => 'অর্ডার খুঁজুন',
            ],
            'en' => [
                'checkout.title'         => 'Checkout',
                'checkout.delivery_info' => 'Delivery & Contact Information',
                'checkout.full_name'     => 'Full Name',
                'checkout.phone'         => 'Phone Number',
                'checkout.email'         => 'Email Address',
                'checkout.address'       => 'Delivery Address',
                'checkout.city'          => 'City / District',
                'checkout.place_order'   => 'Place Order',
                'cart.title'             => 'Shopping Cart',
                'cart.proceed'           => 'Proceed to Checkout',
                'track.title'            => 'Track Your Order',
                'track.order_no'         => 'Order Number',
                'track.contact'          => 'Phone or Email',
                'track.submit'           => 'Track Order',
            ],
        ];
        $lang = shop_lang();
        return $dict[$lang][$key] ?? $dict['en'][$key] ?? ($fallback ?? $key);
    }
}
