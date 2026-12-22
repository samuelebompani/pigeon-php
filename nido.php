<?php
declare(strict_types=1);

require_once __DIR__ . '/src/bootstrap.php';

$me = require_login();
$with = trim(param_string($_GET, 'with'));

if ($with === '') {
    redirect('index.php');
}

try {
    $other = find_chat_partner($with, (int) $me['id']);
} catch (NotFoundException $e) {
    render_error_page(404, t('errors.user_not_found_title'), t('errors.user_not_found_message'));
} catch (InvalidArgumentException $e) {
    render_error_page(400, t('errors.nido_invalid_title'), $e->getMessage());
}

$chatId = get_or_create_chat((int) $me['id'], (int) $other['id']);
$backUrl = url('nido.php?with=' . rawurlencode((string) $other['username']));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf_form();
    $action = param_string($_POST, 'action');
    $fedOk = false;

    try {
        switch ($action) {
            case 'request':
                pigeon_request($chatId, (int) $me['id']);
                set_flash('success', t('nido.flash_requested'));
                break;
            case 'accept':
                pigeon_accept($chatId, (int) $me['id']);
                set_flash('success', t('nido.flash_adopted'));
                break;
            case 'decline':
            case 'cancel':
                pigeon_cancel_request($chatId, (int) $me['id'], $action);
                set_flash('success', $action === 'decline' ? t('nido.flash_declined') : t('nido.flash_cancelled'));
                break;
            case 'feed':
                pigeon_feed($chatId, (int) $me['id']);
                set_flash('success', t('nido.flash_fed'));
                $fedOk = true;
                break;
            case 'style':
                pigeon_update_style($chatId, $_POST);
                set_flash('success', t('nido.flash_style'));
                break;
            default:
                throw new InvalidArgumentException(t('errors.action_unknown'));
        }
    } catch (ConflictException | InvalidArgumentException $e) {
        set_flash('error', $e->getMessage());
    }

    $redirect = 'nido.php?with=' . rawurlencode((string) $other['username']);
    if ($fedOk) {
        $redirect .= '&fed=1';
    }
    redirect($redirect);
}

$pigeon = get_pigeon($chatId);
$now = time();
$hunger = $pigeon !== null && $pigeon['status'] === 'active'
    ? current_hunger($pigeon, $now)
    : 0;
$style = $pigeon !== null ? pigeon_style_from_row($pigeon) : pigeon_normalize_style([]);
$flash = take_flash();

$sounds = [];
$cooCount = 0;
if ($pigeon !== null && $pigeon['status'] === 'active') {
    $stmt = db()->prepare(
        'SELECT content, created_at FROM messages
         WHERE chat_id = ? AND user_id IS NULL
         ORDER BY id DESC LIMIT 12'
    );
    $stmt->execute([$chatId]);
    $sounds = array_reverse($stmt->fetchAll());

    $stmt = db()->prepare(
        'SELECT COUNT(*) FROM messages WHERE chat_id = ? AND user_id IS NULL'
    );
    $stmt->execute([$chatId]);
    $cooCount = (int) $stmt->fetchColumn();
}

$pageTitle = t('title.nido', ['username' => (string) $other['username']]);
$withAppJs = true;
$withLottieJs = true;
require PIGEON_ROOT . '/src/views/header.php';
?>
<?php $activeNav = 'nests'; require PIGEON_ROOT . '/src/views/topbar.php'; ?>

<main class="page nido-page">
  <p class="breadcrumb">
    <a href="<?= e(url('chat.php?with=' . rawurlencode((string) $other['username']))) ?>"><?= e(t('nido.back_chat', ['username' => (string) $other['username']])) ?></a>
  </p>

  <?php if ($flash !== null): ?>
    <p class="flash flash-<?= e((string) $flash['type']) ?>" role="status"><?= e((string) $flash['message']) ?></p>
  <?php endif; ?>

  <?php if ($pigeon === null): ?>
    <section class="nido-hero nido-hero-empty">
      <div class="nido-bird pigeon-stage" aria-hidden="true"><?= pigeon_egg_svg() ?></div>
      <div class="nido-copy">
        <p class="eyebrow"><?= e(t('nido.empty_eyebrow', ['username' => (string) $other['username']])) ?></p>
        <h1><?= e(t('nido.empty_title')) ?></h1>
        <p class="muted"><?= e(t('nido.empty_body')) ?></p>
        <form method="post" action="<?= e($backUrl) ?>" class="inline-block-form">
          <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
          <input type="hidden" name="action" value="request">
          <button class="btn btn-primary" type="submit"><?= e(t('nido.adopt_together')) ?></button>
        </form>
      </div>
    </section>

  <?php elseif ($pigeon['status'] === 'pending'): ?>
    <?php $mine = (int) $pigeon['requested_by'] === (int) $me['id']; ?>
    <section class="nido-hero nido-hero-pending">
      <div class="nido-bird pigeon-stage" aria-hidden="true"><?= pigeon_egg_svg() ?></div>
      <div class="nido-copy">
        <p class="eyebrow"><?= e(t('nido.pending_eyebrow')) ?></p>
        <h1>
          <?= e($mine
              ? t('nido.pending_waiting', ['username' => (string) $other['username']])
              : t('nido.pending_wants', ['username' => (string) $other['username']])) ?>
        </h1>
        <p class="muted">
          <?= e($mine ? t('nido.pending_waiting_body') : t('nido.pending_wants_body')) ?>
        </p>
        <div class="action-row">
          <form method="post" action="<?= e($backUrl) ?>">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="<?= $mine ? 'cancel' : 'decline' ?>">
            <button class="btn btn-ghost" type="submit"><?= e($mine ? t('nido.cancel_request') : t('nido.decline')) ?></button>
          </form>
          <?php if (!$mine): ?>
            <form method="post" action="<?= e($backUrl) ?>">
              <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
              <input type="hidden" name="action" value="accept">
              <button class="btn btn-primary" type="submit"><?= e(t('nido.accept_adopt')) ?></button>
            </form>
          <?php endif; ?>
        </div>
      </div>
    </section>

  <?php else: ?>
    <?php
    $elapsed = max(0, $now - utc_ts((string) $pigeon['hunger_updated_at']));
    $nextStep = HUNGER_INTERVAL_S - ($elapsed % HUNGER_INTERVAL_S);
    $justFed = ($_GET['fed'] ?? '') === '1';
    $heroAnimation = $justFed ? 'eat' : ($hunger >= MAX_HUNGER - 20 ? 'sad' : 'idle');
    ?>
    <section class="nido-hero" data-pigeon-flight>
      <div class="nido-bird nido-bird-live pigeon-stage <?= e(pigeon_state_classes((string) $pigeon['personality'], $hunger)) ?>" data-pigeon-avatar data-pigeon-idle="<?= e($hunger >= MAX_HUNGER - 20 ? 'sad' : 'idle') ?>" aria-hidden="true"><?= pigeon_lottie_html($heroAnimation, '', $style) ?></div>
      <div class="nido-copy">
        <p class="eyebrow"><?= e(t('nido.active_eyebrow', ['username' => (string) $other['username']])) ?></p>
        <h1><?= e((string) $pigeon['name']) ?></h1>
        <p class="muted"><?= e(t('nido.personality')) ?>: <strong><?= e(personality_label((string) $pigeon['personality'])) ?></strong></p>
        <p class="nido-mood"><?= e(hunger_label($hunger)) ?></p>
        <button class="btn btn-ghost btn-small nido-fly" type="button" data-pigeon-fly
                aria-label="<?= e(t('nido.fly_aria', ['name' => (string) $pigeon['name']])) ?>">
          <?= e(t('nido.fly')) ?>
        </button>
      </div>
    </section>

    <div class="nido-grid">
      <section class="card card-hunger">
        <div class="hunger-head">
          <span class="hunger-label"><?= e(t('nido.hunger')) ?></span>
          <span class="hunger-value"><?= e((string) $hunger) ?>%</span>
        </div>
        <div class="hunger-track hunger-track-big">
          <progress class="hunger-bar <?= $hunger >= 80 ? 'hunger-high' : ($hunger >= 40 ? 'hunger-mid' : 'hunger-low') ?>"
                    max="100" value="<?= e((string) $hunger) ?>"
                    aria-label="<?= e(t('nido.hunger_aria', ['percent' => $hunger])) ?>"></progress>
        </div>
        <p class="muted hunger-note">
          <?php if ($hunger >= MAX_HUNGER): ?>
            <?= e(t('nido.hunger_max')) ?>
          <?php else: ?>
            <?= e(t('nido.hunger_next', [
                'step' => HUNGER_STEP,
                'minutes' => max(1, (int) ceil($nextStep / 60)),
            ])) ?>
          <?php endif; ?>
        </p>
        <form method="post" action="<?= e($backUrl) ?>" class="inline-block-form">
          <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
          <input type="hidden" name="action" value="feed">
          <button class="btn btn-green" type="submit"><?= e(t('nido.feed', ['name' => (string) $pigeon['name']])) ?></button>
        </form>
      </section>

      <section class="card">
        <h2><?= e(t('nido.card_title')) ?></h2>
        <dl class="fact-grid">
          <div class="fact">
            <dt><?= e(t('nido.fact_personality')) ?></dt>
            <dd><?= e(personality_label((string) $pigeon['personality'])) ?></dd>
          </div>
          <div class="fact">
            <dt><?= e(t('nido.fact_since')) ?></dt>
            <dd><?= e(date(t('date.format'), utc_ts((string) $pigeon['created_at']))) ?></dd>
          </div>
          <div class="fact">
            <dt><?= e(t('nido.fact_coos')) ?></dt>
            <dd><?= e((string) $cooCount) ?></dd>
          </div>
          <div class="fact">
            <dt><?= e(t('nido.fact_state')) ?></dt>
            <dd><?= e(hunger_label($hunger)) ?></dd>
          </div>
        </dl>
      </section>
    </div>

    <section class="card pigeon-style-card">
      <h2><?= e(t('nido.style_title')) ?></h2>
      <p class="muted card-intro"><?= e(t('nido.style_intro')) ?></p>
      <form method="post" action="<?= e($backUrl) ?>" class="form pigeon-style-form">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="style">

        <fieldset class="fieldset">
          <legend><?= e(t('nido.style_color')) ?></legend>
          <div class="choice-grid choice-grid-colors">
            <?php foreach (pigeon_colors() as $color): ?>
              <label class="choice choice-color" title="<?= e(t('pip.color_' . $color)) ?>">
                <input type="radio" name="color" value="<?= e($color) ?>"
                  aria-label="<?= e(t('pip.color_' . $color)) ?>"
                  <?= $style['color'] === $color ? 'checked' : '' ?>>
                <span class="swatch pip-color-<?= e($color) ?>"></span>
              </label>
            <?php endforeach; ?>
          </div>
        </fieldset>

        <fieldset class="fieldset">
          <legend><?= e(t('nido.style_eyes')) ?></legend>
          <div class="choice-grid choice-grid-colors">
            <label class="choice" title="<?= e(t('nido.style_eyes_default')) ?>">
              <input type="radio" name="eyes" value=""
                aria-label="<?= e(t('nido.style_eyes_default')) ?>"
                <?= $style['eyes'] === null ? 'checked' : '' ?>>
              <span class="choice-face">👁️</span>
            </label>
            <?php foreach (pigeon_eye_colors() as $eye): ?>
              <label class="choice choice-color" title="<?= e(t('pip.eye_' . $eye)) ?>">
                <input type="radio" name="eyes" value="<?= e($eye) ?>"
                  aria-label="<?= e(t('pip.eye_' . $eye)) ?>"
                  <?= $style['eyes'] === $eye ? 'checked' : '' ?>>
                <span class="swatch pip-eye-<?= e($eye) ?>"></span>
              </label>
            <?php endforeach; ?>
          </div>
        </fieldset>

        <div class="pigeon-style-grid">
          <?php foreach (pigeon_accessory_zones() as $zone => $options): ?>
            <label class="field">
              <span><?= e(t('nido.style_zone_' . $zone)) ?></span>
              <select name="accessory_<?= e($zone) ?>">
                <option value=""><?= e(t('nido.style_none')) ?></option>
                <?php foreach ($options as $accessory): ?>
                  <option value="<?= e($accessory) ?>" <?= in_array($accessory, $style['accessories'], true) ? 'selected' : '' ?>>
                    <?= e(t('pip.acc_' . $accessory)) ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </label>
          <?php endforeach; ?>

          <label class="field">
            <span><?= e(t('nido.style_food')) ?></span>
            <select name="food">
              <?php foreach (pigeon_foods() as $food): ?>
                <option value="<?= e($food) ?>" <?= $style['food'] === $food ? 'selected' : '' ?>>
                  <?= e(t('pip.food_' . $food)) ?>
                </option>
              <?php endforeach; ?>
            </select>
          </label>
        </div>

        <button class="btn btn-primary" type="submit"><?= e(t('nido.style_save')) ?></button>
      </form>
    </section>

    <section class="card">
      <h2><?= e(t('nido.last_coos')) ?></h2>
      <?php if ($sounds === []): ?>
        <p class="muted"><?= e(t('nido.no_coos')) ?></p>
      <?php else: ?>
        <ul class="coo-list">
          <?php foreach ($sounds as $sound): ?>
            <li>
              <span class="coo-text"><?= e((string) $sound['content']) ?></span>
              <time datetime="<?= e(utc_to_iso((string) $sound['created_at'])) ?>">
                <?= e(date(t('date.format_time'), utc_ts((string) $sound['created_at']))) ?>
              </time>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php endif; ?>
    </section>
  <?php endif; ?>
</main>
<?php require PIGEON_ROOT . '/src/views/footer.php'; ?>
