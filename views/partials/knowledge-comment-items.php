<?php
// Wiki comment rows of one portion: the page and "show earlier" share it.
// Inputs: $comments (oldest first), $user.
?>
<?php foreach ($comments as $c): ?>
  <?php
    $authorAvatar = $c['author_avatar'] ?? null;
    $authorName   = $c['author_name'] ?? '—';
    $isMine       = (int)$c['user_id'] === (int)$user['id'];
    $canDelete    = $isMine || ($user['role'] ?? '') === 'admin';
  ?>
  <div class="knowledge-comment" id="comment-<?= (int)$c['id'] ?>" data-comment-id="<?= (int)$c['id'] ?>" data-at="<?= e($c['created_at']) ?>">
    <div class="knowledge-comment__head">
      <?= user_avatar_html((int)$c['user_id'], $authorName, $authorAvatar, 'sm') ?>
      <strong><?= e($authorName) ?></strong>
      <span class="muted fz-12"><?= e(fmt_datetime_full($c['created_at'])) ?></span>
      <?php if ($canDelete): ?>
        <button type="button" class="btn btn--ghost btn--sm ml-auto" data-action="delete-comment"
                data-confirm="<?= e(t('knowledge.comments.delete_confirm')) ?>"
                data-confirm-label="<?= e(t('common.delete')) ?>">
          <i class="fa-solid fa-trash"></i>
        </button>
      <?php endif; ?>
    </div>
    <div class="knowledge-comment__body"><?= \App\Service\Markdown::render((string)$c['body']) ?></div>
  </div>
<?php endforeach; ?>
