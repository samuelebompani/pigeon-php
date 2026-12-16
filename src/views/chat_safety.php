<?php
/**
 * Menu sicurezza della chat: blocca/sblocca e segnala.
 *
 * Variabili attese:
 * @var array $other
 * @var bool  $blocked
 * @var bool  $iBlocked
 * @var array $reportReasons
 * @var bool|null $canSetDisappearing
 * @var int|null  $disappearingSeconds
 * @var array|null $disappearingOptions
 */
$otherUsername = (string) $other['username'];
$chatUrl = url('chat.php?with=' . rawurlencode($otherUsername));
?>
<details class="chat-safety">
  <summary><?= e(t('safety.summary')) ?></summary>
  <div class="chat-safety-body">
    <?php if (!empty($canSetDisappearing)): ?>
      <div class="chat-disappearing">
        <form method="post" action="<?= e($chatUrl) ?>" class="form disappearing-form">
          <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
          <input type="hidden" name="action" value="set_disappearing">
          <label class="field">
            <span><?= e(t('chat.disappearing_title')) ?></span>
            <select name="seconds">
              <?php foreach (($disappearingOptions ?? disappearing_options()) as $secondsOption): ?>
                <option value="<?= e((string) (int) $secondsOption) ?>"
                  <?= (int) $secondsOption === (int) ($disappearingSeconds ?? 0) ? 'selected' : '' ?>>
                  <?= e(t('disappearing.' . (int) $secondsOption)) ?>
                </option>
              <?php endforeach; ?>
            </select>
            <small class="field-hint"><?= e(t('chat.disappearing_help')) ?></small>
          </label>
          <button class="btn btn-ghost btn-small" type="submit"><?= e(t('chat.disappearing_save')) ?></button>
        </form>
      </div>
    <?php endif; ?>

    <?php if (!$blocked): ?>
      <form method="post" action="<?= e($chatUrl) ?>" class="safety-block-form">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="block">
        <button class="btn btn-ghost btn-small" type="submit">
          <?= e(t('safety.block', ['username' => $otherUsername])) ?>
        </button>
        <span class="muted small-note">
          <?= e(t('safety.block_note')) ?>
        </span>
      </form>
    <?php endif; ?>

    <form method="post" action="<?= e($chatUrl) ?>" class="form safety-form">
      <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
      <input type="hidden" name="action" value="report">
      <label class="field">
        <span><?= e(t('safety.report', ['username' => $otherUsername])) ?></span>
        <select name="reason" required>
          <?php foreach ($reportReasons as $value => $label): ?>
            <option value="<?= e((string) $value) ?>"><?= e((string) $label) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label class="field">
        <span><?= e(t('safety.details')) ?></span>
        <textarea name="details" rows="2" maxlength="1000"
                  placeholder="<?= e(t('safety.details_placeholder')) ?>"></textarea>
      </label>
      <button class="btn btn-ghost btn-small" type="submit"><?= e(t('safety.submit_report')) ?></button>
    </form>
  </div>
</details>
