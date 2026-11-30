<?php
// One pipeline card (A3/A4 anatomy: title → type → amount → owner → next action → payment).
// Inputs: $card (CrmProjectQuery row; money keys exist for admins only), $money (bool), $locale.
// Rendered by board-column.php and by the paged/enroll JSON endpoints.
$pid  = (int)$card['project_id'];
$name = (string)$card['project_name'];
$na   = $card['next_action'] ?? null;
$pay  = $money ? ($card['payment_status'] ?? null) : null;
?>
<li class="crm-card" data-card data-project-id="<?= $pid ?>" data-stage-id="<?= (int)$card['stage_id'] ?>">
  <div class="crm-card__top">
    <a class="crm-card__title" href="/projects/<?= $pid ?>" data-open><?= e($name) ?></a>
    <button type="button" class="crm-card__move" data-move-menu aria-haspopup="menu" aria-expanded="false"
            aria-label="<?= e(t('crm_board.move_aria', ['name' => $name])) ?>">
      <i class="fa-solid fa-ellipsis-vertical" aria-hidden="true"></i>
    </button>
  </div>
  <div class="crm-card__meta">
    <?php if (!empty($card['type_name'])): ?><span class="crm-chip"><?= e((string)$card['type_name']) ?></span><?php endif; ?>
    <?php if (!empty($card['client_name'])): ?><span class="crm-card__client"><?= e((string)$card['client_name']) ?></span><?php endif; ?>
  </div>
  <?php if ($money): ?>
    <div class="crm-card__amount mono">
      <?= (int)($card['amount_minor'] ?? 0) > 0
          ? e(\App\Service\CrmMoney::format((int)$card['amount_minor'], (string)$card['currency'], $locale))
          : '—' ?>
    </div>
  <?php endif; ?>
  <div class="crm-card__owner">
    <?php if (!empty($card['owner_id'])): ?>
      <?= user_avatar_html((int)$card['owner_id'], (string)$card['owner_name'], $card['owner_avatar'] ?? null, 'xs', ['title' => '']) ?>
      <span class="crm-card__owner-name"><?= e((string)$card['owner_name']) ?></span>
    <?php else: ?>
      <span class="crm-card__none"><?= e(t('crm_board.no_owner')) ?></span>
    <?php endif; ?>
  </div>
  <?php if ($na): ?>
    <?php
      $due = (string)$na['due_date'];
      $when = match ($na['urgency']) {
          'overdue' => t('crm_board.overdue', ['n' => (string)$na['days']]),
          'today'   => t('crm_board.today'),
          default   => substr($due, 0, 4) === date('Y') ? date('d.m', strtotime($due)) : date('d.m.Y', strtotime($due)),
      };
      $icon = ['overdue' => 'fa-triangle-exclamation', 'today' => 'fa-clock', 'upcoming' => 'fa-calendar'][$na['urgency']];
    ?>
    <div class="crm-card__next crm-urgency crm-urgency--<?= e($na['urgency']) ?>" title="<?= e($na['text']) ?>">
      <i class="fa-solid <?= $icon ?>" aria-hidden="true"></i>
      <span class="crm-urgency__when"><?= e($when) ?></span>
      <span class="crm-urgency__text"><?= e((string)$na['text']) ?></span>
    </div>
  <?php else: ?>
    <div class="crm-card__next crm-card__none"><?= e(t('crm_board.next_none')) ?></div>
  <?php endif; ?>
  <?php if ($pay): ?>
    <div class="crm-card__pay">
      <span class="crm-pay crm-pay--<?= e($pay) ?>"><?= e(match ($pay) {
          'paid'    => t('crm_board.pay.paid'),
          'partial' => t('crm_board.pay.partial'),
          default   => t('crm_board.pay.expected'),
      }) ?></span>
    </div>
  <?php endif; ?>
</li>
