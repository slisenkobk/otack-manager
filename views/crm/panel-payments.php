<?php
// Payments + totals section (admin only; re-rendered after every payment write).
// Inputs: $project, $payments, $locale, $paid, $remaining, $payStatus (expected|partial|paid|null), $today (app timezone).
// Every payment says its state in words: expected until the receipt is confirmed in a dialog (crm-payment-receipt.js).
use App\Service\CrmMoney;
$cur = (string)$project['currency'];
$d = fn(?string $iso) => $iso ? date('d.m.Y', strtotime($iso)) : '';
?>
<div class="crm-panel__block crm-panel__payments" data-panel-payments data-today="<?= e($today) ?>" data-project-name="<?= e((string)$project['project_name']) ?>">
  <div class="crm-panel__summary">
    <dl class="crm-panel__totals">
      <div><dt><?= e(t('crm.panel.payments.amount')) ?></dt><dd class="mono" data-total="amount"><?= e(CrmMoney::format((int)$project['amount_minor'], $cur, $locale)) ?></dd></div>
      <div><dt><?= e(t('crm.panel.payments.paid')) ?></dt><dd class="mono" data-total="paid"><?= e(CrmMoney::format($paid, $cur, $locale)) ?></dd></div>
      <div><dt><?= e(t('crm.panel.payments.remaining')) ?></dt><dd class="mono" data-total="remaining"><?= e(CrmMoney::format($remaining, $cur, $locale)) ?></dd></div>
    </dl>
  </div>
  <div class="crm-panel__paybody">
    <div class="crm-panel__group-head">
      <h4 class="crm-panel__h crm-panel__h--sub"><?= e(t('crm.panel.payments.title')) ?></h4>
      <?php if ($payStatus): ?>
        <span class="crm-pay crm-pay--<?= e($payStatus) ?>" data-pay-status="<?= e($payStatus) ?>"><?= e(match ($payStatus) {
            'paid'    => t('crm_board.pay.paid'),
            'partial' => t('crm_board.pay.partial'),
            default   => t('crm_board.pay.expected'),
        }) ?></span>
      <?php endif; ?>
    </div>
    <ul class="crm-panel__list" data-payment-list>
      <?php foreach ($payments as $p): $isPaid = (string)($p['paid_date'] ?? '') !== '';
        $meta = array_filter([
            $p['planned_date'] ? t('crm.panel.payments.planned', ['date' => $d($p['planned_date'])]) : '',
            $isPaid ? t('crm.panel.payments.paid_on', ['date' => $d($p['paid_date'])]) : '',
        ]); ?>
        <li class="crm-panel__payment<?= $isPaid ? ' is-paid' : '' ?>" data-payment-id="<?= (int)$p['id'] ?>">
          <span class="crm-panel__payment-label" data-payment-label><?= e((string)$p['label']) ?></span>
          <span class="crm-panel__payment-amount mono" data-payment-amount><?= e(CrmMoney::format((int)$p['amount_minor'], $cur, $locale)) ?></span>
          <span class="crm-paystate crm-paystate--<?= $isPaid ? 'received' : 'expected' ?>" data-payment-state="<?= $isPaid ? 'received' : 'expected' ?>">
            <i class="fa-solid <?= $isPaid ? 'fa-check' : 'fa-clock' ?>" aria-hidden="true"></i><?= e($isPaid ? t('crm.panel.payments.state_received') : t('crm.panel.payments.state_expected')) ?></span>
          <?php if ($meta): ?><span class="crm-panel__payment-meta"<?= $isPaid ? ' data-paid-date="' . e((string)$p['paid_date']) . '"' : '' ?>><?= e(implode(' · ', $meta)) ?></span><?php endif; ?>
          <span class="crm-panel__payment-actions">
            <?php if ($isPaid): ?>
              <button type="button" class="btn btn--ghost btn--sm" data-action="unpay"><?= e(t('crm.panel.payments.unpay')) ?></button>
            <?php else: ?>
              <button type="button" class="btn btn--secondary btn--sm" data-action="pay"><?= e(t('crm.panel.payments.mark_paid')) ?></button>
            <?php endif; ?>
            <?php if (!$isPaid): ?>
              <button type="button" class="btn btn--ghost btn--sm" data-action="delete-payment"
                      data-confirm="<?= e(t('crm.panel.payments.confirm_delete', ['label' => (string)$p['label']])) ?>"
                      aria-label="<?= e(t('common.delete')) ?>">
                <i class="fa-solid fa-trash" aria-hidden="true"></i>
              </button>
            <?php endif; ?>
          </span>
        </li>
      <?php endforeach; ?>
      <?php if (!$payments): ?><li class="crm-panel__empty" data-empty><?= e(t('crm.panel.payments.empty')) ?></li><?php endif; ?>
    </ul>
    <details class="crm-panel__add">
      <summary class="btn btn--secondary btn--sm"><i class="fa-solid fa-plus" aria-hidden="true"></i> <?= e(t('crm.panel.payments.add')) ?></summary>
      <form class="crm-panel__form" data-panel-form="payment-add" novalidate>
        <label class="crm-panel__fl crm-panel__fl--wide"><span class="crm-panel__label field__label"><?= e(t('crm.panel.payments.label')) ?></span>
          <input class="input" type="text" name="label" maxlength="200"></label>
        <label class="crm-panel__fl"><span class="crm-panel__label field__label"><?= e(t('crm.panel.payments.amount')) ?></span>
          <input class="input" type="text" name="amount" inputmode="decimal" autocomplete="off"></label>
        <label class="crm-panel__fl"><span class="crm-panel__label field__label"><?= e(t('crm.panel.payments.planned_date')) ?></span>
          <input class="input" type="date" name="planned_date"></label>
        <button type="submit" class="btn btn--secondary"><?= e(t('crm.panel.payments.add')) ?></button>
        <span class="crm-panel__error" data-panel-error hidden></span>
      </form>
    </details>
  </div>
</div>
