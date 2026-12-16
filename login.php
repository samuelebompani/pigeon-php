<?php
declare(strict_types=1);

require_once __DIR__ . '/src/bootstrap.php';

if (current_user_id() !== null) {
    redirect('index.php');
}

$error = null;
$notice = param_string($_GET, 'deleted') === '1'
    ? t('login.notice_deleted')
    : (param_string($_GET, 'expired') === '1'
        ? t('login.notice_expired')
        : null);
$username = '';
$step = param_string($_GET, 'step');
$twoFactorUser = pending_two_factor();

if ($step === '2fa' && $twoFactorUser === null) {
    redirect('login.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (param_string($_POST, 'action') === 'cancel_2fa') {
        if (csrf_valid($_POST['csrf_token'] ?? null)) {
            cancel_two_factor();
        }
        redirect('login.php');
    }

    $isTwoFactorPost = $twoFactorUser !== null && param_string($_POST, 'step') === '2fa';

    if (!csrf_valid($_POST['csrf_token'] ?? null)) {
        http_response_code(400);
        $error = t('login.error_session');
    } elseif ($isTwoFactorPost) {
        $code = trim(param_string($_POST, 'code'));
        $ip = client_ip();
        $username = (string) $twoFactorUser['username'];

        if (totp_rate_limited($ip, $username)) {
            http_response_code(429);
            $error = t('login.error_two_factor_limited');
        } elseif ($code === '') {
            $error = t('login.error_code_missing');
        } elseif (complete_two_factor($code)) {
            if (param_string($_POST, 'remember') === '1') {
                trusted_device_remember((int) $twoFactorUser['id']);
            }
            redirect('index.php');
        } else {
            $error = t('login.error_code_invalid');
        }
    } else {
        $username = trim(param_string($_POST, 'username'));
        $password = param_string($_POST, 'password');
        $ip = client_ip();

        if (login_rate_limited($ip, $username)) {
            http_response_code(429);
            $error = t('login.error_rate_limited');
        } elseif ($username === '' || $password === '') {
            $error = t('login.error_missing');
        } else {
            $user = attempt_login($username, $password);
            if ($user === null) {
                record_login_failure($ip, $username);
                $error = t('login.error_invalid');
            } elseif ((int) $user['totp_enabled'] === 1) {
                if (trusted_device_matches((int) $user['id'])) {
                    login_session((int) $user['id']);
                    redirect('index.php');
                }
                start_two_factor($user);
                redirect('login.php?step=2fa');
            } else {
                login_session((int) $user['id']);
                redirect('index.php');
            }
        }
    }
}

$pageTitle = $twoFactorUser !== null ? t('title.two_factor') : t('title.login');
$bodyClass = 'auth-page';
$withAppJs = true;
$withLottieJs = true;
require PIGEON_ROOT . '/src/views/header.php';
?>
<main class="auth-wrap">
  <section class="auth-card">
    <?= locale_toggle_html('lang-toggle auth-lang') ?>
    <div class="auth-brand" aria-hidden="true"><?= pigeon_art_svg() ?></div>
    <?php if ($twoFactorUser !== null): ?>
      <h1><?= e(t('login.two_factor_title')) ?></h1>
      <p class="muted auth-sub">
        <?= e(t('login.two_factor_intro', ['username' => (string) $twoFactorUser['username']])) ?>
      </p>
    <?php else: ?>
      <h1>Pigeon</h1>
      <p class="muted auth-sub"><?= e(t('login.subtitle')) ?></p>
      <p class="auth-badges">
        <span class="auth-badge"><?= e(t('login.badge_chat')) ?></span>
        <span class="auth-badge"><?= e(t('login.badge_2fa')) ?></span>
        <span class="auth-badge"><?= e(t('login.badge_pigeon')) ?></span>
      </p>
    <?php endif; ?>

    <?php if ($error !== null): ?>
      <p class="form-error" role="alert"><?= e($error) ?></p>
    <?php elseif ($notice !== null): ?>
      <p class="form-notice" role="status"><?= e($notice) ?></p>
    <?php endif; ?>

    <?php if ($twoFactorUser !== null): ?>
      <form method="post" action="<?= e(url('login.php?step=2fa')) ?>" class="form">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="step" value="2fa">
        <label class="field">
          <span><?= e(t('login.code_label')) ?></span>
          <input name="code" type="text" required autofocus inputmode="numeric"
                 autocomplete="one-time-code" autocapitalize="characters"
                 spellcheck="false" maxlength="32" placeholder="123 456">
          <small class="field-hint"><?= e(t('login.code_hint')) ?></small>
        </label>
        <label class="check">
          <input type="checkbox" name="remember" value="1">
          <span><?= e(t('login.remember', ['days' => TRUSTED_DEVICE_DAYS])) ?></span>
        </label>
        <p class="muted small-note">
          <?= e(t('login.remember_note', ['days' => TRUSTED_DEVICE_DAYS])) ?>
        </p>
        <button class="btn btn-primary btn-block" type="submit"><?= e(t('login.verify')) ?></button>
      </form>
      <form method="post" action="<?= e(url('login.php')) ?>" class="inline-block-form auth-cancel">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="cancel_2fa">
        <button class="btn btn-ghost btn-small" type="submit"><?= e(t('login.cancel_2fa')) ?></button>
      </form>
    <?php else: ?>
      <form method="post" action="<?= e(url('login.php')) ?>" class="form">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <label class="field">
          <span><?= e(t('login.username')) ?></span>
          <input name="username" type="text" value="<?= e($username) ?>" required
                 maxlength="20" autocomplete="username" autocapitalize="none" autofocus>
        </label>
        <label class="field">
          <span><?= e(t('login.password')) ?></span>
          <input name="password" type="password" required autocomplete="current-password">
        </label>
        <button class="btn btn-primary btn-block" type="submit"><?= e(t('login.submit')) ?></button>
      </form>
    <?php endif; ?>

    <p class="muted auth-alt"><?= e(t('login.no_account')) ?> <a href="<?= e(url('register.php')) ?>"><?= e(t('login.register_link')) ?></a></p>
  </section>
</main>
<?php require PIGEON_ROOT . '/src/views/footer.php'; ?>
