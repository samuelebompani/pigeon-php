<?php
declare(strict_types=1);

require_once __DIR__ . '/src/bootstrap.php';

$me = require_login();
$meId = (int) $me['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf_form();
    $action = param_string($_POST, 'action');
    $chatId = filter_var($_POST['chat_id'] ?? null, FILTER_VALIDATE_INT, [
        'options' => ['default' => 0, 'min_range' => 1],
    ]);

    try {
        switch ($action) {
            case 'accept_request':
                accept_chat_request((int) $chatId, $meId);
                set_flash('success', t('home.flash_request_accepted'));
                break;

            case 'decline_request':
                decline_chat_request((int) $chatId, $meId);
                set_flash('success', t('home.flash_request_declined'));
                break;

            case 'cancel_request':
                cancel_chat_request((int) $chatId, $meId);
                set_flash('success', t('home.flash_request_cancelled'));
                break;

            case 'feed':
                $chat = find_chat_by_id((int) $chatId);
                if ($chat === null
                    || ((int) $chat['user_a_id'] !== $meId && (int) $chat['user_b_id'] !== $meId)) {
                    throw new NotFoundException(t('chat_request.error_chat_not_found'));
                }
                if ((string) $chat['status'] !== 'accepted') {
                    throw new ConflictException(t('chat_request.error_pigeon_locked'));
                }
                $otherId = (int) $chat['user_a_id'] === $meId
                    ? (int) $chat['user_b_id']
                    : (int) $chat['user_a_id'];
                if (is_blocked_between($meId, $otherId)) {
                    throw new InvalidArgumentException(t('chat_request.error_unavailable'));
                }
                $fedPigeon = pigeon_feed((int) $chatId, $meId);
                set_flash('success', t('home.flash_fed', [
                    'name' => (string) ($fedPigeon['name'] ?? t('js.pigeon_default')),
                ]));
                break;

            default:
                throw new InvalidArgumentException(t('errors.action_unknown'));
        }
    } catch (NotFoundException | ConflictException | InvalidArgumentException $e) {
        set_flash('error', $e->getMessage());
    }

    redirect('index.php');
}

$flash = take_flash();
$now = time();
$users = list_chats_with_status($meId);
$incoming = list_incoming_requests($meId);
$outgoing = list_outgoing_requests($meId);
$query = trim(param_string($_GET, 'q'));
$searchResult = null;
if ($query !== '') {
    $searchResult = search_chat_candidate($meId, $query);
}

$pageTitle = t('title.home');
$withAppJs = true;
$withLottieJs = true;
require PIGEON_ROOT . '/src/views/header.php';
?>
<?php $activeNav = 'nests'; require PIGEON_ROOT . '/src/views/topbar.php'; ?>

<main class="page" data-home data-notifications-url="<?= e(url('api/notifications.php')) ?>">
  <div class="home-layout">
    <section class="home-main">
      <header class="home-head">
        <div>
          <p class="eyebrow"><?= e(t('home.eyebrow')) ?></p>
          <h1><?= e(t('home.greeting', ['username' => (string) $me['username']])) ?></h1>
          <p class="muted"><?= e(t('home.intro')) ?></p>
        </div>
        <div class="home-head-actions">
          <button class="btn btn-ghost btn-small" type="button" data-invite
                  data-invite-url="<?= e(url('register.php')) ?>"
                  data-invite-text="<?= e(t('home.invite_text', ['username' => (string) $me['username']])) ?>">
            <?= e(t('home.invite')) ?>
          </button>
          <button class="btn btn-ghost btn-small" type="button" data-enable-notifications hidden>
            <?= e(t('home.notifications')) ?>
          </button>
        </div>
      </header>

      <?php if ($flash !== null): ?>
        <p class="flash flash-<?= e((string) $flash['type']) ?>" role="status"><?= e((string) $flash['message']) ?></p>
      <?php endif; ?>

      <section class="home-search" aria-labelledby="cerca-titolo" data-anchor-id="home-search">
        <div class="list-head">
          <div class="list-title">
            <h2 id="cerca-titolo"><?= e(t('home.search_title')) ?></h2>
          </div>
        </div>
        <form class="search-form" method="get" action="<?= e(url('index.php')) ?>">
          <label class="sr-only" for="search-username"><?= e(t('home.search_label')) ?></label>
          <input id="search-username" name="q" type="text"
                 value="<?= e($query) ?>" maxlength="20"
                 placeholder="<?= e(t('home.search_placeholder')) ?>" autocomplete="off"
                 autocapitalize="none" spellcheck="false" required>
          <button class="btn btn-primary" type="submit"><?= e(t('home.search_submit')) ?></button>
        </form>

        <?php if ($query !== ''): ?>
          <?php if ($searchResult === null): ?>
            <p class="search-empty muted">
              <?= e(t('home.search_empty')) ?>
            </p>
          <?php else: ?>
            <?php
            $resultStatus = $searchResult['chat_status'] !== null
                ? (string) $searchResult['chat_status']
                : null;
            $resultRequestedByMe = (int) ($searchResult['requested_by'] ?? 0) === $meId;
            $resultHref = url('chat.php?with=' . rawurlencode((string) $searchResult['username']));
            if ($resultStatus === 'accepted') {
                $resultLabel = t('home.result_open');
            } elseif ($resultStatus === 'pending' && $resultRequestedByMe) {
                $resultLabel = t('home.result_requested');
            } elseif ($resultStatus === 'pending') {
                $resultLabel = t('home.result_incoming');
            } elseif ($resultStatus === 'declined') {
                $resultLabel = t('home.result_declined');
            } else {
                $resultLabel = t('home.result_write', ['username' => (string) $searchResult['username']]);
            }
            ?>
            <div class="search-result">
              <span class="avatar-wrap">
                <span class="<?= e(avatar_class($searchResult)) ?>" aria-hidden="true"><?= e(avatar_emoji($searchResult)) ?></span>
              </span>
              <div class="search-result-copy">
                <p class="user-name"><?= e((string) $searchResult['username']) ?></p>
                <p class="muted">
                  <?= e($resultStatus === null
                      ? t('home.result_none')
                      : ($resultStatus === 'accepted'
                          ? t('home.result_accepted')
                          : ($resultStatus === 'pending'
                              ? t('home.result_pending')
                              : t('home.result_closed')))) ?>
                </p>
              </div>
              <?php if ($resultStatus !== 'declined'): ?>
                <a class="btn btn-primary btn-small" href="<?= e($resultHref) ?>"><?= e($resultLabel) ?></a>
              <?php else: ?>
                <span class="btn btn-ghost btn-small" aria-disabled="true"><?= e($resultLabel) ?></span>
              <?php endif; ?>
            </div>
          <?php endif; ?>
        <?php endif; ?>
      </section>

      <?php if ($incoming !== []): ?>
        <section class="home-list request-list request-list--incoming" aria-labelledby="richieste-ricevute" data-anchor-id="incoming-requests">
          <div class="list-head">
            <div class="list-title">
              <h2 id="richieste-ricevute"><?= e(t('home.incoming_title')) ?></h2>
            </div>
            <span class="list-count"><?= e((string) count($incoming)) ?></span>
          </div>
          <ul class="request-grid">
            <?php foreach ($incoming as $request): ?>
              <li class="request-card" data-anchor-id="request-in:<?= e((string) $request['username']) ?>">
                <a class="request-user" href="<?= e(url('chat.php?with=' . rawurlencode((string) $request['username']))) ?>">
                  <span class="avatar-wrap">
                    <span class="<?= e(avatar_class($request)) ?> avatar-small" aria-hidden="true"><?= e(avatar_emoji($request)) ?></span>
                  </span>
                  <span class="request-user-copy">
                    <span class="user-name"><?= e((string) $request['username']) ?></span>
                    <span class="muted"><?= e(t('home.incoming_sub')) ?></span>
                  </span>
                </a>
                <?php if ((string) ($request['preview'] ?? '') !== ''): ?>
                  <p class="request-preview"><?= e((string) $request['preview']) ?></p>
                <?php else: ?>
                  <p class="request-preview muted"><?= e(t('home.no_preview')) ?></p>
                <?php endif; ?>
                <div class="request-actions">
                  <form method="post" action="<?= e(url('index.php')) ?>">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="action" value="accept_request">
                    <input type="hidden" name="chat_id" value="<?= e((string) $request['chat_id']) ?>">
                    <button class="btn btn-primary btn-small" type="submit"><?= e(t('home.accept')) ?></button>
                  </form>
                  <form method="post" action="<?= e(url('index.php')) ?>">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="action" value="decline_request">
                    <input type="hidden" name="chat_id" value="<?= e((string) $request['chat_id']) ?>">
                    <button class="btn btn-ghost btn-small" type="submit"><?= e(t('home.decline')) ?></button>
                  </form>
                </div>
              </li>
            <?php endforeach; ?>
          </ul>
        </section>
      <?php endif; ?>

      <section class="home-list home-list--piccionaia" aria-labelledby="piccionaia" data-anchor-id="piccionaia">
        <div class="list-head">
          <div class="list-title">
            <span class="piccionaia-mark" aria-hidden="true"><?= pigeon_dovecote_svg() ?></span>
            <h2 id="piccionaia"><?= e(t('home.nest_list')) ?></h2>
          </div>
          <span class="list-count"><?= e((string) count($users)) ?></span>
        </div>

        <?php if ($users === []): ?>
          <div class="empty-state">
            <p class="empty-bird pigeon-stage" aria-hidden="true"><?= pigeon_egg_svg() ?></p>
            <p><strong><?= e(t('home.empty_title')) ?></strong></p>
            <p class="muted"><?= e(t('home.empty_body')) ?></p>
          </div>
        <?php else: ?>
          <ul class="user-list">
            <?php foreach ($users as $other): ?>
              <?php
              $unread = (int) ($other['unread'] ?? 0);
              $status = (string) $other['pigeon_status'];
              $statusClass = $status === 'active' ? 'is-active' : ($status === 'pending' ? 'is-pending' : '');
              $statusLabel = $status === 'active'
                  ? t('home.status_active')
                  : ($status === 'pending' ? t('home.status_pending') : t('home.status_none'));
              $hasPigeon = $status === 'active' && !empty($other['pigeon_name']);
              $hunger = $hasPigeon ? current_hunger([
                  'hunger' => $other['pigeon_hunger'],
                  'hunger_updated_at' => $other['pigeon_hunger_updated_at'],
              ], $now) : 0;
              $hungerClass = $hunger >= 80 ? 'hunger-high' : ($hunger >= 40 ? 'hunger-mid' : 'hunger-low');
              ?>
              <li class="nest-card<?= $hasPigeon ? ' nest-card--pigeon' : '' ?>" data-anchor-id="nest:<?= e((string) $other['username']) ?>">
                <a class="user-row" href="<?= e(url('chat.php?with=' . rawurlencode((string) $other['username']))) ?>">
                  <span class="avatar-wrap">
                    <span class="<?= e(avatar_class($other)) ?>" aria-hidden="true"><?= e(avatar_emoji($other)) ?></span>
                    <span class="avatar-status <?= e($statusClass) ?>" aria-hidden="true"></span>
                  </span>
                  <span class="user-row-main">
                    <span class="user-name"><?= e((string) $other['username']) ?></span>
                    <span class="user-sub <?= e($statusClass) ?>"><?= e($statusLabel) ?></span>
                  </span>
                  <span class="unread-badge" data-unread-for="<?= e((string) $other['username']) ?>"
                    <?= $unread === 0 ? 'hidden' : '' ?>><?= e((string) $unread) ?></span>
                  <span class="chevron" aria-hidden="true">›</span>
                </a>
                <?php if ($hasPigeon): ?>
                  <div class="nest-pigeon <?= e($hungerClass) ?>">
                    <div class="nest-pigeon-head">
                      <span class="nest-pigeon-name"><?= e((string) $other['pigeon_name']) ?></span>
                      <span class="nest-pigeon-hunger"><?= e(t('home.hunger', ['percent' => $hunger])) ?></span>
                    </div>
                    <div class="hunger-track nest-pigeon-track">
                      <progress class="hunger-bar <?= e($hungerClass) ?>" max="100" value="<?= e((string) $hunger) ?>"
                                aria-label="<?= e(t('nido.hunger_aria', ['percent' => $hunger])) ?>"></progress>
                    </div>
                    <div class="nest-pigeon-foot">
                      <span class="nest-pigeon-state"><?= e(hunger_label($hunger)) ?></span>
                      <form method="post" action="<?= e(url('index.php')) ?>" class="nest-feed-form">
                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="action" value="feed">
                        <input type="hidden" name="chat_id" value="<?= e((string) $other['chat_id']) ?>">
                        <button class="btn btn-green btn-small nest-feed-btn" type="submit"
                                aria-label="<?= e(t('nido.feed', ['name' => (string) $other['pigeon_name']])) ?>">
                          <?= e(t('home.feed')) ?>
                        </button>
                      </form>
                    </div>
                  </div>
                <?php endif; ?>
              </li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>
      </section>

      <?php if ($outgoing !== []): ?>
        <section class="home-list request-list request-list--outgoing" aria-labelledby="richieste-inviate" data-anchor-id="outgoing-requests">
          <div class="list-head">
            <div class="list-title">
              <h2 id="richieste-inviate"><?= e(t('home.outgoing_title')) ?></h2>
            </div>
            <span class="list-count"><?= e((string) count($outgoing)) ?></span>
          </div>
          <ul class="request-grid">
            <?php foreach ($outgoing as $request): ?>
              <li class="request-card" data-anchor-id="request-out:<?= e((string) $request['username']) ?>">
                <a class="request-user" href="<?= e(url('chat.php?with=' . rawurlencode((string) $request['username']))) ?>">
                  <span class="avatar-wrap">
                    <span class="<?= e(avatar_class($request)) ?> avatar-small" aria-hidden="true"><?= e(avatar_emoji($request)) ?></span>
                  </span>
                  <span class="request-user-copy">
                    <span class="user-name"><?= e((string) $request['username']) ?></span>
                    <span class="muted"><?= e(t('home.outgoing_sub')) ?></span>
                  </span>
                </a>
                <?php if ((string) ($request['preview'] ?? '') !== ''): ?>
                  <p class="request-preview"><?= e((string) $request['preview']) ?></p>
                <?php endif; ?>
                <div class="request-actions">
                  <form method="post" action="<?= e(url('index.php')) ?>">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="action" value="cancel_request">
                    <input type="hidden" name="chat_id" value="<?= e((string) $request['chat_id']) ?>">
                    <button class="btn btn-ghost btn-small" type="submit"><?= e(t('home.cancel_request')) ?></button>
                  </form>
                </div>
              </li>
            <?php endforeach; ?>
          </ul>
        </section>
      <?php endif; ?>
    </section>

    <aside class="home-aside" aria-label="<?= e(t('home.aside_label')) ?>">
      <section class="pigeon-spotlight">
        <div class="spotlight-sky">
          <span class="spotlight-bird pigeon-stage" aria-hidden="true"><?= pigeon_art_svg() ?></span>
        </div>
        <p class="eyebrow"><?= e(t('home.spotlight_eyebrow')) ?></p>
        <h2><?= e(t('home.spotlight_title')) ?></h2>
        <p class="muted"><?= e(t('home.spotlight_body')) ?></p>
        <ul class="pigeon-facts">
          <li><?= e(t('home.fact_name')) ?></li>
          <li><?= e(t('home.fact_coo')) ?></li>
          <li><?= e(t('home.fact_fly')) ?></li>
        </ul>
      </section>

      <section class="tip-card">
        <strong><?= e(t('home.tip_title')) ?></strong>
        <?= e(t('home.tip_body')) ?>
      </section>
    </aside>
  </div>
</main>
<?php require PIGEON_ROOT . '/src/views/footer.php'; ?>
