<?php
// Builder section shared by forms and polls: sites that may show the page in an
// iframe. $row is the stored form / poll, null for a new one.
$embedDomains = \App\Http\FrameEmbed::domains($row ?? []);
?>
<section class="builder-panel">
  <h2 class="builder-panel__title"><?= e(t('embed.title')) ?></h2>
  <p class="muted field-hint"><?= e(t('embed.hint')) ?></p>
  <div class="field">
    <label for="f-embed-domains"><?= e(t('embed.label')) ?></label>
    <textarea id="f-embed-domains" class="textarea" rows="3" data-embed-domains
              spellcheck="false" autocapitalize="off"><?= e(implode("\n", $embedDomains)) ?></textarea>
  </div>
</section>
