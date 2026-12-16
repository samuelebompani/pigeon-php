<?php
declare(strict_types=1);

require_once __DIR__ . '/src/bootstrap.php';

$admin = require_admin();
$stats = admin_dashboard_stats();
$daily = admin_messages_daily(14);

$maxDaily = 0;
$hasMessagesInPeriod = false;
foreach ($daily as $day) {
    $total = (int) $day['total'];
    if ($total > 0) {
        $hasMessagesInPeriod = true;
    }
    $maxDaily = max($maxDaily, $total);
}
$maxDaily = max(1, $maxDaily);
$levelFor = static function (int $value) use ($maxDaily): int {
    if ($value <= 0) {
        return 0;
    }

    return max(1, min(20, (int) round(($value / $maxDaily) * 20)));
};

$pageTitle = t('title.admin');
$withAppJs = false;
$withLottieJs = false;
require PIGEON_ROOT . '/src/views/header.php';
?>
<?php $activeNav = 'admin'; require PIGEON_ROOT . '/src/views/topbar.php'; ?>

<main class="page admin-page">
  <header class="admin-head">
    <div>
      <p class="eyebrow"><?= e(t('admin.eyebrow')) ?></p>
      <h1><?= e(t('admin.title')) ?></h1>
      <p class="muted"><?= e(t('admin.subtitle')) ?></p>
    </div>
    <div class="admin-head-meta">
      <p class="admin-privacy-note">
        <span aria-hidden="true">🔒</span>
        <?= e(t('admin.privacy_note')) ?>
      </p>
      <p class="muted small-note">
        <?= e(t('admin.updated_at', [
            'date' => date(t('date.format') . ' H:i', time()),
        ])) ?>
      </p>
    </div>
  </header>

  <section class="admin-section" aria-labelledby="admin-overview">
    <h2 id="admin-overview"><?= e(t('admin.section_overview')) ?></h2>
    <div class="stat-grid">
      <article class="stat-card">
        <span class="stat-label"><?= e(t('admin.users')) ?></span>
        <strong class="stat-value"><?= e((string) $stats['users']['total']) ?></strong>
        <span class="stat-sub muted">
          <?= e(t('admin.users_sub', ['new' => $stats['users']['new_7d']])) ?>
        </span>
      </article>
      <article class="stat-card">
        <span class="stat-label"><?= e(t('admin.chats')) ?></span>
        <strong class="stat-value"><?= e((string) $stats['chats']['accepted']) ?></strong>
        <span class="stat-sub muted">
          <?= e(t('admin.chats_sub', [
              'pending' => $stats['chats']['pending'],
              'declined' => $stats['chats']['declined'],
          ])) ?>
        </span>
      </article>
      <article class="stat-card">
        <span class="stat-label"><?= e(t('admin.messages')) ?></span>
        <strong class="stat-value"><?= e((string) $stats['messages']['total']) ?></strong>
        <span class="stat-sub muted">
          <?= e(t('admin.messages_sub', [
              'human' => $stats['messages']['human'],
              'pigeon' => $stats['messages']['pigeon'],
          ])) ?>
        </span>
      </article>
      <article class="stat-card">
        <span class="stat-label"><?= e(t('admin.pigeons')) ?></span>
        <strong class="stat-value"><?= e((string) $stats['pigeons']['active']) ?></strong>
        <span class="stat-sub muted">
          <?= e(t('admin.pigeons_sub', ['rate' => $stats['pigeons']['adoption_rate']])) ?>
        </span>
      </article>
    </div>
  </section>

  <section class="admin-section" aria-labelledby="admin-activity">
    <h2 id="admin-activity"><?= e(t('admin.section_activity')) ?></h2>
    <div class="stat-grid stat-grid-compact">
      <article class="stat-card stat-card-compact">
        <span class="stat-label"><?= e(t('admin.users_24h')) ?></span>
        <strong class="stat-value"><?= e((string) $stats['users']['new_24h']) ?></strong>
      </article>
      <article class="stat-card stat-card-compact">
        <span class="stat-label"><?= e(t('admin.users_30d')) ?></span>
        <strong class="stat-value"><?= e((string) $stats['users']['new_30d']) ?></strong>
      </article>
      <article class="stat-card stat-card-compact">
        <span class="stat-label"><?= e(t('admin.active_users_7d')) ?></span>
        <strong class="stat-value"><?= e((string) $stats['active_users']['7d']) ?></strong>
      </article>
      <article class="stat-card stat-card-compact">
        <span class="stat-label"><?= e(t('admin.active_users_30d')) ?></span>
        <strong class="stat-value"><?= e((string) $stats['active_users']['30d']) ?></strong>
      </article>
      <article class="stat-card stat-card-compact">
        <span class="stat-label"><?= e(t('admin.messages_24h')) ?></span>
        <strong class="stat-value"><?= e((string) $stats['messages']['last_24h']) ?></strong>
      </article>
      <article class="stat-card stat-card-compact">
        <span class="stat-label"><?= e(t('admin.messages_7d')) ?></span>
        <strong class="stat-value"><?= e((string) $stats['messages']['last_7d']) ?></strong>
      </article>
      <article class="stat-card stat-card-compact">
        <span class="stat-label"><?= e(t('admin.messages_30d')) ?></span>
        <strong class="stat-value"><?= e((string) $stats['messages']['last_30d']) ?></strong>
      </article>
      <article class="stat-card stat-card-compact">
        <span class="stat-label"><?= e(t('admin.stickers')) ?></span>
        <strong class="stat-value"><?= e((string) $stats['messages']['stickers']) ?></strong>
      </article>
      <article class="stat-card stat-card-compact">
        <span class="stat-label"><?= e(t('admin.removed_messages')) ?></span>
        <strong class="stat-value"><?= e((string) $stats['messages']['removed']) ?></strong>
      </article>
    </div>
  </section>

  <section class="admin-section" aria-labelledby="admin-trend">
    <div class="admin-section-head">
      <h2 id="admin-trend"><?= e(t('admin.section_trend')) ?></h2>
      <p class="admin-legend">
        <span class="legend-item">
          <span class="legend-swatch legend-human" aria-hidden="true"></span>
          <?= e(t('admin.trend_legend_human')) ?>
        </span>
        <span class="legend-item">
          <span class="legend-swatch legend-pigeon" aria-hidden="true"></span>
          <?= e(t('admin.trend_legend_pigeon')) ?>
        </span>
      </p>
    </div>
    <div class="admin-panel">
      <p class="admin-panel-sub muted"><?= e(t('admin.trend_title')) ?></p>
      <?php if ($hasMessagesInPeriod): ?>
        <div class="admin-chart" role="img" aria-label="<?= e(t('admin.trend_a11y')) ?>">
          <div class="chart-bars" aria-hidden="true">
            <?php foreach ($daily as $index => $day): ?>
              <?php
              $humanLevel = $levelFor((int) $day['human']);
              $pigeonLevel = $levelFor((int) $day['pigeon']);
              $dayLabel = t('admin.trend_day', [
                  'date' => date('d/m', (int) $day['timestamp']),
                  'total' => (int) $day['total'],
                  'human' => (int) $day['human'],
                  'pigeon' => (int) $day['pigeon'],
              ]);
              $showDay = $index % 2 === 0 || $index === count($daily) - 1;
              ?>
              <div class="chart-column" title="<?= e($dayLabel) ?>">
                <div class="chart-pair">
                  <span class="chart-bar chart-bar-human chart-level-<?= $humanLevel ?>"></span>
                  <span class="chart-bar chart-bar-pigeon chart-level-<?= $pigeonLevel ?>"></span>
                </div>
                <span class="chart-day">
                  <?= $showDay ? e(date('d/m', (int) $day['timestamp'])) : '&nbsp;' ?>
                </span>
              </div>
            <?php endforeach; ?>
          </div>
        </div>
        <ul class="sr-only">
          <?php foreach ($daily as $day): ?>
            <li>
              <?= e(t('admin.trend_day', [
                  'date' => date('d/m', (int) $day['timestamp']),
                  'total' => (int) $day['total'],
                  'human' => (int) $day['human'],
                  'pigeon' => (int) $day['pigeon'],
              ])) ?>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php else: ?>
        <p class="muted admin-empty"><?= e(t('admin.trend_empty')) ?></p>
      <?php endif; ?>
    </div>
  </section>

  <div class="admin-columns">
    <section class="admin-section" aria-labelledby="admin-pigeons">
      <h2 id="admin-pigeons"><?= e(t('admin.section_pigeons')) ?></h2>
      <div class="stat-grid stat-grid-3">
        <article class="stat-card stat-card-compact">
          <span class="stat-label"><?= e(t('admin.pigeon_active_nests')) ?></span>
          <strong class="stat-value"><?= e((string) $stats['pigeons']['active']) ?></strong>
        </article>
        <article class="stat-card stat-card-compact">
          <span class="stat-label"><?= e(t('admin.pigeon_coos')) ?></span>
          <strong class="stat-value"><?= e((string) $stats['messages']['pigeon']) ?></strong>
        </article>
        <article class="stat-card stat-card-compact">
          <span class="stat-label"><?= e(t('admin.pigeon_pending')) ?></span>
          <strong class="stat-value"><?= e((string) $stats['pigeons']['pending']) ?></strong>
        </article>
      </div>
      <div class="admin-panel">
        <h3><?= e(t('admin.pigeon_personalities')) ?></h3>
        <?php if ($stats['pigeons']['active'] <= 0): ?>
          <p class="muted"><?= e(t('admin.pigeon_personalities_empty')) ?></p>
        <?php else: ?>
          <ul class="admin-bars">
            <?php foreach ($stats['personalities'] as $personality): ?>
              <?php $percent = percent_of((int) $personality['count'], $stats['pigeons']['active']); ?>
              <li class="admin-bar-row">
                <span class="admin-bar-label"><?= e((string) $personality['label']) ?></span>
                <progress class="admin-progress" max="100" value="<?= e((string) $percent) ?>"
                          aria-label="<?= e((string) $personality['label'] . ': ' . $percent . '%') ?>"></progress>
                <span class="admin-bar-value"><?= e((string) $personality['count']) ?></span>
              </li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>
      </div>
    </section>

    <section class="admin-section" aria-labelledby="admin-safety">
      <h2 id="admin-safety"><?= e(t('admin.section_safety')) ?></h2>
      <div class="stat-grid stat-grid-3">
        <article class="stat-card stat-card-compact">
          <span class="stat-label"><?= e(t('admin.safety_2fa')) ?></span>
          <strong class="stat-value"><?= e((string) $stats['users']['two_factor']) ?></strong>
          <span class="stat-sub muted">
            <?= e(t('admin.percent_of_users', [
                'percent' => percent_of($stats['users']['two_factor'], $stats['users']['total']),
            ])) ?>
          </span>
        </article>
        <article class="stat-card stat-card-compact">
          <span class="stat-label"><?= e(t('admin.safety_receipts_off')) ?></span>
          <strong class="stat-value"><?= e((string) $stats['users']['receipts_off']) ?></strong>
        </article>
        <article class="stat-card stat-card-compact">
          <span class="stat-label"><?= e(t('admin.safety_blocks')) ?></span>
          <strong class="stat-value"><?= e((string) $stats['safety']['blocks']) ?></strong>
        </article>
        <article class="stat-card stat-card-compact">
          <span class="stat-label"><?= e(t('admin.safety_reports_open')) ?></span>
          <strong class="stat-value"><?= e((string) $stats['safety']['reports_open']) ?></strong>
          <span class="stat-sub muted">
            <?= e(t('admin.safety_reports_total')) ?>: <?= e((string) $stats['safety']['reports_total']) ?>
          </span>
        </article>
        <article class="stat-card stat-card-compact">
          <span class="stat-label"><?= e(t('admin.safety_login_failures')) ?></span>
          <strong class="stat-value"><?= e((string) $stats['safety']['login_failures_30d']) ?></strong>
        </article>
        <article class="stat-card stat-card-compact">
          <span class="stat-label"><?= e(t('admin.safety_security_events')) ?></span>
          <strong class="stat-value"><?= e((string) $stats['safety']['security_events_30d']) ?></strong>
        </article>
      </div>
      <?php if ($stats['safety']['reports_total'] > 0): ?>
        <div class="admin-panel">
          <h3><?= e(t('admin.report_reasons_title')) ?></h3>
          <ul class="admin-bars">
            <?php foreach ($stats['report_reasons'] as $reason): ?>
              <?php $percent = percent_of((int) $reason['count'], $stats['safety']['reports_total']); ?>
              <li class="admin-bar-row">
                <span class="admin-bar-label"><?= e((string) $reason['label']) ?></span>
                <progress class="admin-progress" max="100" value="<?= e((string) $percent) ?>"
                          aria-label="<?= e((string) $reason['label'] . ': ' . $percent . '%') ?>"></progress>
                <span class="admin-bar-value"><?= e((string) $reason['count']) ?></span>
              </li>
            <?php endforeach; ?>
          </ul>
        </div>
      <?php endif; ?>
    </section>
  </div>
</main>
<?php require PIGEON_ROOT . '/src/views/footer.php'; ?>
