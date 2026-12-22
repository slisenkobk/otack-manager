document.querySelectorAll('[data-auto-submit-on-change]').forEach(el => {
  el.addEventListener('change', () => {
    const form = el.closest('form');
    if (form) form.submit();
  });
});

// List view: a click anywhere on the row opens the submission, like the cards.
document.querySelectorAll('tr[data-list-row]').forEach(row => {
  row.addEventListener('click', e => {
    if (!e.target.closest('a, button')) location.href = row.dataset.href;
  });
});
