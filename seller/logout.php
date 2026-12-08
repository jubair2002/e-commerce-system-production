<?php
/**
 * Seller Portal Logout.
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';
vendor_logout();
redirect(vendor_url('login.php'));
