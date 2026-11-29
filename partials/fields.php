<?php
/** Reusable text field: label, optional hint, input and an error slot wired with ARIA. */
function text_field(string $id, string $label, array $o = []): void
{
    $hintId = $id . '-hint';
    $errId = $id . '-error';
    $describedBy = trim(($o['hint'] ?? null ? $hintId . ' ' : '') . $errId);
    ?>
    <div class="field">
      <label class="field__label" for="<?= e($id) ?>"><?= e($label) ?><?php if (!empty($o['required'])): ?> <span class="field__req">(required)</span><?php endif; ?></label>
      <input class="field__input" id="<?= e($id) ?>" name="<?= e($o['name'] ?? $id) ?>" type="<?= e($o['type'] ?? 'text') ?>"
             aria-describedby="<?= e($describedBy) ?>" <?= !empty($o['required']) ? 'aria-required="true"' : '' ?> <?= $o['attrs'] ?? '' ?>>
      <?php if (!empty($o['hint'])): ?><p class="field__hint" id="<?= e($hintId) ?>"><?= e($o['hint']) ?></p><?php endif; ?>
      <p class="field__error" id="<?= e($errId) ?>" hidden></p>
    </div>
    <?php
}
