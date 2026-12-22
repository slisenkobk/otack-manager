<?php
// Comment groups of one portion: the first render and "show earlier" share it.
// Inputs: $comments (oldest first), $commentAttachments, $canPost, $currentUserId, $isAdmin.
use App\Service\Markdown;

// Group comments into a single-level tree: roots + replies keyed by parent id.
$roots   = [];
$replies = [];
foreach ($comments as $c) {
    $pid = (int)($c['parent_id'] ?? 0);
    if ($pid) { $replies[$pid][] = $c; } else { $roots[] = $c; }
}

$renderComment = function (array $c, bool $isReply = false) use ($commentAttachments, $canPost, $currentUserId, $isAdmin) {
    $atts = $commentAttachments[(int)$c['id']] ?? [];
    $canDelete = $isAdmin || ((int)($c['user_id'] ?? 0) === (int)($currentUserId ?? 0));
    ?>
    <article class="comment<?= $isReply ? ' comment--reply' : '' ?>" id="comment-<?= (int)$c['id'] ?>" data-comment-id="<?= (int)$c['id'] ?>" data-at="<?= e($c['created_at']) ?>">
      <?= user_avatar_html((int)$c['user_id'], $c['author_name'], $c['author_avatar'] ?? null, 'sm', ['extra_class' => 'comment__avatar']) ?>
      <div class="comment__main">
        <div class="comment-meta">
          <span class="comment-meta__name"><?= e($c['author_name']) ?></span>
          <?php if ($canPost): ?>
            <button type="button" class="comment-reply-btn" data-action="reply">
              <i class="fa-solid fa-reply"></i> <?= e(t('common.reply')) ?>
            </button>
          <?php endif; ?>
          <?php if ($canDelete): ?>
            <button type="button" class="comment-reply-btn comment-delete-btn" data-action="delete-comment" title="<?= e(t('common.delete')) ?>">
              <i class="fa-solid fa-trash"></i>
            </button>
          <?php endif; ?>
          <span class="comment-meta__time" data-iso="<?= e($c['created_at']) ?>"><?= fmt_datetime($c['created_at']) ?></span>
        </div>
        <div class="comment-body"><?= \App\Service\LinkPreview::enhance(Markdown::render($c['body'])) ?></div>
        <?php if ($atts): ?>
          <div class="comment-attachments">
            <?php foreach ($atts as $a): ?>
              <a class="comment-attachment" href="/<?= e($a['filename']) ?>" target="_blank" rel="noopener" title="<?= e($a['original_name']) ?>">
                <i class="fa-solid fa-<?= $a['is_image'] ? 'image' : 'paperclip' ?>"></i>
                <span><?= e($a['original_name']) ?></span>
              </a>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </div>
    </article>
    <?php
};
?>
<?php foreach ($roots as $root): ?>
  <div class="comment-group" data-root-id="<?= (int)$root['id'] ?>">
    <?php $renderComment($root, false); ?>
    <?php $childList = $replies[(int)$root['id']] ?? []; ?>
    <div class="comment-replies"<?= $childList ? '' : ' hidden' ?>>
      <?php foreach ($childList as $r): $renderComment($r, true); endforeach; ?>
    </div>
  </div>
<?php endforeach; ?>
