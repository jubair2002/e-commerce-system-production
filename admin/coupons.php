<?php
// Coupons are managed in Settings > Coupons. Kept as a redirect for old links/bookmarks.
require_once __DIR__ . '/includes/auth.php';
require_permission('coupons.manage', 'settings.general');
admin_redirect('settings.php?tab=coupons');
