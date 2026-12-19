<?php
declare(strict_types=1);

require_once __DIR__ . '/src/bootstrap.php';

$me = require_login();
$meId = (int) $me['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf_form();
    $action = param_string($_POST, 'action');

    try {
        switch ($action) {
            case 'username':
                update_username($meId, trim(param_string($_POST, 'username')));
                set_flash('success', t('profile.flash_username'));
                break;

            case 'password':
                update_password(
                    $meId,
                    param_string($_POST, 'current_password'),
                    param_string($_POST, 'new_password'),
                    param_string($_POST, 'confirm_password')
                );
                set_flash('success', t('profile.flash_password'));
                break;

            case 'avatar':
                update_avatar(
                    $meId,
                    param_string($_POST, 'avatar_emoji'),
                    param_string($_POST, 'avatar_color')
                );
                set_flash('success', t('profile.flash_avatar'));
                break;

            case 'notifications':
                update_notification_prefs(
                    $meId,
                    isset($_POST['notify_messages']),
                    isset($_POST['notify_pigeon'])
                );
                set_flash('success', t('profile.flash_notifications'));
                break;

            case 'privacy':
                update_read_receipts($meId, isset($_POST['read_receipts']));
                set_flash('success', t('profile.flash_privacy'));
                break;

            case 'totp_begin':
                totp_setup_start($meId, (string) $me['username']);
                set_flash('info', t('profile.flash_totp_begin'));
                redirect('profile.php#sicurezza');

            case 'totp_confirm':
                totp_setup_confirm($meId, trim(param_string($_POST, 'code')));
                set_flash('success', t('profile.flash_totp_enabled'));
                redirect('profile.php#sicurezza');

            case 'totp_disable':
                totp_disable(
                    $meId,
                    param_string($_POST, 'password'),
                    param_string($_POST, 'code')
                );
                set_flash('success', t('profile.flash_totp_disabled'));
                break;

            case 'totp_forget_devices':
                trusted_device_forget_all($meId);
                set_flash('success', t('profile.flash_devices_forgotten'));
                break;

            case 'totp_forget_device':
                $deviceId = filter_var($_POST['device_id'] ?? null, FILTER_VALIDATE_INT, [
                    'options' => ['default' => 0, 'min_range' => 1],
                ]);
                if ($deviceId === false || !trusted_device_revoke($meId, (int) $deviceId)) {
                    throw new InvalidArgumentException(t('profile.error_device_not_found'));
                }
                set_flash('success', t('profile.flash_device_revoked'));
                break;

            case 'unblock':
                $blockedId = filter_var($_POST['user_id'] ?? null, FILTER_VALIDATE_INT, [
                    'options' => ['default' => 0, 'min_range' => 1],
                ]);
                unblock_user($meId, (int) $blockedId);
                set_flash('success', t('profile.flash_unblocked'));
                break;

            case 'delete':
                if (!isset($_POST['confirm_delete'])) {
                    throw new InvalidArgumentException(t('profile.error_confirm_delete'));
                }
                delete_account($meId, param_string($_POST, 'password'));
                destroy_session();
                redirect('login.php?deleted=1');

            default:
                throw new InvalidArgumentException(t('errors.action_unknown'));
        }
    } catch (InvalidArgumentException $e) {
        set_flash('error', $e->getMessage());
    }

    redirect('profile.php');
}

$me = require_login();
$flash = take_flash();
$totpEnabled = (int) ($me['totp_enabled'] ?? 0) === 1;
$totpSetup = totp_setup_current((int) $me['id']);
$newRecoveryCodes = take_totp_new_codes();
$recoveryLeft = $totpEnabled ? recovery_codes_remaining((int) $me['id']) : 0;
$trustedDeviceList = $totpEnabled ? list_trusted_devices((int) $me['id']) : [];
$trustedDevices = count($trustedDeviceList);
$totpUri = $totpSetup !== null
    ? totp_uri((string) $totpSetup['secret'], (string) $me['username'])
    : '';
$blockedUsers = list_blocked_users((int) $me['id']);
$savedMessages = list_saved_messages((int) $me['id']);
$pageTitle = t('title.profile');
$withAppJs = true;
$withLottieJs = true;
$withQrJs = $totpSetup !== null;
require PIGEON_ROOT . '/src/views/header.php';
?>
<?php $activeNav = 'profile'; require PIGEON_ROOT . '/src/views/topbar.php'; ?>

<main class="page profile-page" data-profile>
  <section class="profile-head">
    <span class="<?= e(avatar_class($me)) ?> avatar-big" data-avatar-preview aria-hidden="true"><?= e(avatar_emoji($me)) ?></span>
    <div class="profile-copy">
      <p class="eyebrow"><?= e(t('profile.eyebrow')) ?></p>
      <h1><?= e((string) $me['username']) ?></h1>
      <p class="muted"><?= e(t('profile.member_since', ['date' => date(t('date.format'), utc_ts((string) $me['created_at']))])) ?></p>
    </div>
    <div class="profile-bird" aria-hidden="true"><?= pigeon_art_svg() ?></div>
  </section>

  <?php if ($flash !== null): ?>
    <p class="flash flash-<?= e((string) $flash['type']) ?>" role="status"><?= e((string) $flash['message']) ?></p>
  <?php endif; ?>

  <section class="card">
    <h2><?= e(t('profile.account')) ?></h2>
    <form method="post" action="<?= e(url('profile.php')) ?>" class="form form-row">
      <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
      <input type="hidden" name="action" value="username">
      <label class="field">
        <span><?= e(t('profile.username')) ?></span>
        <input name="username" type="text" value="<?= e((string) $me['username']) ?>"
               required minlength="3" maxlength="20" pattern="[A-Za-z0-9_]{3,20}"
               autocomplete="username" autocapitalize="none">
      </label>
      <button class="btn btn-primary" type="submit"><?= e(t('profile.save_username')) ?></button>
    </form>
  </section>

  <section class="card">
    <h2><?= e(t('profile.password')) ?></h2>
    <form method="post" action="<?= e(url('profile.php')) ?>" class="form">
      <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
      <input type="hidden" name="action" value="password">
      <label class="field">
        <span><?= e(t('profile.current_password')) ?></span>
        <input name="current_password" type="password" required autocomplete="current-password">
      </label>
      <label class="field">
        <span><?= e(t('profile.new_password')) ?></span>
        <input name="new_password" type="password" required minlength="8" autocomplete="new-password">
      </label>
      <label class="field">
        <span><?= e(t('profile.repeat_new_password')) ?></span>
        <input name="confirm_password" type="password" required minlength="8" autocomplete="new-password">
      </label>
      <button class="btn btn-primary" type="submit"><?= e(t('profile.update_password')) ?></button>
    </form>
  </section>

  <section class="card">
    <h2><?= e(t('profile.avatar')) ?></h2>
    <form method="post" action="<?= e(url('profile.php')) ?>" class="form" data-avatar-form>
      <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
      <input type="hidden" name="action" value="avatar">
      <fieldset class="fieldset">
        <legend><?= e(t('profile.symbol')) ?></legend>
        <div class="choice-grid">
          <?php foreach (avatar_symbols() as $symbol): ?>
            <label class="choice">
              <input type="radio" name="avatar_emoji" value="<?= e($symbol) ?>"
                <?= avatar_is_art($symbol) ? 'aria-label="' . e(avatar_symbol_label($symbol)) . '"' : '' ?>
                <?= $symbol === (string) $me['avatar_emoji'] ? 'checked' : '' ?>>
              <?php if (avatar_is_art($symbol)): ?>
                <span class="choice-face choice-face-art" aria-hidden="true">
                  <img src="<?= e(url(avatar_art()[$symbol])) ?>" alt="" width="34" height="34" decoding="async">
                </span>
              <?php else: ?>
                <span class="choice-face"><?= e($symbol) ?></span>
              <?php endif; ?>
            </label>
          <?php endforeach; ?>
        </div>
      </fieldset>
      <fieldset class="fieldset">
        <legend><?= e(t('profile.color')) ?></legend>
        <div class="choice-grid choice-grid-colors">
          <?php foreach (avatar_colors() as $color): ?>
            <label class="choice choice-color" title="<?= e(avatar_color_label($color)) ?>">
              <input type="radio" name="avatar_color" value="<?= e($color) ?>"
                aria-label="<?= e(avatar_color_label($color)) ?>"
                <?= $color === avatar_color($me) ? 'checked' : '' ?>>
              <span class="swatch avatar-<?= e($color) ?>"></span>
            </label>
          <?php endforeach; ?>
        </div>
      </fieldset>
      <button class="btn btn-primary" type="submit"><?= e(t('profile.save_avatar')) ?></button>
    </form>
  </section>

  <section class="card" id="sicurezza">
    <h2><?= e(t('profile.security')) ?></h2>
    <p class="muted card-intro"><?= e(t('profile.security_intro')) ?></p>

    <?php if ($newRecoveryCodes !== []): ?>
      <div class="recovery-box" role="status">
        <h3><?= e(t('profile.recovery_codes_title')) ?></h3>
        <p class="muted"><?= e(t('profile.recovery_codes_intro')) ?></p>
        <ul class="recovery-list">
          <?php foreach ($newRecoveryCodes as $code): ?>
            <li><code><?= e((string) $code) ?></code></li>
          <?php endforeach; ?>
        </ul>
      </div>
    <?php endif; ?>

    <p class="security-status">
      <span class="status-dot <?= $totpEnabled ? 'status-on' : 'status-off' ?>" aria-hidden="true"></span>
      <strong><?= e($totpEnabled ? t('profile.totp_active') : t('profile.totp_inactive')) ?></strong>
      <?php if ($totpEnabled): ?>
        <span class="muted"><?= e(t('profile.recovery_left', ['count' => $recoveryLeft])) ?></span>
      <?php endif; ?>
    </p>

    <?php if ($totpEnabled): ?>
      <form method="post" action="<?= e(url('profile.php')) ?>" class="form">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="totp_disable">
        <label class="field">
          <span><?= e(t('profile.current_password')) ?></span>
          <input name="password" type="password" required autocomplete="current-password">
        </label>
        <label class="field">
          <span><?= e(t('profile.totp_code_label')) ?></span>
          <input name="code" type="text" required inputmode="numeric" maxlength="32"
                 autocomplete="one-time-code" autocapitalize="characters" spellcheck="false">
        </label>
        <button class="btn btn-ghost" type="submit"><?= e(t('profile.disable_totp')) ?></button>
      </form>

      <div class="trusted-devices">
        <h3><?= e(t('profile.trusted_devices')) ?></h3>
        <p class="muted small-note">
          <?php if ($trustedDevices > 0): ?>
            <?= e(t($trustedDevices === 1 ? 'profile.trusted_devices_one' : 'profile.trusted_devices_many', [
                'count' => $trustedDevices,
                'days' => TRUSTED_DEVICE_DAYS,
            ])) ?>
          <?php else: ?>
            <?= e(t('profile.trusted_devices_none')) ?>
          <?php endif; ?>
        </p>
        <?php if ($trustedDeviceList !== []): ?>
          <ul class="trusted-device-list">
            <?php foreach ($trustedDeviceList as $device): ?>
              <li class="trusted-device-row">
                <div class="trusted-device-copy">
                  <span class="trusted-device-name">
                    <?= e((string) $device['label']) ?>
                    <?php if ($device['is_current']): ?>
                      <span class="trusted-device-badge"><?= e(t('profile.device_this')) ?></span>
                    <?php endif; ?>
                  </span>
                  <span class="muted small-note">
                    <?php if ($device['last_used_at'] !== null): ?>
                      <?= e(t('profile.device_last_used', [
                          'date' => date(t('date.format'), utc_ts((string) $device['last_used_at'])),
                      ])) ?> ·
                    <?php endif; ?>
                    <?= e(t('profile.device_expires', [
                        'date' => date(t('date.format'), utc_ts((string) $device['expires_at'])),
                    ])) ?>
                  </span>
                </div>
                <form method="post" action="<?= e(url('profile.php')) ?>" class="inline-block-form">
                  <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                  <input type="hidden" name="action" value="totp_forget_device">
                  <input type="hidden" name="device_id" value="<?= e((string) $device['id']) ?>">
                  <button class="btn btn-ghost btn-small" type="submit"><?= e(t('profile.device_revoke')) ?></button>
                </form>
              </li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>
        <?php if ($trustedDevices > 0): ?>
          <form method="post" action="<?= e(url('profile.php')) ?>" class="inline-block-form">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="totp_forget_devices">
            <button class="btn btn-ghost btn-small" type="submit"><?= e(t('profile.forget_devices')) ?></button>
          </form>
        <?php endif; ?>
      </div>

    <?php elseif ($totpSetup !== null): ?>
      <div class="totp-setup">
        <p><?= t('profile.totp_setup_intro') ?></p>
        <div class="totp-qr" data-totp-uri="<?= e($totpUri) ?>"
             data-totp-label="<?= e(t('profile.qr_label', ['username' => (string) $me['username']])) ?>">
          <div class="totp-qr-frame" data-totp-qr>
            <p class="totp-qr-fallback muted"><?= e(t('profile.qr_fallback')) ?></p>
          </div>
          <p class="totp-qr-caption muted"><?= e(t('profile.qr_caption')) ?></p>
        </div>
        <p class="secret-line"><code><?= e(totp_format_secret((string) $totpSetup['secret'])) ?></code></p>
        <p class="muted secret-uri">
          <a href="<?= e($totpUri) ?>"><?= e(t('profile.open_auth_app')) ?></a>
        </p>
        <form method="post" action="<?= e(url('profile.php')) ?>" class="form">
          <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
          <input type="hidden" name="action" value="totp_confirm">
          <label class="field">
            <span><?= e(t('profile.confirm_code')) ?></span>
            <input name="code" type="text" required inputmode="numeric" maxlength="8"
                   autocomplete="one-time-code" autofocus>
          </label>
          <button class="btn btn-primary" type="submit"><?= e(t('profile.enable_totp')) ?></button>
        </form>
        <p class="muted small-note"><?= e(t('profile.setup_expires')) ?></p>
      </div>

    <?php else: ?>
      <form method="post" action="<?= e(url('profile.php')) ?>" class="inline-block-form">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="totp_begin">
        <button class="btn btn-primary" type="submit"><?= e(t('profile.enable_totp')) ?></button>
      </form>
    <?php endif; ?>
  </section>

  <?php if ($blockedUsers !== []): ?>
    <section class="card">
      <h2><?= e(t('profile.blocked_users')) ?></h2>
      <p class="muted card-intro"><?= e(t('profile.blocked_intro')) ?></p>
      <ul class="blocked-list">
        <?php foreach ($blockedUsers as $blockedUser): ?>
          <li class="blocked-row">
            <span class="blocked-user">
              <span class="<?= e(avatar_class($blockedUser)) ?> avatar-small" aria-hidden="true"><?= e(avatar_emoji($blockedUser)) ?></span>
              <span class="user-name"><?= e((string) $blockedUser['username']) ?></span>
            </span>
            <form method="post" action="<?= e(url('profile.php')) ?>" class="inline-block-form">
              <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
              <input type="hidden" name="action" value="unblock">
              <input type="hidden" name="user_id" value="<?= e((string) $blockedUser['id']) ?>">
              <button class="btn btn-ghost btn-small" type="submit"><?= e(t('profile.unblock')) ?></button>
            </form>
          </li>
        <?php endforeach; ?>
      </ul>
    </section>
  <?php endif; ?>

  <section class="card">
    <h2><?= e(t('profile.saved_messages')) ?></h2>
    <p class="muted card-intro"><?= e(t('profile.saved_intro')) ?></p>
    <?php if ($savedMessages === []): ?>
      <p class="muted"><?= e(t('profile.saved_empty')) ?></p>
    <?php else: ?>
      <ul class="saved-list">
        <?php foreach ($savedMessages as $saved): ?>
          <?php
          $savedAuthor = $saved['is_pigeon']
              ? t('js.pigeon_default')
              : ($saved['is_mine'] ? t('js.you') : (string) $saved['author']);
          $savedText = $saved['sticker'] !== null
              ? t('js.sticker_label', ['name' => message_sticker_label((string) $saved['sticker'])])
              : (string) $saved['content'];
          $savedTs = (int) strtotime((string) $saved['created_at']);
          ?>
          <li class="saved-row">
            <div class="saved-copy">
              <span class="saved-meta">
                <strong><?= e($savedAuthor) ?></strong>
                <span class="muted"><?= e(date(t('date.format'), $savedTs)) ?></span>
              </span>
              <p class="saved-text"><?= e($savedText) ?></p>
            </div>
            <a class="btn btn-ghost btn-small"
               href="<?= e(url('chat.php?with=' . rawurlencode((string) $saved['partner']) . '&m=' . (int) $saved['id'])) ?>">
              <?= e(t('profile.saved_open')) ?>
            </a>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
  </section>

  <section class="card">
    <h2><?= e(t('profile.notifications')) ?></h2>
    <p class="muted card-intro"><?= e(t('profile.notifications_intro')) ?></p>
    <p class="permission-line">
      <span class="permission-dot" data-notify-state></span>
      <span class="muted" data-notify-status><?= e(t('profile.checking_browser')) ?></span>
      <button class="btn btn-ghost btn-small" type="button" data-enable-notifications hidden>
        <?= e(t('profile.enable_in_browser')) ?>
      </button>
      <button class="btn btn-ghost btn-small" type="button" data-test-notifications hidden>
        <?= e(t('profile.push_test')) ?>
      </button>
    </p>
    <p class="muted" data-notify-feedback aria-live="polite" hidden></p>
    <form method="post" action="<?= e(url('profile.php')) ?>" class="form">
      <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
      <input type="hidden" name="action" value="notifications">
      <label class="check">
        <input type="checkbox" name="notify_messages" value="1"
          <?= (int) $me['notify_messages'] === 1 ? 'checked' : '' ?>>
        <span><?= e(t('profile.notify_messages')) ?></span>
      </label>
      <label class="check">
        <input type="checkbox" name="notify_pigeon" value="1"
          <?= (int) $me['notify_pigeon'] === 1 ? 'checked' : '' ?>>
        <span><?= e(t('profile.notify_pigeon')) ?></span>
      </label>
      <button class="btn btn-primary" type="submit"><?= e(t('profile.save_preferences')) ?></button>
    </form>
  </section>

  <section class="card">
    <h2><?= e(t('profile.privacy')) ?></h2>
    <p class="muted card-intro"><?= e(t('profile.privacy_intro')) ?></p>
    <form method="post" action="<?= e(url('profile.php')) ?>" class="form">
      <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
      <input type="hidden" name="action" value="privacy">
      <label class="check">
        <input type="checkbox" name="read_receipts" value="1"
          <?= (int) ($me['read_receipts'] ?? 1) === 1 ? 'checked' : '' ?>>
        <span><?= e(t('profile.read_receipts')) ?></span>
      </label>
      <p class="muted small-note"><?= e(t('profile.read_receipts_note')) ?></p>
      <button class="btn btn-primary" type="submit"><?= e(t('profile.save_preferences')) ?></button>
    </form>
  </section>

  <section class="card card-danger">
    <h2><?= e(t('profile.delete_account')) ?></h2>
    <p class="muted card-intro"><?= e(t('profile.delete_intro')) ?></p>
    <form method="post" action="<?= e(url('profile.php')) ?>" class="form">
      <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
      <input type="hidden" name="action" value="delete">
      <label class="field">
        <span><?= e(t('profile.current_password')) ?></span>
        <input name="password" type="password" required autocomplete="current-password">
      </label>
      <label class="check">
        <input type="checkbox" name="confirm_delete" value="1" required>
        <span><?= e(t('profile.confirm_delete')) ?></span>
      </label>
      <button class="btn btn-danger" type="submit"><?= e(t('profile.delete_account')) ?></button>
    </form>
  </section>
</main>
<?php require PIGEON_ROOT . '/src/views/footer.php'; ?>
