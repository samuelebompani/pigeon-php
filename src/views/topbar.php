<?php
/**
 * Topbar unica per le schermate applicative.
 *
 * Variabili attese:
 * @var string|null $activeNav 'nests' oppure 'profile'
 */
$activeNav = $activeNav ?? '';
?>
<header class="topbar">
  <a class="brand" href="<?= e(url('index.php')) ?>">
    <span class="brand-mark"><?= pigeon_art_svg() ?></span>
    <span class="brand-text">
      <span class="brand-name">Pigeon</span>
      <span class="brand-tag"><?= e(t('brand.tag')) ?></span>
    </span>
  </a>
  <nav class="topnav">
    <?= locale_toggle_html('lang-toggle') ?>
    <a class="nav-link<?= $activeNav === 'nests' ? ' is-active' : '' ?>" href="<?= e(url('index.php')) ?>">
      <?= e(t('nav.nests')) ?>
    </a>
    <a class="nav-link<?= $activeNav === 'profile' ? ' is-active' : '' ?>" href="<?= e(url('profile.php')) ?>">
      <?= e(t('nav.profile')) ?>
    </a>
    <form class="inline-form" method="post" action="<?= e(url('logout.php')) ?>">
      <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
      <button class="btn btn-ghost btn-small" type="submit"><?= e(t('nav.logout')) ?></button>
    </form>
  </nav>
</header>
