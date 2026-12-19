<?php
/** @var string|null $pageTitle */
/** @var string|null $bodyClass */
?>
<!doctype html>
<html lang="<?= e(current_locale()) ?>">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, interactive-widget=resizes-content">
  <meta name="theme-color" content="#eef0f2">
  <meta name="application-name" content="Pigeon">
  <meta name="mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-status-bar-style" content="default">
  <meta name="apple-mobile-web-app-title" content="Pigeon">
  <meta name="description" content="<?= e(t('meta.description')) ?>">
  <title><?= e(($pageTitle ?? 'Pigeon') . ' · Pigeon') ?></title>
  <link rel="manifest" href="<?= e(url('manifest.php')) ?>">
  <meta name="pigeon-sw" content="<?= e(asset_url('sw.js')) ?>">
  <meta name="pigeon-home" content="<?= e(url('index.php')) ?>">
  <?php $pigeonHeaderUser = current_user(); ?>
  <?php if ($pigeonHeaderUser !== null): ?>
  <meta name="pigeon-notifications-url" content="<?= e(url('api/notifications.php')) ?>">
  <meta name="pigeon-push-url" content="<?= e(url('api/push.php')) ?>">
  <meta name="pigeon-csrf" content="<?= e(csrf_token()) ?>">
  <meta name="pigeon-notify-messages" content="<?= (int) ($pigeonHeaderUser['notify_messages'] ?? 1) ?>">
  <meta name="pigeon-notify-pigeon" content="<?= (int) ($pigeonHeaderUser['notify_pigeon'] ?? 1) ?>">
  <?php endif; ?>
  <link rel="stylesheet" href="<?= e(asset_url('assets/style.css')) ?>">
  <link rel="icon" type="image/svg+xml" href="<?= e(url('assets/favicon.svg')) ?>">
  <link rel="icon" type="image/png" sizes="32x32" href="<?= e(url('assets/favicon-32.png')) ?>">
  <link rel="apple-touch-icon" sizes="180x180" href="<?= e(url('assets/apple-touch-icon.png')) ?>">
  <meta name="pigeon-i18n" content="<?= e(json_encode(js_i18n_payload(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?>">
</head>
<body<?= isset($bodyClass) ? ' class="' . e($bodyClass) . '"' : '' ?>>
