// The entrance in motion.css plays once per page: drop its switch when it is over.
const page = document.querySelector('.body-wrap.is-entering');
if (page) setTimeout(() => page.classList.remove('is-entering'), 1200);
