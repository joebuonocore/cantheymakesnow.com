/* /trip-planner: must-haves, ticking results to compare. (site.js runs first and gives the helpers in CTMS.kit; each part starts with CTMS.ready.) */
(function () {
    'use strict';
    var CTMS = window.CTMS;
    var kit = CTMS.kit;
    var MOST = 4; // SnowBoard::MAX_COMPARE
    var FIRST_ROWS = 10;

    CTMS.ready(function () {
        var form = document.getElementById('tripForm');
        if (!form) {
            return;
        }
        sizes(form);
        var ask = document.querySelector('.trip-ask');
        if (ask) {
            // Folded on a phone, then turned sideways or widened: open, as it is there from the start.
            var wide = window.matchMedia('(min-width: 768px)');
            var open = function () { if (wide.matches) { ask.open = true; } };
            wide.addEventListener ? wide.addEventListener('change', open) : wide.addListener(open);
        }
        var board = document.querySelector('.trip-board');
        if (document.getElementById('tripAnswer')) {
            // What people ask for, never where.
            kit.track('trip_planned', {
                must_have: ticked(form, 'input[name="has[]"]').join(',') || 'none',
                vertical: Number(form.elements.vert.value) || 0,
                results: board ? board.querySelectorAll('.trip-results > [data-rank]').length : 0
            });
        }
        if (board) {
            list(board);
        }
    });

    function ticked(root, selector) {
        return Array.prototype.filter.call(root.querySelectorAll(selector), function (box) { return box.checked; }).map(function (box) { return box.value; });
    }

    // The smallest vertical in the visitor's units: "1,000 ft" or "300 m".
    function sizes(form) {
        var show = function () {
            form.querySelectorAll('option[data-ft]').forEach(function (option) {
                option.textContent = kit.units() === 'c' ? option.getAttribute('data-m') + ' m' : Number(option.getAttribute('data-ft')).toLocaleString('en-US') + ' ft';
            });
        };
        show();
        document.addEventListener('ctms:units', show);
    }

    function list(board) {
        var rows = Array.prototype.slice.call(board.querySelectorAll('.trip-results > [data-rank]'));
        var boxes = Array.prototype.slice.call(board.querySelectorAll('.trip-pick input'));
        var bar = board.querySelector('[data-trip-bar]');
        var said = board.querySelector('[data-trip-said]');
        var top = board.querySelector('[data-trip-top]');
        var topPasses = board.querySelector('[data-trip-top-passes]');
        var dates = board.getAttribute('data-dates');
        var more = null;

        // Rows the country switch leaves on the list (site.js keeps them all where it would leave none).
        function listed() {
            return rows.filter(function (row) { return row.hasAttribute('data-cc-keep') || kit.ccShown(row.getAttribute('data-cc')); });
        }
        function slug(row) {
            var box = row.querySelector('.trip-pick input');
            return box ? box.value : '';
        }
        function compareUrl(slugs) {
            return board.getAttribute('data-compare') + '?r=' + slugs.join(',');
        }
        function passUrl(slugs) {
            return board.getAttribute('data-passes') + '?plan=' + slugs.map(function (s) { return s + dates; }).join(',');
        }

        // ---- The first ten, then "View more (32)" ----
        function shorten() {
            var all = !!(history.state && history.state.tripAll) || !!board.querySelector('.is-waiting .trip-pick input:checked');
            var shown = listed();
            var rest = all || shown.length <= FIRST_ROWS + 2 ? [] : shown.slice(FIRST_ROWS);
            rows.forEach(function (row) { row.classList.toggle('is-waiting', rest.indexOf(row) !== -1); });
            if (rest.length && !more) {
                more = kit.el('button', 'pass-best__more');
                more.type = 'button';
                more.addEventListener('click', function () {
                    var next = board.querySelector('.is-waiting a');
                    // Kept with this page's place in the browser's history, so Back finds the list as it was.
                    history.replaceState(Object.assign({}, history.state, { tripAll: true }), '');
                    shorten();
                    // On from where the list stopped, not from under sixty rows.
                    if (next) { next.focus({ preventScroll: true }); }
                });
                board.querySelector('.trip-results').insertAdjacentElement('afterend', more);
            }
            if (more) {
                more.hidden = !rest.length;
                more.textContent = 'View more (' + rest.length + ')';
            }
        }

        // ---- Ticks ----
        function sync(speak) {
            var picked = boxes.filter(function (box) { return box.checked; });
            var slugs = picked.map(function (box) { return box.value; });
            boxes.forEach(function (box) { box.disabled = !box.checked && picked.length >= MOST; });
            var n = picked.length;
            var compare = bar.querySelector('[data-trip-compare]');
            var passes = bar.querySelector('[data-trip-passes]');
            bar.hidden = !n;
            compare.hidden = n < 2;
            bar.querySelector('[data-trip-one]').hidden = n !== 1;
            bar.querySelector('[data-trip-most]').hidden = n < MOST;
            compare.href = compareUrl(slugs);
            compare.querySelector('[data-trip-count]').textContent = n;
            if (passes) {
                passes.href = n ? passUrl(slugs) : passes.href;
                passes.querySelector('[data-trip-them]').textContent = n === 1 ? 'it' : 'them';
            }
            if (speak) {
                said.textContent = !n ? 'No resorts ticked.' : n + (n === 1 ? ' resort ticked. Tick one more to compare.' : ' resorts ticked. ' + (n === MOST ? "That's the most we compare. " : '') + 'The compare button is after the list.');
            }
            // The links above and below the list follow what's on it, and what's ticked.
            var first = listed().map(slug).filter(Boolean);
            if (top && first.length > 1) {
                top.href = compareUrl(first.slice(0, MOST));
            }
            if (topPasses && first.length) {
                topPasses.href = passUrl(n ? slugs : first.slice(0, 3));
            }
        }

        function refresh() {
            // A resort the country switch has just hidden can't stay ticked unseen.
            var shown = listed();
            boxes.forEach(function (box) {
                if (box.checked && shown.indexOf(box.closest('[data-rank]')) === -1) { box.checked = false; }
            });
            shorten();
            if (bar) { sync(false); }
        }
        refresh();
        document.addEventListener('ctms:country', refresh);
        if (!bar) {
            return;
        }
        // Back: the browser ticks them again after this script has run.
        window.addEventListener('pageshow', refresh);
        board.addEventListener('change', function (event) {
            if (event.target.closest('.trip-pick')) { sync(true); }
        });
        bar.querySelector('[data-trip-clear]').addEventListener('click', function () {
            var first = boxes.filter(function (box) { return box.checked; })[0];
            boxes.forEach(function (box) { box.checked = false; });
            sync(true);
            // The button has gone: on from the first that was ticked.
            if (first) { first.focus(); }
        });
        board.addEventListener('click', function (event) {
            var link = event.target.closest('[data-trip-compare], [data-trip-top], [data-trip-passes], [data-trip-top-passes]');
            if (link) {
                var n = boxes.filter(function (box) { return box.checked; }).length;
                var pass = link.matches('[data-trip-passes], [data-trip-top-passes]');
                kit.track(pass ? 'trip_passes' : 'trip_compare', { ticked: link.matches('[data-trip-top]') ? 0 : n });
            }
        });
    }
})();
