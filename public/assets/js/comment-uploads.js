// Files of a posted comment: upload them, and keep the ones that did not make it
// listed under the comment with a retry button.
import { api } from './ui.js';
import { logSilent, t, withButtonBusy } from './utils.js';

export async function uploadAttachments(commentId, files) {
  const uploaded = [];
  const failed = [];
  for (const file of files) {
    try {
      const fd = new FormData();
      fd.append('entity_type', 'comment');
      fd.append('entity_id', String(commentId));
      fd.append('file', file);
      const res = await api('/api/attachments', { method: 'POST', body: fd });
      if (res.attachment) uploaded.push(res.attachment);
    } catch (e) {
      logSilent(e, 'comments.upload'); // api() already toasted the reason
      failed.push(file);
    }
  }
  return { uploaded, failed };
}

/**
 * Show `files` as not uploaded under `article`. `onUploaded(attachment)` renders
 * each one that a retry gets through.
 */
export function showFailedUploads(article, commentId, files, onUploaded) {
  const box = document.createElement('div');
  box.className = 'comment-failed';
  const label = document.createElement('span');
  label.textContent = t('js.comments.failed_label');
  const names = document.createElement('span');
  names.className = 'comment-failed__names';
  const retry = document.createElement('button');
  retry.type = 'button';
  retry.className = 'btn btn--secondary btn--sm';
  retry.textContent = t('js.comments.retry');
  box.append(label, names, retry);
  article.querySelector('.comment__main').appendChild(box);

  let left = files;
  const render = () => { names.textContent = left.map(f => f.name).join(', '); };
  render();

  retry.addEventListener('click', () => withButtonBusy(retry, async () => {
    const { uploaded, failed } = await uploadAttachments(commentId, left);
    uploaded.forEach(onUploaded);
    left = failed;
    if (left.length) render(); else box.remove();
  }));
}
