/* Did you go? One tap on a resort's page, kept as a resort, a day and an answer (site.js runs first and gives the helpers in
   CTMS.kit). partials/did-you-go.htm picks the day to ask about before the page is drawn. */
(function () {
    'use strict';
    var CTMS = window.CTMS;
    var kit = CTMS.kit;
    var KEEP_DAYS = 7;

    // This browser has answered: {'2027-01-09': ['camelback']}. Never the answer, and only for a week.
    function remembered() {
        var oldest = new Date(Date.now() - KEEP_DAYS * 864e5).toISOString().slice(0, 10);
        var kept = kit.store.get('ctms.went', {}) || {};
        var out = {};
        Object.keys(kept).forEach(function (date) {
            if (date >= oldest) { out[date] = kept[date]; }
        });
        return out;
    }
    function forget() {
        try {
            var went = remembered();
            if (localStorage.getItem('ctms.went') !== null) {
                Object.keys(went).length ? localStorage.setItem('ctms.went', JSON.stringify(went)) : localStorage.removeItem('ctms.went');
            }
        } catch (e) {}
    }
    function remember(date, slug) {
        var went = remembered();
        went[date] = [].concat(went[date] || [], slug);
        kit.store.set('ctms.went', went);
    }

    function answer(box, button) {
        var ask = box.querySelector('[data-went-ask]');
        var question = box.querySelector('[data-went-question]');
        var buttons = [].slice.call(ask.querySelectorAll('button'));
        if (ask.hasAttribute('data-sent')) {
            return;
        }
        var date = ask.getAttribute('data-date');
        var slug = box.getAttribute('data-slug');
        // The buttons stay where they are, so nothing moves and the keyboard keeps its place.
        function busy(on) {
            ask.toggleAttribute('data-sent', on);
            buttons.forEach(function (b) { on ? b.setAttribute('aria-disabled', 'true') : b.removeAttribute('aria-disabled'); });
            button.setAttribute('aria-pressed', on ? 'true' : 'false');
        }
        busy(true);
        fetch('/data/went.json', {
            method: 'POST',
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            body: new URLSearchParams({ resort: slug, date: date, answer: button.getAttribute('data-answer') })
        }).then(function (r) {
            return r.json().then(function (data) { return r.ok ? data : Promise.reject(r.status); });
        }).then(function (data) {
            remember(date, slug);
            // What everyone said about that day: in its own line where the page has one, or here.
            var line = box.querySelector('[data-went-said="' + date + '"]');
            if (line && data.said) { line.textContent = data.said; }
            question.textContent = 'Thanks. ' + (data.said && !line ? data.said : 'You said ' + button.textContent + '.');
        }).catch(function (status) {
            busy(false);
            question.textContent = status === 429 ? 'That’s a lot of answers from one connection. Please try again tomorrow.'
                : status === 422 ? 'We can’t take an answer for that day any more.' : 'We couldn’t save that. Please try again.';
        });
    }

    CTMS.ready(function () {
        forget();
        document.addEventListener('click', function (event) {
            var button = event.target.closest('[data-went-ask] button');
            if (button) {
                answer(button.closest('[data-went]'), button);
            }
        });
        // A tab left open past midnight, or a page come back to, or a new result on it: "today" may be yesterday by now.
        function again() {
            var box = document.querySelector('[data-went]');
            var ask = box && box.querySelector('[data-went-ask]');
            if (ask && window.ctmsWent && !ask.hasAttribute('data-sent')) {
                window.ctmsWent(box);
            }
        }
        window.addEventListener('pageshow', function (event) { if (event.persisted) { again(); } });
        document.addEventListener('visibilitychange', function () {
            var ask = document.querySelector('[data-went-ask]');
            if (!document.hidden && ask && !ask.hidden) { again(); }
        });
        document.addEventListener('ctms:result', again);
    });
})();
