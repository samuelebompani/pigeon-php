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
  <meta name="description" content="<?= e(t('meta.description')) ?>">
  <title><?= e(($pageTitle ?? 'Pigeon') . ' · Pigeon') ?></title>
  <link rel="stylesheet" href="<?= e(url('assets/style.css')) ?>">
  <link rel="icon" type="image/svg+xml" href="<?= e(url('assets/favicon.svg')) ?>">
  <link rel="icon" type="image/png" sizes="32x32" href="<?= e(url('assets/favicon-32.png')) ?>">
  <link rel="apple-touch-icon" sizes="180x180" href="<?= e(url('assets/apple-touch-icon.png')) ?>">
  <meta name="pigeon-i18n" content="<?= e(json_encode(js_i18n_payload(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?>">
</head>
<body<?= isset($bodyClass) ? ' class="' . e($bodyClass) . '"' : '' ?>>
