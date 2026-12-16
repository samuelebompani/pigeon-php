<?php
declare(strict_types=1);

require_once __DIR__ . '/src/bootstrap.php';

/**
 * Schede e barre riutilizzabili della dashboard admin (solo dati aggregati).
 */
function admin_stat_card(string $label, string $value, string $sub = '', string $tone = 'primary'): string
{
    $html = '<article class="stat-card stat-card--' . e($tone) . '">';
    $html .= '<span class="stat-label">' . e($label) . '</span>';
    $html .= '<strong class="stat-value">' . e($value) . '</strong>';
    // Sempre presente (anche vuoto): ogni scheda ha le stesse tre righe,
    // così i numeri restano allineati tra schede della stessa riga.
    $html .= '<span class="stat-sub muted">' . e($sub) . '</span>';
    return $html . '</article>';
}

function admin_progress_rows(array $items, int $total, string $emptyText): string
{
    if ($total <= 0) {
        return '<p class="muted admin-empty">' . e($emptyText) . '</p>';
    }

    $html = '<ul class="admin-bars">';
    foreach ($items as $item) {
        $label = (string) ($item['label'] ?? '');
        $count = (int) ($item['count'] ?? 0);
        $percent = percent_of($count, $total);
        $aria = $label . ': ' . $percent . '%';
        $html .= '<li class="admin-bar-row">';
        $html .= '<span class="admin-bar-label">' . e($label) . '</span>';
        $html .= '<progress class="admin-progress" max="100" value="' . e((string) $percent)
            . '" aria-label="' . e($aria) . '"></progress>';
        $html .= '<span class="admin-bar-value">' . e((string) $count) . '</span>';
        $html .= '</li>';
    }
    $html .= '</ul>';

    return $html;
}

$admin = require_admin();
$stats = admin_dashboard_stats();
$daily = admin_messages_daily(14);
$usersDaily = admin_users_daily(14);

$levelFor = static function (int $value, int $max): int {
    if ($value <= 0) {
        return 0;
    }

    return max(1, min(20, (int) round(($value / max(1, $max)) * 20)));
};

$messagePeriodTotal = array_sum(array_column($daily, 'total'));
$messagePeak = 0;
foreach ($daily as $day) {
    $messagePeak = max($messagePeak, (int) $day['total']);
}
$messageAvg = (int) round($messagePeriodTotal / max(1, count($daily)));
$hasMessages = $messagePeriodTotal > 0;
$maxMessageDay = max(1, $messagePeak);

$usersPeriodTotal = array_sum(array_column($usersDaily, 'count'));
$usersPeak = 0;
foreach ($usersDaily as $day) {
    $usersPeak = max($usersPeak, (int) $day['count']);
}
$hasNewUsers = $usersPeriodTotal > 0;
$maxUserDay = max(1, $usersPeak);

$chatStatusItems = [
    ['label' => t('admin.status_accepted'), 'count' => $stats['chats']['accepted']],
    ['label' => t('admin.status_pending'), 'count' => $stats['chats']['pending']],
    ['label' => t('admin.status_declined'), 'count' => $stats['chats']['declined']],
];

$stickerItems = array_map(
    static fn(array $item): array => ['label' => $item['label'], 'count' => $item['count']],
    $stats['stickers']
);
$stickersTotal = array_sum(array_column($stickerItems, 'count'));

$eventLabels = [
    'register' => t('admin.event_register'),
    'chat_request' => t('admin.event_chat_request'),
    'totp_fail' => t('admin.event_totp_fail'),
    'reauth_fail' => t('admin.event_reauth_fail'),
];
$eventItems = [];
$eventsTotal = 0;
foreach ($stats['security_events'] as $event) {
    $eventItems[] = [
        'label' => $eventLabels[(string) $event['key']] ?? t('admin.event_other'),
        'count' => (int) $event['count'],
    ];
    $eventsTotal += (int) $event['count'];
}

$pageTitle = t('title.admin');
$withAppJs = false;
$withLottieJs = false;
require PIGEON_ROOT . '/src/views/header.php';
?>
<?php $activeNav = 'admin'; require PIGEON_ROOT . '/src/views/topbar.php'; ?>

<main class="page admin-page">
  <header class="admin-head">
    <div class="admin-head-copy">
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

  <nav class="admin-nav" aria-label="<?= e(t('admin.nav_label')) ?>">
    <a href="#admin-overview"><?= e(t('admin.section_overview')) ?></a>
    <a href="#admin-users"><?= e(t('admin.section_users')) ?></a>
    <a href="#admin-chats"><?= e(t('admin.section_chats')) ?></a>
    <a href="#admin-messages"><?= e(t('admin.section_messages')) ?></a>
    <a href="#admin-pigeons"><?= e(t('admin.section_pigeons')) ?></a>
    <a href="#admin-safety"><?= e(t('admin.section_safety')) ?></a>
  </nav>

  <section class="admin-section-card" id="admin-overview" aria-labelledby="admin-overview-title">
    <header class="admin-card-head">
      <span class="admin-card-icon" aria-hidden="true">📊</span>
      <div>
        <h2 id="admin-overview-title"><?= e(t('admin.section_overview')) ?></h2>
        <p class="muted"><?= e(t('admin.section_overview_sub')) ?></p>
      </div>
    </header>
    <div class="admin-card-body">
      <div class="stat-grid stat-grid-3">
        <?= admin_stat_card(
            t('admin.users'),
            (string) $stats['users']['total'],
            t('admin.users_sub', ['new' => $stats['users']['new_7d']]),
            'primary'
        ) ?>
        <?= admin_stat_card(
            t('admin.chats'),
            (string) $stats['chats']['accepted'],
            t('admin.chats_sub', [
                'pending' => $stats['chats']['pending'],
                'declined' => $stats['chats']['declined'],
            ]),
            'violet'
        ) ?>
        <?= admin_stat_card(
            t('admin.messages'),
            (string) $stats['messages']['total'],
            t('admin.messages_sub', [
                'human' => $stats['messages']['human'],
                'pigeon' => $stats['messages']['pigeon'],
            ]),
            'beak'
        ) ?>
        <?= admin_stat_card(
            t('admin.pigeons'),
            (string) $stats['pigeons']['active'],
            t('admin.pigeons_sub', ['rate' => $stats['pigeons']['adoption_rate']]),
            'green'
        ) ?>
        <?= admin_stat_card(
            t('admin.active_users_30d'),
            (string) $stats['active_users']['30d'],
            t('admin.active_users_7d') . ': ' . $stats['active_users']['7d'],
            'sky'
        ) ?>
        <?= admin_stat_card(
            t('admin.safety_reports_open'),
            (string) $stats['safety']['reports_open'],
            t('admin.safety_reports_total') . ': ' . $stats['safety']['reports_total'],
            'red'
        ) ?>
      </div>
    </div>
  </section>

  <section class="admin-section-card" id="admin-users" aria-labelledby="admin-users-title">
    <header class="admin-card-head">
      <span class="admin-card-icon" aria-hidden="true">👥</span>
      <div>
        <h2 id="admin-users-title"><?= e(t('admin.section_users')) ?></h2>
        <p class="muted"><?= e(t('admin.section_users_sub')) ?></p>
      </div>
    </header>
    <div class="admin-card-body admin-split">
      <div class="stat-grid stat-grid-2">
        <?= admin_stat_card(
            t('admin.users'),
            (string) $stats['users']['total'],
            t('admin.users_sub', ['new' => $stats['users']['new_7d']]),
            'primary'
        ) ?>
        <?= admin_stat_card(t('admin.users_24h'), (string) $stats['users']['new_24h'], '', 'primary') ?>
        <?= admin_stat_card(t('admin.users_7d'), (string) $stats['users']['new_7d'], '', 'primary') ?>
        <?= admin_stat_card(t('admin.users_30d'), (string) $stats['users']['new_30d'], '', 'primary') ?>
        <?= admin_stat_card(t('admin.active_users_7d'), (string) $stats['active_users']['7d'], '', 'sky') ?>
        <?= admin_stat_card(t('admin.active_users_30d'), (string) $stats['active_users']['30d'], '', 'sky') ?>
        <?= admin_stat_card(
            t('admin.safety_2fa'),
            (string) $stats['users']['two_factor'],
            t('admin.percent_of_users', [
                'percent' => percent_of($stats['users']['two_factor'], $stats['users']['total']),
            ]),
            'green'
        ) ?>
        <?= admin_stat_card(t('admin.safety_receipts_off'), (string) $stats['users']['receipts_off'], '', 'violet') ?>
      </div>

      <div class="admin-panel admin-chart-panel">
        <h3><?= e(t('admin.users_trend_title')) ?></h3>
        <?php if ($hasNewUsers): ?>
          <p class="muted admin-panel-summary">
            <?= e(t('admin.users_trend_summary', ['total' => $usersPeriodTotal])) ?>
          </p>
          <div class="admin-chart" role="img" aria-label="<?= e(t('admin.users_trend_a11y')) ?>">
            <div class="chart-bars" aria-hidden="true">
              <?php foreach ($usersDaily as $index => $day): ?>
                <?php
                $level = $levelFor((int) $day['count'], $maxUserDay);
                $dayLabel = t('admin.users_trend_day', [
                    'date' => date('d/m', (int) $day['timestamp']),
                    'count' => (int) $day['count'],
                ]);
                $showDay = $index % 2 === 0 || $index === count($usersDaily) - 1;
                ?>
                <div class="chart-column" title="<?= e($dayLabel) ?>">
                  <div class="chart-pair chart-pair-single">
                    <span class="chart-bar chart-bar-users chart-level-<?= $level ?>"></span>
                  </div>
                  <span class="chart-day">
                    <?= $showDay ? e(date('d/m', (int) $day['timestamp'])) : '&nbsp;' ?>
                  </span>
                </div>
              <?php endforeach; ?>
            </div>
          </div>
          <ul class="sr-only">
            <?php foreach ($usersDaily as $day): ?>
              <li>
                <?= e(t('admin.users_trend_day', [
                    'date' => date('d/m', (int) $day['timestamp']),
                    'count' => (int) $day['count'],
                ])) ?>
              </li>
            <?php endforeach; ?>
          </ul>
        <?php else: ?>
          <p class="muted admin-empty"><?= e(t('admin.users_trend_empty')) ?></p>
        <?php endif; ?>
      </div>
    </div>
  </section>

  <section class="admin-section-card" id="admin-chats" aria-labelledby="admin-chats-title">
    <header class="admin-card-head">
      <span class="admin-card-icon" aria-hidden="true">💬</span>
      <div>
        <h2 id="admin-chats-title"><?= e(t('admin.section_chats')) ?></h2>
        <p class="muted"><?= e(t('admin.section_chats_sub')) ?></p>
      </div>
    </header>
    <div class="admin-card-body admin-split">
      <div class="stat-grid stat-grid-2">
        <?= admin_stat_card(
            t('admin.chats'),
            (string) $stats['chats']['accepted'],
            t('admin.chats_sub', [
                'pending' => $stats['chats']['pending'],
                'declined' => $stats['chats']['declined'],
            ]),
            'violet'
        ) ?>
        <?= admin_stat_card(t('admin.chats_total'), (string) $stats['chats']['total'], '', 'slate') ?>
        <?= admin_stat_card(t('admin.chats_pending'), (string) $stats['chats']['pending'], '', 'beak') ?>
        <?= admin_stat_card(t('admin.chats_declined'), (string) $stats['chats']['declined'], '', 'red') ?>
        <?= admin_stat_card(t('admin.chats_active_7d'), (string) $stats['chats']['active_7d'], '', 'primary') ?>
        <?= admin_stat_card(t('admin.chats_active_30d'), (string) $stats['chats']['active_30d'], '', 'primary') ?>
        <?= admin_stat_card(
            t('admin.chats_acceptance_rate'),
            $stats['chats']['acceptance_rate'] . '%',
            t('admin.chats_acceptance_sub', [
                'accepted' => $stats['chats']['accepted'],
                'total' => $stats['chats']['total'],
            ]),
            'green'
        ) ?>
        <?= admin_stat_card(
            t('admin.chats_avg_messages'),
            (string) $stats['chats']['avg_messages'],
            '',
            'sky'
        ) ?>
      </div>

      <div class="admin-panel">
        <h3><?= e(t('admin.chats_status_title')) ?></h3>
        <?= admin_progress_rows($chatStatusItems, $stats['chats']['total'], t('admin.no_data')) ?>
      </div>
    </div>
  </section>

  <section class="admin-section-card" id="admin-messages" aria-labelledby="admin-messages-title">
    <header class="admin-card-head">
      <span class="admin-card-icon" aria-hidden="true">✉️</span>
      <div>
        <h2 id="admin-messages-title"><?= e(t('admin.section_messages')) ?></h2>
        <p class="muted"><?= e(t('admin.section_messages_sub')) ?></p>
      </div>
    </header>
    <div class="admin-card-body">
      <div class="stat-grid stat-grid-4">
        <?= admin_stat_card(
            t('admin.messages'),
            (string) $stats['messages']['total'],
            t('admin.messages_sub', [
                'human' => $stats['messages']['human'],
                'pigeon' => $stats['messages']['pigeon'],
            ]),
            'beak'
        ) ?>
        <?= admin_stat_card(t('admin.messages_24h'), (string) $stats['messages']['last_24h'], '', 'beak') ?>
        <?= admin_stat_card(t('admin.messages_7d'), (string) $stats['messages']['last_7d'], '', 'beak') ?>
        <?= admin_stat_card(t('admin.messages_30d'), (string) $stats['messages']['last_30d'], '', 'beak') ?>
        <?= admin_stat_card(t('admin.stickers'), (string) $stats['messages']['stickers'], '', 'violet') ?>
        <?= admin_stat_card(t('admin.removed_messages'), (string) $stats['messages']['removed'], '', 'red') ?>
        <?= admin_stat_card(t('admin.messages_replies'), (string) $stats['messages']['replies'], '', 'primary') ?>
        <?= admin_stat_card(t('admin.messages_edited'), (string) $stats['messages']['edited'], '', 'primary') ?>
        <?= admin_stat_card(t('admin.messages_ephemeral'), (string) $stats['messages']['ephemeral'], '', 'sky') ?>
        <?= admin_stat_card(t('admin.messages_reactions'), (string) $stats['interactions']['reactions'], '', 'green') ?>
        <?= admin_stat_card(t('admin.messages_pins'), (string) $stats['interactions']['pins'], '', 'green') ?>
        <?= admin_stat_card(t('admin.messages_bookmarks'), (string) $stats['interactions']['bookmarks'], '', 'green') ?>
        <?= admin_stat_card(
            t('admin.messages_avg_length'),
            (string) $stats['messages']['avg_length'],
            '',
            'slate'
        ) ?>
      </div>

      <div class="admin-columns admin-columns--charts">
        <div class="admin-panel admin-chart-panel">
          <div class="admin-panel-head">
            <h3><?= e(t('admin.section_trend')) ?></h3>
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
          <p class="muted admin-panel-sub"><?= e(t('admin.trend_title')) ?></p>
          <?php if ($hasMessages): ?>
            <p class="muted admin-panel-summary">
              <?= e(t('admin.trend_summary', [
                  'total' => $messagePeriodTotal,
                  'avg' => $messageAvg,
                  'peak' => $messagePeak,
              ])) ?>
            </p>
            <div class="admin-chart" role="img" aria-label="<?= e(t('admin.trend_a11y')) ?>">
              <div class="chart-bars" aria-hidden="true">
                <?php foreach ($daily as $index => $day): ?>
                  <?php
                  $humanLevel = $levelFor((int) $day['human'], $maxMessageDay);
                  $pigeonLevel = $levelFor((int) $day['pigeon'], $maxMessageDay);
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

        <div class="admin-panel">
          <h3><?= e(t('admin.stickers_title')) ?></h3>
          <?= admin_progress_rows($stickerItems, $stickersTotal, t('admin.stickers_empty')) ?>
        </div>
      </div>
    </div>
  </section>

  <section class="admin-section-card" id="admin-pigeons" aria-labelledby="admin-pigeons-title">
    <header class="admin-card-head">
      <span class="admin-card-icon" aria-hidden="true">🐦</span>
      <div>
        <h2 id="admin-pigeons-title"><?= e(t('admin.section_pigeons')) ?></h2>
        <p class="muted"><?= e(t('admin.section_pigeons_sub')) ?></p>
      </div>
    </header>
    <div class="admin-card-body">
      <div class="stat-grid stat-grid-3">
        <?= admin_stat_card(
            t('admin.pigeons'),
            (string) $stats['pigeons']['active'],
            t('admin.pigeons_sub', ['rate' => $stats['pigeons']['adoption_rate']]),
            'beak'
        ) ?>
        <?= admin_stat_card(t('admin.pigeon_total'), (string) $stats['pigeons']['total'], '', 'slate') ?>
        <?= admin_stat_card(t('admin.pigeon_coos'), (string) $stats['messages']['pigeon'], '', 'violet') ?>
        <?= admin_stat_card(t('admin.pigeon_pending'), (string) $stats['pigeons']['pending'], '', 'sky') ?>
        <?= admin_stat_card(
            t('admin.pigeon_avg_hunger'),
            $stats['pigeons']['hunger']['avg_hunger'] . '%',
            '',
            'red'
        ) ?>
        <?= admin_stat_card(
            t('admin.pigeon_coos_avg'),
            (string) ($stats['pigeons']['active'] > 0
                ? (int) round($stats['messages']['pigeon'] / $stats['pigeons']['active'])
                : 0),
            '',
            'green'
        ) ?>
      </div>

      <div class="admin-columns">
        <div class="admin-panel">
          <h3><?= e(t('admin.pigeon_personalities')) ?></h3>
          <?= admin_progress_rows(
              $stats['personalities'],
              $stats['pigeons']['active'],
              t('admin.pigeon_personalities_empty')
          ) ?>
        </div>
        <div class="admin-panel">
          <h3><?= e(t('admin.pigeon_hunger_title')) ?></h3>
          <?= admin_progress_rows(
              $stats['pigeons']['hunger']['bands'],
              $stats['pigeons']['hunger']['total'],
              t('admin.pigeon_hunger_empty')
          ) ?>
        </div>
      </div>

      <div class="admin-panel admin-names-panel">
        <h3><?= e(t('admin.pigeon_names_title')) ?></h3>
        <?php if ($stats['pigeons']['names'] !== []): ?>
          <ul class="admin-chips">
            <?php foreach ($stats['pigeons']['names'] as $pigeonName): ?>
              <li class="admin-chip"><?= e($pigeonName) ?></li>
            <?php endforeach; ?>
          </ul>
        <?php else: ?>
          <p class="muted admin-empty"><?= e(t('admin.pigeon_names_empty')) ?></p>
        <?php endif; ?>
      </div>
    </div>
  </section>

  <section class="admin-section-card" id="admin-safety" aria-labelledby="admin-safety-title">
    <header class="admin-card-head">
      <span class="admin-card-icon" aria-hidden="true">🛡️</span>
      <div>
        <h2 id="admin-safety-title"><?= e(t('admin.section_safety')) ?></h2>
        <p class="muted"><?= e(t('admin.section_safety_sub')) ?></p>
      </div>
    </header>
    <div class="admin-card-body">
      <div class="stat-grid stat-grid-4">
        <?= admin_stat_card(
            t('admin.safety_2fa'),
            (string) $stats['users']['two_factor'],
            t('admin.percent_of_users', [
                'percent' => percent_of($stats['users']['two_factor'], $stats['users']['total']),
            ]),
            'green'
        ) ?>
        <?= admin_stat_card(t('admin.safety_receipts_off'), (string) $stats['users']['receipts_off'], '', 'violet') ?>
        <?= admin_stat_card(t('admin.safety_blocks'), (string) $stats['safety']['blocks'], '', 'red') ?>
        <?= admin_stat_card(
            t('admin.safety_reports_open'),
            (string) $stats['safety']['reports_open'],
            t('admin.safety_reports_total') . ': ' . $stats['safety']['reports_total'],
            'red'
        ) ?>
        <?= admin_stat_card(t('admin.safety_reports_reviewed'), (string) $stats['safety']['reports_reviewed'], '', 'sky') ?>
        <?= admin_stat_card(t('admin.safety_reports_dismissed'), (string) $stats['safety']['reports_dismissed'], '', 'slate') ?>
        <?= admin_stat_card(
            t('admin.safety_login_failures'),
            (string) $stats['safety']['login_failures_30d'],
            '',
            'beak'
        ) ?>
        <?= admin_stat_card(
            t('admin.safety_security_events'),
            (string) $stats['safety']['security_events_30d'],
            '',
            'primary'
        ) ?>
      </div>

      <div class="admin-columns">
        <div class="admin-panel">
          <h3><?= e(t('admin.report_reasons_title')) ?></h3>
          <?= admin_progress_rows(
              $stats['report_reasons'],
              $stats['safety']['reports_total'],
              t('admin.no_data')
          ) ?>
        </div>
        <div class="admin-panel">
          <h3><?= e(t('admin.events_title')) ?></h3>
          <?= admin_progress_rows($eventItems, $eventsTotal, t('admin.events_empty')) ?>
        </div>
      </div>
    </div>
  </section>
</main>
<script src="<?= e(url('assets/admin.js')) ?>" defer></script>
<?php require PIGEON_ROOT . '/src/views/footer.php'; ?>
