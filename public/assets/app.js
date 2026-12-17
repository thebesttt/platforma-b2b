// Drobne udogodnienia bez bibliotek. Strona działa także bez JavaScriptu.
(function () {
  'use strict';

  // Jedno wysłanie formularza naraz: drugie kliknięcie albo Enter w ciągu SENT_MS nie wyśle go ponownie.
  // Po pobraniu pliku strona się nie przeładowuje, dlatego blokada mija sama. Wyjątek: <form data-repeat>.
  var SENT_MS = 8000;

  // Potwierdzenie przed operacjami nieodwracalnymi: <form data-confirm="…"> albo przycisk z data-confirm.
  document.addEventListener('submit', function (e) {
    var form = e.target;
    if (e.defaultPrevented) return;
    var sub = e.submitter || null;
    var msg = (sub && sub.getAttribute('data-confirm')) || form.getAttribute('data-confirm');
    if (msg && !window.confirm(msg)) {
      e.preventDefault();
      return;
    }
    if ((form.getAttribute('method') || 'get').toLowerCase() === 'post' && !form.hasAttribute('data-repeat')) {
      var last = +(form.getAttribute('data-sent-at') || 0);
      if (last && Date.now() - last < SENT_MS) {
        e.preventDefault();
        return;
      }
      form.setAttribute('data-sent-at', String(Date.now()));
      form.setAttribute('aria-busy', 'true');
      window.setTimeout(function () { form.removeAttribute('aria-busy'); }, SENT_MS);
    }
    // Informacja o dłuższej operacji (AI, rejestry) na klikniętym przycisku.
    var btn = sub && sub.hasAttribute('data-busy') ? sub : null;
    if (!btn && !sub) {
      var all = form.querySelectorAll('button[type=submit]');
      if (all.length === 1 && all[0].hasAttribute('data-busy')) btn = all[0];
    }
    if (btn) {
      // Przeglądarka nie wysyła nazwy i wartości wyłączonego przycisku, więc przenosimy je do ukrytego pola.
      if (btn.name) {
        var keep = document.createElement('input');
        keep.type = 'hidden';
        keep.name = btn.name;
        keep.value = btn.value;
        keep.setAttribute('data-keep', '');
        form.appendChild(keep);
      }
      btn.setAttribute('data-label', btn.textContent);
      btn.disabled = true;
      btn.textContent = btn.getAttribute('data-busy');
    }
  });

  // Powrót przyciskiem „Wstecz” pokazuje stronę z pamięci przeglądarki: zdejmujemy blokady, żeby formularz znów działał.
  window.addEventListener('pageshow', function (e) {
    if (!e.persisted) return;
    document.querySelectorAll('form[data-sent-at]').forEach(function (f) {
      f.removeAttribute('data-sent-at');
      f.removeAttribute('aria-busy');
    });
    document.querySelectorAll('input[data-keep]').forEach(function (i) { i.parentNode.removeChild(i); });
    document.querySelectorAll('button[data-label]').forEach(function (b) {
      b.disabled = false;
      b.textContent = b.getAttribute('data-label');
      b.removeAttribute('data-label');
    });
  });

  // Dłuższa praca podzielona na kroki (AI pisze dokument sekcja po sekcji): formularz wysyła się sam po załadowaniu strony.
  // Link „Zatrzymaj” obok prowadzi na tę samą stronę bez kolejki, więc przerwanie nie wymaga skryptu.
  var auto = document.querySelector('form[data-auto-submit]');
  if (auto) {
    window.setTimeout(function () {
      if (typeof auto.requestSubmit === 'function') auto.requestSubmit(); else auto.submit();
    }, 600);
  }

  // Przycisk „Potwierdź” aktywny dopiero po zaznaczeniu oświadczenia o ryzyku.
  document.querySelectorAll('[data-ack-for]').forEach(function (box) {
    var target = document.getElementById(box.getAttribute('data-ack-for'));
    if (!target) return;
    var sync = function () { target.disabled = !box.checked; };
    box.addEventListener('change', sync);
    sync();
  });

  // Wybór rodzaju wiadomości przeładowuje szkic (formularz GET).
  document.querySelectorAll('[data-autosubmit]').forEach(function (el) {
    el.addEventListener('change', function () { el.form.submit(); });
  });

  // Drukowanie (inline onclick blokuje polityka CSP).
  document.querySelectorAll('[data-print]').forEach(function (b) {
    b.addEventListener('click', function () { window.print(); });
  });

  // Licznik zdań bez źródła w edytorze sekcji oferty.
  document.querySelectorAll('textarea[data-markers]').forEach(function (ta) {
    var out = document.getElementById(ta.getAttribute('data-markers'));
    if (!out) return;
    var count = function () {
      var n = (ta.value.match(/⟦sprawdź⟧/g) || []).length;
      out.textContent = n === 0 ? 'Każde zdanie ma źródło' : n + (n === 1 ? ' zdanie' : (n % 10 >= 2 && n % 10 <= 4 && (n % 100 < 12 || n % 100 > 14) ? ' zdania' : ' zdań')) + ' bez źródła';
      out.className = 'chip ' + (n === 0 ? 'low' : 'high');
    };
    ta.addEventListener('input', count);
    count();
  });

  // Audyt treści: wykonuje kolejne kroki, aż audyt się skończy, i pokazuje postęp. Bez JavaScript działa przycisk „Dokończ audyt teraz”.
  var run = document.querySelector('[data-audit-run]');
  if (run && window.fetch) {
    var fallback = run.querySelector('[data-audit-fallback]');
    var errorBox = run.querySelector('[data-audit-error]');
    var words = { pending: 'czeka', done: 'gotowe', failed: 'bez pomiaru', running: 'w toku' };
    var paint = function (steps) {
      var marked = false;
      steps.forEach(function (s) {
        var li = run.querySelector('[data-step="' + s.key + '"]');
        if (!li) return;
        var state = s.state;
        if (state === 'pending' && !marked) { state = 'running'; marked = true; }
        li.className = state;
        li.querySelector('.ca-step-state').textContent = words[state] || state;
      });
    };
    var current = [].map.call(run.querySelectorAll('[data-step]'), function (li) { return { key: li.getAttribute('data-step'), state: li.className }; });
    paint(current);
    if (fallback) fallback.hidden = true;
    var tries = 0;
    var next = function () {
      fetch(run.getAttribute('data-audit-run'), {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-CSRF-Token': run.getAttribute('data-csrf') },
        body: '_csrf=' + encodeURIComponent(run.getAttribute('data-csrf'))
      }).then(function (r) { return r.json(); }).then(function (j) {
        tries = 0;
        if (j.steps) paint(j.steps);
        if (j.done) { window.location.reload(); return; }
        // Krok wykonuje teraz inna karta albo zadanie w tle: pytamy ponownie za chwilę.
        if (j.busy) { window.setTimeout(next, 3000); return; }
        next();
      }).catch(function () {
        if (++tries <= 2) { window.setTimeout(next, 2000); return; }
        if (errorBox) { errorBox.hidden = false; errorBox.textContent = 'Połączenie z serwerem zostało przerwane. Audyt nie przepadł: kliknij przycisk, żeby go dokończyć.'; }
        if (fallback) fallback.hidden = false;
      });
    };
    next();
  }

  // Audyt treści wielu stron: kolejka audytów z listy wykonuje się po kolei, krok po kroku.
  var queueBox = document.querySelector('[data-audit-queue]');
  if (queueBox && window.fetch) {
    var ids = [];
    try { ids = JSON.parse(queueBox.getAttribute('data-audit-queue')) || []; } catch (e) { ids = []; }
    var note = queueBox.querySelector('[data-audit-queue-state]');
    var token = queueBox.getAttribute('data-csrf');
    var at = 0;
    var fails = 0;
    var stepQueue = function () {
      if (at >= ids.length) { window.location.reload(); return; }
      if (note) note.textContent = 'Sprawdzam stronę ' + (at + 1) + ' z ' + ids.length + '. Zostaw tę kartę otwartą.';
      fetch('/audyt/tresc/audyt/' + ids[at] + '/krok', {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-CSRF-Token': token },
        body: '_csrf=' + encodeURIComponent(token)
      }).then(function (r) { return r.json(); }).then(function (j) {
        fails = 0;
        if (j.done) at++;
        if (j.busy) { window.setTimeout(stepQueue, 3000); return; }
        stepQueue();
      }).catch(function () {
        if (++fails <= 2) { window.setTimeout(stepQueue, 2000); return; }
        if (note) note.textContent = 'Połączenie z serwerem zostało przerwane. Odśwież stronę, żeby wznowić kolejkę.';
      });
    };
    stepQueue();
  }

  // Kolejka pracy w tle (np. dane z rejestrów dla listy firm): kolejne kroki, aż serwer odpowie, że nic nie zostało.
  var workBox = document.querySelector('[data-work-queue]');
  if (workBox && window.fetch) {
    var workUrl = workBox.getAttribute('data-work-queue');
    var workToken = workBox.getAttribute('data-csrf');
    var workNote = workBox.querySelector('[data-work-queue-state]');
    var workFails = 0;
    var workStep = function () {
      fetch(workUrl, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-CSRF-Token': workToken },
        body: '_csrf=' + encodeURIComponent(workToken)
      }).then(function (r) { return r.json(); }).then(function (j) {
        workFails = 0;
        if (!j.left) {
          // Komunikat po ostatniej akcji (np. o odrzuconych wierszach) zniknąłby przy odświeżeniu, więc wtedy zostawiamy link.
          if (!document.querySelector('.flash') || !workNote) { window.location.reload(); return; }
          workNote.textContent = 'Dane z rejestrów są dopisane. ';
          var again = document.createElement('a');
          again.href = window.location.pathname + window.location.search;
          again.textContent = 'Odśwież listę';
          workNote.appendChild(again);
          workBox.removeAttribute('data-work-queue');
          return;
        }
        if (!j.done) {
          if (workNote) workNote.textContent = 'Rejestr teraz nie odpowiada. Pozostałe firmy (' + j.left + ') uzupełni zadanie dzienne.';
          return;
        }
        if (workNote) workNote.textContent = 'Dopisuję dane z rejestrów: zostało ' + j.left + '. Zostaw tę kartę otwartą.';
        workStep();
      }).catch(function () {
        if (++workFails <= 2) { window.setTimeout(workStep, 2000); return; }
        if (workNote) workNote.textContent = 'Połączenie z serwerem zostało przerwane. Odśwież stronę, żeby wznowić.';
      });
    };
    workStep();
  }

  // Numery i słowa do przeklejenia w zewnętrznych rejestrach: kliknięcie kopiuje. Bez schowka zostaje zaznaczenie tekstu.
  document.addEventListener('click', function (e) {
    var el = e.target && e.target.closest ? e.target.closest('code.copy') : null;
    if (!el || !navigator.clipboard || !navigator.clipboard.writeText) return;
    navigator.clipboard.writeText(el.textContent.trim()).then(function () {
      el.classList.add('copied');
      el.setAttribute('title', 'Skopiowano');
      window.setTimeout(function () { el.classList.remove('copied'); }, 1200);
    }).catch(function () {});
  });

  // Wykres liniowy: wartość punktu pod kursorem, pod palcem i pod strzałkami z klawiatury. Te same liczby są w tabeli pod wykresem.
  document.querySelectorAll('[data-chart]').forEach(function (chart) {
    var plot = chart.querySelector('.chart-plot');
    var hits = [].slice.call(chart.querySelectorAll('.chart-hit'));
    var tip = chart.querySelector('.chart-tip');
    var cross = chart.querySelector('.chart-cross');
    var dot = chart.querySelector('.chart-dot');
    if (!plot || !hits.length || !tip) return;
    var current = -1;
    var show = function (i) {
      var h = hits[i];
      if (!h) return;
      current = i;
      var x = parseFloat(h.getAttribute('data-x')), y = parseFloat(h.getAttribute('data-y'));
      tip.textContent = h.getAttribute('data-tip');
      tip.hidden = false; cross.hidden = false; dot.hidden = false;
      cross.style.left = x + '%';
      dot.style.left = x + '%'; dot.style.top = y + '%';
      var w = plot.clientWidth, half = tip.offsetWidth / 2, px = w * x / 100;
      tip.style.left = Math.max(half, Math.min(w - half, px)) + 'px';
      tip.style.top = y + '%';
    };
    var hide = function () { current = -1; tip.hidden = true; cross.hidden = true; dot.hidden = true; };
    hits.forEach(function (h, i) {
      h.addEventListener('pointerenter', function () { show(i); });
      h.addEventListener('pointerdown', function () { show(i); });
    });
    plot.addEventListener('pointerleave', hide);
    plot.addEventListener('blur', hide);
    plot.addEventListener('keydown', function (e) {
      if (e.key !== 'ArrowLeft' && e.key !== 'ArrowRight') return;
      e.preventDefault();
      var next = current < 0 ? hits.length - 1 : current + (e.key === 'ArrowRight' ? 1 : -1);
      show(Math.max(0, Math.min(hits.length - 1, next)));
    });
  });
})();
