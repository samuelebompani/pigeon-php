<?php
declare(strict_types=1);

require_once __DIR__ . '/src/bootstrap.php';

$me = require_login();
$meId = (int) $me['id'];
$with = trim(param_string($_GET, 'with'));

if ($with === '') {
    redirect('index.php');
}

try {
    $other = find_chat_partner($with, $meId);
} catch (NotFoundException $e) {
    render_error_page(404, t('errors.user_not_found_title'), t('errors.user_not_found_message'));
} catch (InvalidArgumentException $e) {
    render_error_page(400, t('errors.chat_invalid_title'), $e->getMessage());
}

$otherId = (int) $other['id'];
$otherUsername = (string) $other['username'];
$chatUrl = url('chat.php?with=' . rawurlencode($otherUsername));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf_form();
    $action = param_string($_POST, 'action');

    try {
        switch ($action) {
            case 'accept_request':
            case 'decline_request':
            case 'cancel_request':
                $chat = find_chat_between($meId, $otherId);
                if ($chat === null) {
                    throw new InvalidArgumentException(t('chat_request.error_not_found'));
                }
                $chatId = (int) $chat['id'];
                if ($action === 'accept_request') {
                    accept_chat_request($chatId, $meId);
                    set_flash('success', t('chat.flash_request_accepted'));
                } elseif ($action === 'decline_request') {
                    decline_chat_request($chatId, $meId);
                    set_flash('success', t('home.flash_request_declined'));
                } else {
                    cancel_chat_request($chatId, $meId);
                    set_flash('success', t('home.flash_request_cancelled'));
                }
                break;

            case 'block':
                block_user($meId, $otherId);
                set_flash('success', t('chat.flash_blocked', ['username' => $otherUsername]));
                break;

            case 'set_disappearing':
                $chat = find_chat_between($meId, $otherId);
                if ($chat === null) {
                    throw new NotFoundException(t('chat_request.error_chat_not_found'));
                }
                if (is_blocked_between($meId, $otherId)) {
                    throw new InvalidArgumentException(t('chat_request.error_unavailable'));
                }
                if ((string) $chat['status'] !== 'accepted') {
                    throw new ConflictException(t('chat_request.error_unavailable'));
                }
                $seconds = filter_var($_POST['seconds'] ?? null, FILTER_VALIDATE_INT);
                if ($seconds === false) {
                    throw new InvalidArgumentException(t('chat.error_disappearing_invalid'));
                }
                set_chat_disappearing((int) $chat['id'], (int) $seconds);
                set_flash('success', t('chat.flash_disappearing', [
                    'label' => chat_disappearing_label((int) $seconds),
                ]));
                break;

            case 'unblock':
                unblock_user($meId, $otherId);
                set_flash('success', t('chat.flash_unblocked', ['username' => $otherUsername]));
                break;

            case 'report':
                report_user(
                    $meId,
                    $otherId,
                    param_string($_POST, 'reason'),
                    param_string($_POST, 'details')
                );
                set_flash('success', t('chat.flash_reported'));
                break;

            default:
                throw new InvalidArgumentException(t('errors.action_unknown'));
        }
    } catch (NotFoundException | ConflictException | InvalidArgumentException $e) {
        set_flash('error', $e->getMessage());
    }

    redirect('chat.php?with=' . rawurlencode($otherUsername));
}

$chat = find_chat_between($meId, $otherId);
$blocked = $chat !== null && is_blocked_between($meId, $otherId);
$iBlocked = $blocked && has_blocked($meId, $otherId);
$messageCount = ($chat !== null && !$blocked && (string) $chat['status'] === 'pending')
    ? count_chat_messages((int) $chat['id'])
    : 0;
$chatState = $chat !== null
    ? chat_state_payload($chat, $meId, $blocked, $iBlocked, $messageCount)
    : empty_chat_state();
$status = (string) $chatState['status'];
$isRequester = (bool) $chatState['is_requester'];
$canSend = (bool) $chatState['can_send'] && !$blocked;
$flash = take_flash();
$reportReasons = report_reasons();
$disappearingSeconds = $chat !== null ? (int) ($chat['disappearing_seconds'] ?? 0) : 0;
$disappearingOptions = disappearing_options();
$canSetDisappearing = !$blocked && $status === 'accepted';
$focusId = filter_var($_GET['m'] ?? null, FILTER_VALIDATE_INT, [
    'options' => ['default' => 0, 'min_range' => 0],
]);
$focusId = $focusId === false ? 0 : (int) $focusId;

$statusLabels = [
    'accepted' => t('chat.status_accepted'),
    'pending' => t('chat.status_pending'),
    'declined' => t('chat.status_declined'),
    'none' => t('chat.status_none'),
    'blocked' => t('chat.status_blocked'),
];
$statusLabel = $statusLabels[$status] ?? t('chat.status_private');

if ($canSend) {
    $placeholder = t('chat.placeholder', ['username' => $otherUsername]);
} elseif ($status === 'pending' && !$isRequester) {
    $placeholder = t('chat.placeholder_pending_incoming');
} elseif ($status === 'pending') {
    $placeholder = t('chat.placeholder_pending_outgoing');
} elseif ($status === 'declined') {
    $placeholder = t('chat.placeholder_declined');
} else {
    $placeholder = t('chat.placeholder_disabled');
}

$pageTitle = t('title.chat', ['username' => $otherUsername]);
$bodyClass = 'chat-page';
$withAppJs = true;
$withLottieJs = true;
require PIGEON_ROOT . '/src/views/header.php';
$activeNav = 'nests';
require PIGEON_ROOT . '/src/views/topbar.php';
?>
<main class="page chat-shell">
<section class="chat <?= $blocked ? 'chat--blocked' : '' ?>"
  <?php if (!$blocked): ?>
      data-chat
      data-chat-status="<?= e($status) ?>"
      data-me="<?= e((string) $me['username']) ?>"
      data-me-emoji="<?= e(avatar_emoji($me)) ?>"
      data-me-color="<?= e(avatar_color($me)) ?>"
      data-me-avatar="<?= e(avatar_class($me)) ?>"
      data-with="<?= e($otherUsername) ?>"
      data-other-emoji="<?= e(avatar_emoji($other)) ?>"
      data-other-color="<?= e(avatar_color($other)) ?>"
      data-other-avatar="<?= e(avatar_class($other)) ?>"
      data-csrf="<?= e(csrf_token()) ?>"
      data-sticker-names="<?= e(implode(',', MESSAGE_STICKERS)) ?>"
      data-messages-url="<?= e(url('api/messages.php')) ?>"
      data-typing-url="<?= e(url('api/typing.php')) ?>"
      data-pigeon-url="<?= e(url('api/pigeon.php')) ?>"
      data-notifications-url="<?= e(url('api/notifications.php')) ?>"
      data-nido-url="<?= e(url('nido.php?with=' . rawurlencode($otherUsername))) ?>"
      data-chat-url="<?= e($chatUrl) ?>"
      data-focus-id="<?= e((string) (int) $focusId) ?>"
      data-edit-window="<?= e((string) MESSAGE_EDIT_WINDOW_S) ?>"
      data-login-url="<?= e(url('login.php')) ?>"
      data-notify-messages="<?= (int) $me['notify_messages'] ?>"
      data-notify-pigeon="<?= (int) $me['notify_pigeon'] ?>"
  <?php endif; ?>>
  <header class="chat-head">
    <a class="icon-btn" href="<?= e(url('index.php')) ?>" aria-label="<?= e(t('chat.back_home')) ?>">←</a>
    <div class="chat-head-user">
      <span class="avatar-wrap">
        <span class="<?= e(avatar_class($other)) ?> avatar-small" aria-hidden="true"><?= e(avatar_emoji($other)) ?></span>
        <span class="avatar-status <?= $status === 'accepted' ? 'is-active' : '' ?>" aria-hidden="true"></span>
      </span>
      <div class="chat-head-names">
        <h1><?= e($otherUsername) ?></h1>
        <p class="chat-head-sub"><?= e($statusLabel) ?></p>
      </div>
    </div>
    <?php if (!$blocked): ?>
      <button class="icon-btn" type="button" data-toggle-search aria-expanded="false"
              aria-controls="chat-search-panel" aria-label="<?= e(t('chat.search')) ?>"
              title="<?= e(t('chat.search')) ?>">🔍</button>
    <?php endif; ?>
    <button class="icon-btn" type="button" data-enable-notifications hidden
            aria-label="<?= e(t('chat.enable_notifications')) ?>" title="<?= e(t('chat.enable_notifications')) ?>">🔔</button>
    <a class="<?= e(avatar_class($me)) ?> avatar-small" href="<?= e(url('profile.php')) ?>"
       aria-label="<?= e(t('chat.your_profile')) ?>"><?= e(avatar_emoji($me)) ?></a>
  </header>

  <?php if ($flash !== null): ?>
    <p class="flash flash-<?= e((string) $flash['type']) ?> chat-flash" role="status"><?= e((string) $flash['message']) ?></p>
  <?php endif; ?>

  <?php if (!$blocked): ?>
    <section class="chat-search" id="chat-search-panel" data-chat-search hidden>
      <form class="chat-search-form" data-chat-search-form>
        <label class="sr-only" for="chat-search-input"><?= e(t('chat.search')) ?></label>
        <input id="chat-search-input" class="chat-search-input" type="search" maxlength="100"
               placeholder="<?= e(t('chat.search_placeholder')) ?>" autocomplete="off">
        <button class="btn btn-primary btn-small" type="submit"><?= e(t('chat.search_submit')) ?></button>
        <button class="btn btn-ghost btn-small chat-search-close" type="button" data-close-search
                aria-label="<?= e(t('chat.close_search')) ?>" title="<?= e(t('chat.close_search')) ?>">×</button>
      </form>
      <div class="chat-search-results" data-chat-search-results aria-live="polite"></div>
    </section>
  <?php endif; ?>

  <?php require PIGEON_ROOT . '/src/views/chat_safety.php'; ?>

  <?php if ($blocked): ?>
    <section class="chat-blocked-screen">
      <p class="eyebrow"><?= e(t('chat.blocked_eyebrow')) ?></p>
      <?php if ($iBlocked): ?>
        <h2><?= e(t('chat.blocked_by_me_title', ['username' => $otherUsername])) ?></h2>
        <p class="muted"><?= e(t('chat.blocked_by_me_body')) ?></p>
        <form method="post" action="<?= e($chatUrl) ?>">
          <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
          <input type="hidden" name="action" value="unblock">
          <button class="btn btn-primary" type="submit"><?= e(t('chat.blocked_unblock', ['username' => $otherUsername])) ?></button>
        </form>
      <?php else: ?>
        <h2><?= e(t('chat.blocked_by_other_title')) ?></h2>
        <p class="muted"><?= e(t('chat.blocked_by_other_body')) ?></p>
      <?php endif; ?>
      <p><a class="btn btn-ghost btn-small" href="<?= e(url('index.php')) ?>"><?= e(t('chat.back_dovecote')) ?></a></p>
    </section>
  <?php else: ?>
    <?php if ($status === 'none'): ?>
      <section class="chat-request-banner is-info" aria-live="polite">
        <strong><?= e(t('chat.request_none_title')) ?></strong>
        <p><?= e(t('chat.request_none_body', ['username' => $otherUsername])) ?></p>
      </section>
    <?php elseif ($status === 'pending' && $isRequester): ?>
      <section class="chat-request-banner is-waiting" aria-live="polite">
        <div>
          <strong><?= e(t('chat.request_waiting_title')) ?></strong>
          <p>
            <?= e($messageCount === 0
                ? t('chat.request_waiting_empty')
                : t('chat.request_waiting_sent', ['username' => $otherUsername])) ?>
          </p>
        </div>
        <form method="post" action="<?= e($chatUrl) ?>">
          <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
          <input type="hidden" name="action" value="cancel_request">
          <button class="btn btn-ghost btn-small" type="submit"><?= e(t('chat.cancel_request')) ?></button>
        </form>
      </section>
    <?php elseif ($status === 'pending'): ?>
      <section class="chat-request-banner is-incoming" aria-live="polite">
        <div>
          <strong><?= e(t('chat.request_incoming_title', ['username' => $otherUsername])) ?></strong>
          <p><?= e(t('chat.request_incoming_body')) ?></p>
        </div>
        <div class="action-row">
          <form method="post" action="<?= e($chatUrl) ?>">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="accept_request">
            <button class="btn btn-primary btn-small" type="submit"><?= e(t('home.accept')) ?></button>
          </form>
          <form method="post" action="<?= e($chatUrl) ?>">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="decline_request">
            <button class="btn btn-ghost btn-small" type="submit"><?= e(t('home.decline')) ?></button>
          </form>
        </div>
      </section>
    <?php elseif ($status === 'declined'): ?>
      <section class="chat-request-banner is-declined" aria-live="polite">
        <strong><?= e(t('chat.request_declined_title')) ?></strong>
        <p><?= e(t('chat.request_declined_body')) ?></p>
      </section>
    <?php endif; ?>

    <section class="pigeon-panel" data-pigeon-panel aria-live="polite">
      <p class="muted pigeon-loading"><?= e(t('chat.loading_pigeon')) ?></p>
    </section>

    <section class="pinned-banner" data-pinned-banner hidden>
      <button type="button" class="pinned-open" data-pinned-open>
        <span class="pinned-label"><?= e(t('chat.pinned')) ?></span>
        <span class="pinned-text" data-pinned-text></span>
      </button>
      <button type="button" class="pinned-remove" data-pinned-remove
              aria-label="<?= e(t('chat.unpin')) ?>" title="<?= e(t('chat.unpin')) ?>">×</button>
    </section>

    <section class="messages" data-messages aria-live="polite" aria-label="<?= e(t('chat.messages_label')) ?>">
      <p class="muted messages-loading"><?= e(t('chat.loading_messages')) ?></p>
    </section>

    <p class="chat-note" data-chat-note role="status" hidden></p>

    <form class="composer <?= $canSend ? '' : 'is-disabled' ?>" data-composer>
      <div class="sticker-picker" id="sticker-picker" data-sticker-picker hidden></div>
      <div class="composer-context" data-composer-context hidden>
        <span class="composer-context-label" data-composer-context-label></span>
        <button class="composer-context-cancel" type="button" data-composer-context-cancel
                aria-label="<?= e(t('js.cancel')) ?>" title="<?= e(t('js.cancel')) ?>">×</button>
      </div>
      <label class="sr-only" for="message-input"><?= e(t('chat.message_label')) ?></label>
      <button class="icon-btn composer-sticker-toggle" type="button" data-toggle-stickers
              aria-expanded="false" aria-controls="sticker-picker"
              aria-label="<?= e(t('chat.stickers')) ?>" title="<?= e(t('chat.stickers')) ?>"
              <?= $canSend ? '' : 'disabled' ?>>🪶</button>
      <input class="composer-input" id="message-input" name="content" type="text"
             maxlength="1000" placeholder="<?= e($placeholder) ?>"
             autocomplete="off" enterkeyhint="send" required
             <?= $canSend ? '' : 'disabled' ?>>
      <button class="btn btn-primary" type="submit" <?= $canSend ? '' : 'disabled' ?>><?= e(t('chat.send')) ?></button>
    </form>

    <div class="chat-flight" data-chat-flight aria-hidden="true"></div>
  <?php endif; ?>
</section>
</main>
<template data-pigeon-art-template><?= pigeon_static_svg() ?></template>
<template data-pigeon-lottie-template><?= pigeon_lottie_html('idle') ?></template>
<template data-pigeon-egg-template><?= pigeon_egg_svg() ?></template>
<template data-pigeon-dovecote-template><?= pigeon_dovecote_svg() ?></template>
<?php require PIGEON_ROOT . '/src/views/footer.php'; ?>
