<?php
$currentUserId      = $currentUserId ?? null;
$isAdmin            = $isAdmin ?? false;
$commentAttachments = $commentAttachments ?? [];

$canPost = $canPost ?? false;
$earlier = $earlier ?? 0;
?>
<div class="comment-thread" data-entity-type="<?= e($entityType) ?>" data-entity-id="<?= (int)$entityId ?>">
  <h3 class="comment-thread__title"><?= e(t('tasks.comments')) ?></h3>
  <?php if ($earlier > 0): ?>
    <div class="activity-load-more" data-earlier>
      <button type="button" class="btn btn--secondary"><?= e(t('comments.earlier', ['n' => (int)$earlier])) ?></button>
    </div>
  <?php endif; ?>
  <div class="comment-list">
    <?php require __DIR__ . '/comment-items.php'; ?>
  </div>
  <?php if ($canPost): ?>
    <form class="comment-composer" data-composer="root">
      <textarea class="textarea" name="body" placeholder="<?= e(t('tasks.comment_placeholder')) ?>" rows="3"></textarea>
      <div class="comment-composer__row">
        <label class="btn btn--ghost comment-composer__attach" title="<?= e(t('attach.attach_files')) ?>">
          <i class="fa-solid fa-paperclip"></i> <?= e(t('attach.attach_files')) ?>
          <input type="file" multiple hidden data-comment-attach>
        </label>
        <button class="submit" type="submit"><?= e(t('tasks.post_comment')) ?></button>
      </div>
      <div class="comment-pending-attachments"></div>
    </form>
  <?php endif; ?>
</div>

<script type="module" src="<?= e(asset_url('/assets/js/comments.js')) ?>"></script>
