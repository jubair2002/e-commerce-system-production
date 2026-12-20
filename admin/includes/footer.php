      </div><!-- /.container-fluid -->
    </div><!-- /.app-content -->

    <!-- AdminLTE v4 App Footer -->
    <footer class="app-footer border-top bg-body py-2 px-3">
      <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 small">
        <div>
          <strong>Copyright &copy; <?= date('Y') ?> <a href="<?= e(storefront_url()) ?>" target="_blank" class="text-decoration-none"><?= e(setting('site_name', APP_NAME)) ?></a>.</strong>
          All rights reserved.
        </div>
        <div class="d-flex align-items-center gap-3 text-muted">
        </div>
      </div>
    </footer>
  </main><!-- /.app-main -->
</div><!-- /.app-wrapper -->

<script src="<?= e(url('assets/vendor/bootstrap/bootstrap.bundle.min.js')) ?>"></script>
<script src="<?= e(url('assets/vendor/chartjs/chart.umd.min.js')) ?>"></script>
<script>
  // Forest theme defaults for every admin chart (font, axis text, grid lines).
  if (window.Chart) {
    const css = getComputedStyle(document.documentElement);
    Chart.defaults.font.family = 'Inter, system-ui, -apple-system, "Segoe UI", sans-serif';
    Chart.defaults.color = css.getPropertyValue('--ag-sub').trim() || '#6B7178';
    Chart.defaults.borderColor = css.getPropertyValue('--ag-line').trim() || '#E9EDEA';
    Chart.defaults.plugins.tooltip.backgroundColor = '#032D21';
    Chart.defaults.plugins.tooltip.cornerRadius = 10;
    Chart.defaults.plugins.tooltip.padding = 10;
  }
</script>
<script src="<?= e(url('assets/js/script.js')) ?>?v=<?= filemtime(__DIR__ . '/../../assets/js/script.js') ?>"></script>
<?php if (function_exists('app_finish_response')) app_finish_response(); ?>
</body>
</html>
