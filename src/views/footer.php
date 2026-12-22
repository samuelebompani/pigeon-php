<?php
/** @var bool|null $withAppJs */
/** @var bool|null $withQrJs */
/** @var bool|null $withLottieJs */
?>
<?php if (!empty($withQrJs)): ?>
  <script src="<?= e(asset_url('assets/vendor/qrcode.js')) ?>" defer></script>
<?php endif; ?>
<?php if (!empty($withLottieJs)): ?>
  <script src="<?= e(asset_url('assets/vendor/lottie.min.js')) ?>" defer></script>
  <script src="<?= e(asset_url('assets/vendor/pip-style.js')) ?>" defer></script>
<?php endif; ?>
<?php if (!empty($withAppJs)): ?>
  <script src="<?= e(asset_url('assets/app.js')) ?>" defer></script>
<?php endif; ?>
</body>
</html>
