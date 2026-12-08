<?php
/**
 * Bottom of every authenticated Seller Portal page.
 */

declare(strict_types=1);
?>
      </div>
    </div>

    <footer class="app-footer border-top bg-body py-2 px-3">
      <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 small">
        <div>
          <strong>&copy; <?= date('Y') ?> <?= e(setting('site_name', APP_NAME)) ?>.</strong> <?= e(t('app.brand')) ?>.
        </div>
      </div>
    </footer>
  </main>
</div>

<script src="<?= e(url('assets/vendor/bootstrap/bootstrap.bundle.min.js')) ?>"></script>
<script src="<?= e(url('assets/js/script.js')) ?>?v=<?= filemtime(__DIR__ . '/../../assets/js/script.js') ?>"></script>
<?php if (function_exists('app_finish_response')) app_finish_response(); ?>
</body>
</html>
