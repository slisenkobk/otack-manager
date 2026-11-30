<?php
// List toolbar: search + filters (GET form; the URL is the state). Inputs: $f, $active, $money, $stages, $types, $owners, $extra.
$sel = fn($a, $b) => (string)$a === (string)$b ? ' selected' : '';
?>
<form class="crm-lf" method="get" action="/crm" data-lf role="search">
  <input type="hidden" name="view" value="list">
  <?php foreach ($extra as $k => $v): ?><input type="hidden" name="<?= e((string)$k) ?>" value="<?= e((string)$v) ?>"><?php endforeach; ?>
  <?php if ($f['sort'] !== ''): ?><input type="hidden" name="sort" value="<?= e($f['sort']) ?>"><input type="hidden" name="dir" value="<?= e($f['dir']) ?>"><?php endif; ?>
  <div class="crm-lf__top">
    <label class="crm-lf__search"><span class="sr-only"><?= e(t('crm.list.search')) ?></span>
      <input class="input" type="search" name="q" value="<?= e($f['q']) ?>" maxlength="100" placeholder="<?= e(t('crm.list.search_ph')) ?>" autocomplete="off"></label>
    <button type="button" class="btn btn--secondary crm-lf__toggle" data-lf-toggle aria-expanded="false" aria-controls="crm-lf-panel">
      <i class="fa-solid fa-sliders" aria-hidden="true"></i> <?= e(t('crm.list.filters')) ?><?= $active > 0 ? ' <span class="crm-lf__n">' . (int)$active . '</span>' : '' ?>
    </button>
  </div>
  <div class="crm-lf__panel" id="crm-lf-panel" data-lf-panel>
    <label class="crm-lf__field"><span class="field__label"><?= e(t('crm.list.filter_owner')) ?></span>
      <select class="input" name="owner">
        <option value=""><?= e(t('crm.list.all')) ?></option>
        <option value="none"<?= $sel($f['owner'], 'none') ?>><?= e(t('crm.list.unassigned')) ?></option>
        <?php foreach ($owners as $o): ?><option value="<?= (int)$o['id'] ?>"<?= $sel($f['owner'], $o['id']) ?>><?= e($o['name']) ?></option><?php endforeach; ?>
      </select></label>
    <label class="crm-lf__field"><span class="field__label"><?= e(t('crm.list.filter_type')) ?></span>
      <select class="input" name="type">
        <option value=""><?= e(t('crm.list.all')) ?></option>
        <?php foreach ($types as $ty): ?><option value="<?= (int)$ty['id'] ?>"<?= $sel($f['type'], $ty['id']) ?>><?= e($ty['name']) ?></option><?php endforeach; ?>
      </select></label>
    <label class="crm-lf__field"><span class="field__label"><?= e(t('crm.list.filter_stage')) ?></span>
      <select class="input" name="stage">
        <option value=""><?= e(t('crm.list.all')) ?></option>
        <?php foreach ($stages as $s): ?><option value="<?= (int)$s['id'] ?>"<?= $sel($f['stage'], $s['id']) ?>><?= e($s['name']) ?></option><?php endforeach; ?>
      </select></label>
    <?php if ($money): ?>
      <label class="crm-lf__field"><span class="field__label"><?= e(t('crm.list.filter_pay')) ?></span>
        <select class="input" name="pay">
          <option value=""><?= e(t('crm.list.all')) ?></option>
          <?php foreach (['expected', 'partial', 'paid'] as $p): ?><option value="<?= $p ?>"<?= $sel($f['pay'], $p) ?>><?= e(t('crm_board.pay.' . $p)) ?></option><?php endforeach; ?>
        </select></label>
    <?php endif; ?>
    <label class="crm-lf__field"><span class="field__label"><?= e(t('crm.list.filter_deadline')) ?></span>
      <select class="input" name="deadline">
        <option value=""><?= e(t('crm.list.all')) ?></option>
        <?php foreach (['overdue' => t('crm.list.deadline.overdue'), 'week' => t('crm.list.deadline.week'), 'month' => t('crm.list.deadline.month'), 'none' => t('crm.list.deadline.none')] as $d => $label): ?><option value="<?= $d ?>"<?= $sel($f['deadline'], $d) ?>><?= e($label) ?></option><?php endforeach; ?>
      </select></label>
    <div class="crm-lf__actions">
      <button type="submit" class="btn btn--primary crm-lf__apply"><?= e(t('crm.list.apply')) ?></button>
      <a class="btn btn--ghost" href="<?= e('/crm?' . http_build_query(['view' => 'list'] + $extra)) ?>"><?= e(t('crm.list.reset')) ?></a>
      <button type="submit" class="btn btn--primary crm-lf__done"><?= e(t('crm.list.done')) ?></button>
    </div>
  </div>
</form>
