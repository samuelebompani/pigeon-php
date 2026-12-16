<?php
declare(strict_types=1);

require_once __DIR__ . '/src/bootstrap.php';

if (current_user_id() !== null) {
    redirect('index.php');
}

$error = null;
$username = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid($_POST['csrf_token'] ?? null)) {
        http_response_code(400);
        $error = t('login.error_session');
    } else {
        $username = trim(param_string($_POST, 'username'));
        $password = param_string($_POST, 'password');
        $confirm = param_string($_POST, 'password_confirm');
        $ip = client_ip();

        if (registration_rate_limited($ip)) {
            http_response_code(429);
            $error = t('register.error_rate_limited');
        } elseif ($password !== $confirm) {
            $error = t('register.error_password_mismatch');
        } else {
            try {
                register_user($username, $password);
                record_security_event('register', $ip, $username);
                redirect('index.php');
            } catch (InvalidArgumentException $e) {
                $error = $e->getMessage();
            }
        }
    }
}

$pageTitle = t('title.register');
$bodyClass = 'auth-page';
$withAppJs = true;
$withLottieJs = true;
require PIGEON_ROOT . '/src/views/header.php';
?>
<main class="auth-wrap">
  <section class="auth-card">
    <?= locale_toggle_html('lang-toggle auth-lang') ?>
    <div class="auth-brand" aria-hidden="true"><?= pigeon_art_svg() ?></div>
    <h1><?= e(t('register.heading')) ?></h1>
    <p class="muted auth-sub"><?= e(t('register.subtitle')) ?></p>
    <p class="auth-badges">
      <span class="auth-badge"><?= e(t('register.badge_no_app')) ?></span>
      <span class="auth-badge"><?= e(t('register.badge_pigeon')) ?></span>
    </p>

    <?php if ($error !== null): ?>
      <p class="form-error" role="alert"><?= e($error) ?></p>
    <?php endif; ?>

    <form method="post" action="<?= e(url('register.php')) ?>" class="form">
      <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
      <label class="field">
        <span><?= e(t('login.username')) ?></span>
        <input name="username" type="text" value="<?= e($username) ?>" required
               minlength="3" maxlength="20" pattern="[A-Za-z0-9_]{3,20}"
               autocomplete="username" autocapitalize="none" autofocus>
        <small class="field-hint"><?= e(t('register.username_hint')) ?></small>
      </label>
      <label class="field">
        <span><?= e(t('login.password')) ?></span>
        <input name="password" type="password" required minlength="8"
               autocomplete="new-password">
        <small class="field-hint"><?= e(t('register.password_hint')) ?></small>
      </label>
      <label class="field">
        <span><?= e(t('register.confirm_password')) ?></span>
        <input name="password_confirm" type="password" required minlength="8"
               autocomplete="new-password">
      </label>
      <button class="btn btn-primary btn-block" type="submit"><?= e(t('register.submit')) ?></button>
    </form>

    <p class="muted auth-alt"><?= e(t('register.have_account')) ?> <a href="<?= e(url('login.php')) ?>"><?= e(t('register.login_link')) ?></a></p>
  </section>
</main>
<?php require PIGEON_ROOT . '/src/views/footer.php'; ?>
