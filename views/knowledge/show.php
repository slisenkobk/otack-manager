<?php
// Inputs: page, bodyHtml (already sanitized), tags, comments, versionsCount,
//         canEdit, csrfToken, success, error
echo !empty($success) ? flash_meta($success, 'success') : '';
echo !empty($error)   ? flash_meta($error,   'error')   : '';
?>

<div class="page-actions">
  <div class="page-actions__right knowledge-actions">
    <a class="btn btn--ghost" href="/knowledge/<?= e(rawurlencode((string)$page['slug'])) ?>/versions">
      <i class="fa-solid fa-clock-rotate-left"></i>
      <?= e(t('knowledge.versions')) ?>
      <?php if ($versionsCount > 0): ?><span class="badge"><?= (int)$versionsCount ?></span><?php endif; ?>
    </a>
    <?php if (!empty($canEdit)): ?>
      <a class="btn btn--secondary" href="/knowledge/<?= e(rawurlencode((string)$page['slug'])) ?>/edit">
        <i class="fa-solid fa-pen"></i> <?= e(t('knowledge.edit')) ?>
      </a>
    <?php endif; ?>
    <?php if (($user['role'] ?? '') === 'admin'): ?>
      <form method="post" action="/knowledge/<?= e(rawurlencode((string)$page['slug'])) ?>/delete" class="knowledge-inline-form"
            data-confirm="<?= e(t('knowledge.delete.confirm')) ?>"
            data-confirm-label="<?= e(t('knowledge.delete.confirm_label')) ?>">
        <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
        <button type="submit" class="btn btn--danger">
          <i class="fa-solid fa-trash"></i> <?= e(t('common.delete')) ?>
        </button>
      </form>
    <?php endif; ?>
  </div>
</div>

<article class="knowledge-article">
  <header class="knowledge-article__head">
    <h1 class="knowledge-article__title"><?= e($page['title']) ?></h1>
    <div class="knowledge-article__meta muted fz-13">
      <?php if (!empty($page['category_name'])): ?>
        <a href="/knowledge?category=<?= e(rawurlencode((string)$page['category_slug'])) ?>"
           class="knowledge-list__cat"><?= e($page['category_name']) ?></a>
        <span>·</span>
      <?php endif; ?>
      <span><?= e(t('knowledge.list.by', ['name' => (string)($page['author_name'] ?? '—')])) ?></span>
      <span>·</span>
      <span><?= e(t('knowledge.updated_at', ['when' => fmt_datetime_full($page['updated_at'])])) ?></span>
    </div>
    <?php if (!empty($tags)): ?>
      <div class="knowledge-article__tags u-mt-space-3">
        <?php foreach ($tags as $tag): ?>
          <a class="knowledge-tag" href="/knowledge?tag=<?= (int)$tag['id'] ?>"
             data-bg="<?= e($tag['color'] ?? '#8B7C68') ?>"><?= e($tag['name']) ?></a>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </header>

  <div class="knowledge-article__body prose">
    <?php if (trim($bodyHtml) === ''): ?>
      <p class="muted"><?= e(t('knowledge.empty.body')) ?></p>
    <?php else: ?>
      <?= $bodyHtml /* already sanitized by Markdown::renderRich */ ?>
    <?php endif; ?>
  </div>
</article>

<section class="knowledge-comments page-comments" data-knowledge-comments
         data-entity-id="<?= (int)$page['id'] ?>"
         data-page-slug="<?= e((string)$page['slug']) ?>">
  <h2 class="knowledge-comments__title"><?= e(t('knowledge.comments.title', ['n' => (int)($commentsTotal ?? 0)])) ?></h2>

  <form class="knowledge-comment-form" data-knowledge-comment-form>
    <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
    <textarea class="input" rows="3" name="body"
              placeholder="<?= e(t('knowledge.comments.placeholder')) ?>" data-comment-input></textarea>
    <div class="knowledge-comment-form__actions">
      <button type="submit" class="btn btn--primary"><?= e(t('knowledge.comments.submit')) ?></button>
    </div>
  </form>

  <?php if (($commentsEarlier ?? 0) > 0): ?>
    <div class="activity-load-more" data-earlier>
      <button type="button" class="btn btn--secondary"><?= e(t('comments.earlier', ['n' => (int)$commentsEarlier])) ?></button>
    </div>
  <?php endif; ?>
  <div class="knowledge-comment-list u-mt-space-5" data-comment-list>
    <?php require APP_ROOT . '/views/partials/knowledge-comment-items.php'; ?>
  </div>
</section>

<script type="module" src="<?= e(asset_url('/assets/js/knowledge.js')) ?>"></script>
