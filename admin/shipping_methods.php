<?php
// Shipping methods are managed in Settings > Shipping Methods. Kept as a redirect for old links/bookmarks.
require_once __DIR__ . '/includes/auth.php';
require_permission('settings.general');
admin_redirect('settings.php?tab=shipping');
