// Public form and quiz: turns the server-drawn page into steps. The server
// stays the judge (FormSubmissionValidator); this repeats its rules so the
// visitor learns about a mistake before sending. Loaded in <head>: `pf-js` on
// <html> hides the no-JS layout before the first paint.
(function () {
  'use strict';

  var root = document.documentElement;
  root.classList.add('pf-js');

  function calm() { return window.matchMedia('(prefers-reduced-motion: reduce)').matches; }
  function wait(ms) { return new Promise(function (r) { setTimeout(r, calm() ? 0 : ms); }); }
  function all(el, q) { return Array.prototype.slice.call(el.querySelectorAll(q)); }
  function controls(q) { return all(q, 'input,select,textarea'); }

  function value(q) {
    var list = controls(q);
    if (q.dataset.type === 'checkbox' || q.dataset.type === 'radio') {
      var on = list.filter(function (x) { return x.checked; }).map(function (x) { return x.value; });
      return q.dataset.type === 'radio' ? (on[0] || '') : on;
    }
    return list[0].value.trim();
  }
  function filled(q) { return value(q).length > 0; }
  function visible(q) {
    var box = q.closest('.pf-when');
    return !box || box.classList.contains('is-open');
  }

  function initForm(form) {
    var msg = form.dataset;
    var staged = form.hasAttribute('data-staged');
    var steps = all(form, '.pf-step');
    var questions = all(form, '.pf-q');
    var next = form.querySelector('.pf-next');
    var back = form.querySelector('[data-back]');
    var skip = form.querySelector('[data-skip]');
    var progress = form.querySelector('.pf-progress');
    var bar = form.querySelector('.pf-bar i');
    var intro = document.querySelector('.pf-intro-box');
    var i = Math.max(0, steps.findIndex(function (s) { return s.classList.contains('is-on'); }));
    var busy = false;
    var run = 0;

    function inStep(n) { return questions.filter(function (q) { return steps[n].contains(q); }); }

    // A hidden question is disabled: not checked, not sent, its value kept.
    function conditions() {
      all(form, '.pf-when').forEach(function (box) {
        var target = questions.find(function (q) { return q.dataset.k === box.dataset.when; });
        var on = !target || [].concat(value(target)).indexOf(box.dataset.option) !== -1;
        box.classList.toggle('is-open', on);
        box.inert = !on;
        controls(box).forEach(function (x) { x.disabled = !on; });
      });
    }

    // The bar also grows inside a step, as answers come in.
    function fill(full) {
      if (!bar) return;
      var f = inStep(i).filter(visible);
      var share = f.length ? f.filter(filled).length / f.length * 0.4 : 0;
      bar.style.width = (full ? 100 : Math.max(5, (i + share) / steps.length * 100)) + '%';
    }

    function show(q, text) {
      var err = q.querySelector('.pf-err span');
      var box = q.querySelector('.pf-errbox');
      q.classList.toggle('pf-bad', !!text);
      controls(q).forEach(function (x) {
        if (text) x.setAttribute('aria-invalid', 'true');
        else x.removeAttribute('aria-invalid');
      });
      box.classList.toggle('is-open', !!text);
      if (text) err.textContent = text;
      else setTimeout(function () { if (!box.classList.contains('is-open')) err.textContent = ''; }, calm() ? 0 : 300);
    }

    function problem(q) {
      var v = value(q);
      var type = q.dataset.type;
      if (!v.length && q.hasAttribute('data-req')) {
        if (type === 'checkbox') return msg.msgChoices;
        if (type === 'radio' || type === 'select') return msg.msgChoice;
        return type === 'email' ? msg.msgEmailRequired : msg.msgRequired;
      }
      if (v.length && type === 'email' && !/^\S+@\S+\.\S+$/.test(v)) return msg.msgEmailInvalid;
      return '';
    }

    function shake(q) {
      if (calm()) return;
      q.animate({ transform: ['none', 'translateX(-7px)', 'translateX(6px)', 'translateX(-3px)', 'none'] },
        { duration: 340, easing: 'ease-out' });
    }

    function check() {
      var list = inStep(i).filter(visible);
      var texts = list.map(problem);
      // A required step with nothing required still wants one answer.
      if (staged && steps[i].hasAttribute('data-must') && list.length
          && !list.some(filled) && !texts.some(Boolean)) texts[0] = msg.msgStep;
      var first = null;
      inStep(i).forEach(function (q) {
        var text = texts[list.indexOf(q)] || '';
        show(q, text);
        if (text) { shake(q); first = first || q; }
      });
      if (first) controls(first)[0].focus();
      return !first;
    }

    function toggle(btn, on) {
      btn.classList.toggle('is-off', !on);
      btn.inert = !on;
    }

    // Frame, bar and buttons stay; only what they say changes.
    function draw(dir) {
      var last = i === steps.length - 1;
      var width = next.offsetWidth;
      steps.forEach(function (s, n) {
        s.classList.toggle('is-on', n === i);
        s.inert = false;
        if (n === i && dir) s.dataset.dir = dir;
        else delete s.dataset.dir;
      });
      if (!staged) return;
      if (intro) intro.classList.toggle('is-open', i === 0);
      var count = msg.count.replace(':n', i + 1).replace(':total', steps.length);
      form.querySelector('.pf-count').textContent = count;
      bar.parentNode.setAttribute('aria-valuenow', i + 1);
      bar.parentNode.setAttribute('aria-valuetext', count);
      toggle(back, i > 0);
      toggle(skip, !steps[i].hasAttribute('data-must'));
      next.querySelector('span').textContent = last ? msg.submit : msg.next;
      next.classList.toggle('is-last', last);
      if (dir && !calm() && getComputedStyle(next).flexGrow === '0' && next.offsetWidth !== width) {
        next.animate({ width: [width + 'px', next.offsetWidth + 'px'] },
          { duration: 420, easing: 'cubic-bezier(.3,1.3,.5,1)' });
      }
      if (dir) fill();
      else requestAnimationFrame(function () { fill(); });
    }

    function leave(dir) {
      if (!calm()) {
        steps[i].animate({ opacity: [1, 0], transform: ['none', 'translateX(' + (-dir * 28) + 'px)'] },
          { duration: 130, easing: 'ease-in', fill: 'forwards' });
      }
      return wait(130);
    }

    function still() { steps[i].getAnimations().forEach(function (a) { a.cancel(); }); }

    async function go(to, dir) {
      busy = true;
      var me = ++run;
      steps[i].inert = true;
      await leave(dir);
      if (me !== run) return;
      still();
      i = to;
      draw(dir);
      busy = false;
      window.scrollTo(0, 0);
      steps[i].querySelector('h2').focus({ preventScroll: true });
    }

    async function send() {
      busy = true;
      var me = ++run;
      steps[i].inert = true;
      if (staged) {
        fill(true);
        await wait(380);
        if (me !== run) return;
      }
      await leave(1);
      // A field may be called "submit", so not form.submit().
      if (me === run) HTMLFormElement.prototype.submit.call(form);
    }

    function forward() {
      if (i < steps.length - 1) go(i + 1, 1);
      else send();
    }

    form.addEventListener('submit', function (e) {
      e.preventDefault();
      if (!busy && check()) forward();
    });

    // The second click of a double click must not take the next step too.
    form.addEventListener('click', function (e) {
      var btn = e.target.closest('.pf-go .pf-btn');
      if (!btn) return;
      if (busy || e.detail > 1) { e.preventDefault(); return; }
      if (btn === back) go(i - 1, -1);
      if (btn === skip) {
        inStep(i).forEach(function (q) {
          controls(q).forEach(function (x) {
            if (x.type === 'radio' || x.type === 'checkbox') x.checked = false;
            else x.value = '';
          });
          show(q, '');
        });
        conditions();
        forward();
      }
    });

    form.addEventListener('keydown', function (e) {
      if (e.key === 'Enter' && e.repeat && e.target.tagName !== 'TEXTAREA') e.preventDefault();
    });

    form.addEventListener('input', function (e) {
      conditions();
      fill();
      var changed = e.target.closest('.pf-q');
      inStep(i).forEach(function (q) {
        if (!q.classList.contains('pf-bad')) return;
        // "Answer at least one" goes away with any answer on the step.
        if (q.querySelector('.pf-err span').textContent === msg.msgStep) {
          if (inStep(i).some(filled)) show(q, '');
        } else if (q === changed) {
          show(q, problem(q));
        }
      });
    });

    // Back from history: the page comes out of the cache as it was left.
    window.addEventListener('pageshow', function (e) {
      if (e.persisted) {
        run++;
        busy = false;
        still();
        steps[i].inert = false;
      }
      // Also covers values the browser restores after a plain "back".
      conditions();
      if (!busy) fill();
    });

    if (progress) progress.hidden = false;
    if (back) back.hidden = false;
    if (skip) skip.hidden = false;
    conditions();
    draw(0);
    form.classList.add('is-ready');

    var bad = steps[i].querySelector('.pf-bad');
    if (bad && visible(bad)) controls(bad)[0].focus();
  }

  async function copy(btn) {
    var code = btn.querySelector('strong');
    var ok = true;
    try {
      await navigator.clipboard.writeText(code.textContent);
    } catch (_) {
      var range = document.createRange();
      range.selectNodeContents(code);
      window.getSelection().removeAllRanges();
      window.getSelection().addRange(range);
      ok = false;
      try { ok = document.execCommand('copy'); } catch (__) {}
    }
    btn.classList.toggle('is-done', ok);
    btn.classList.toggle('is-selected', !ok);
    btn.querySelector('.pf-btn span').textContent = ok ? btn.dataset.copied : btn.dataset.selected;
  }

  document.addEventListener('DOMContentLoaded', function () {
    var form = document.querySelector('form.pf-form');
    if (form) {
      // A broken script must leave the plain page, not a hidden form.
      try { initForm(form); } catch (e) { root.classList.remove('pf-js'); throw e; }
      return;
    }
    var heading = document.querySelector('.pf-page[data-done] h2');
    if (heading) heading.focus({ preventScroll: true });
    var btn = document.querySelector('[data-copy]');
    if (btn) btn.addEventListener('click', function () { copy(btn); });
  });
})();
