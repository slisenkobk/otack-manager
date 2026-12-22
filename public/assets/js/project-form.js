// Project form: the hex field, the colour picker and the swatch show one value.
const text   = document.getElementById('project-color-text');
const picker = document.getElementById('project-color-picker');
const swatch = picker?.closest('.color-swatch');

function apply(v) {
  if (!/^#[0-9a-fA-F]{6}$/.test(v)) return;
  swatch.style.background = v;
  if (text.value.toLowerCase() !== v.toLowerCase()) text.value = v;
  if (picker.value.toLowerCase() !== v.toLowerCase()) picker.value = v;
}

if (text && picker && swatch) {
  picker.addEventListener('input', () => apply(picker.value));
  text.addEventListener('input', () => apply(text.value));
}
