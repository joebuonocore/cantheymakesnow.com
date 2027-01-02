/* The list pages: nearest first, on your passes. (site.js runs first and gives the helpers in CTMS.kit; each part starts with CTMS.ready.) */
(function () {
    'use strict';
    var CTMS = window.CTMS;
    var kit = CTMS.kit;
    var el = kit.el;

    // How many resorts the nearest list shows, and how many of each answer that isn't a yes.
    var MOST = 40;
    var MOST_OTHERS = 10;
    // Farther than this (miles), the visitor is in another part of the world than the page.
    var FAR = 1000;

    function slugOf(row) {
        var link = row.querySelector('a[href*="/resorts/"]');
        return link ? link.getAttribute('href').split('/').pop() : '';
    }

    // The bar above a "which resorts" list (partials/near-bar.htm). The server's list stays as it is, for search
    // engines and for going back to; the nearest one is made of copies of its rows.
    function initLists() {
        var bar = document.querySelector('[data-near-bar]');
        var out = document.querySelector('[data-near-list]');
        var page = bar && bar.closest('.resort-list');
        if (!page || !out) {
            return;
        }
        var topic = bar.getAttribute('data-near-bar');
        var groups = Array.prototype.slice.call(page.querySelectorAll('.resort-list__group'));
        var form = bar.querySelector('.near-bar__place');
        var mine = bar.querySelector('[data-list-mine]');
        var say = bar.querySelector('.near-bar__say');
        var error = bar.querySelector('.near-bar__error');

        // For this visit only (this tab): {near: true, mine: true}.
        var choice = { near: false, mine: false };
        try {
            var kept = JSON.parse(sessionStorage.getItem('ctms.list')) || {};
            choice = { near: kept.near === true, mine: kept.mine === true };
        } catch (e) {}
        function keep() {
            try { sessionStorage.setItem('ctms.list', JSON.stringify(choice)); } catch (e) {}
        }

        function onMine(row) {
            var on = (row.getAttribute('data-on') || '').split(' ');
            return kit.myPasses().some(function (id) { return on.indexOf(id) !== -1; });
        }
        function filtering() {
            return choice.mine && kit.myPasses().length > 0;
        }
        function passWord() {
            return kit.myPasses().length > 1 ? 'your passes' : 'your pass';
        }

        // ---- The list as the server wrote it, with only the visitor's passes ----
        function filterPlaces() {
            var only = filtering();
            var left = 0;
            groups.forEach(function (group) {
                var count = group.querySelector('.section-title span');
                if (!group.hasAttribute('data-count')) {
                    group.setAttribute('data-count', count.textContent);
                }
                var rows = group.querySelectorAll('[data-at]');
                var n = 0;
                Array.prototype.forEach.call(rows, function (row) {
                    row.hidden = only && !onMine(row);
                    n += row.hidden ? 0 : 1;
                });
                group.hidden = !n;
                count.textContent = only ? n + ' on ' + passWord() : group.getAttribute('data-count');
                left += n;
                var chip = page.querySelector('.resort-list__jump a[href="#' + group.id + '"]');
                if (chip) {
                    chip.hidden = !n;
                }
            });
            page.querySelectorAll('.resort-list__jumps > div').forEach(function (row) {
                row.hidden = !row.querySelector('a:not([hidden])');
            });
            page.querySelectorAll('.resort-list__first').forEach(function (card) {
                var days = card.querySelectorAll('li');
                Array.prototype.forEach.call(days, function (li) { li.hidden = only && !onMine(li); });
                card.hidden = !card.querySelector('li:not([hidden])');
                var more = card.querySelector('.snow-board__meta');
                if (more) {
                    more.hidden = only;
                }
            });
            return left;
        }

        // ---- Nearest first ----
        // The rows by what they answer: the yes rows of every group together (a resort in two of them once), then the rest.
        function parts() {
            var list = [];
            var byName = {};
            function part(name, title, group) {
                if (!byName[name]) {
                    byName[name] = { name: name, title: title, rows: {} };
                    list.push(byName[name]);
                }
                // (Its columns: the last group's, whose rows also win where a resort is in two.)
                byName[name].group = group;
                return byName[name];
            }
            groups.forEach(function (group) {
                var name = group.getAttribute('data-part');
                var heading = group.querySelector('.section-title').firstChild;
                Array.prototype.forEach.call(group.querySelectorAll('[data-at]'), function (row) {
                    var off = row.hasAttribute('data-off');
                    var slug = slugOf(row);
                    if (!filtering() || onMine(row)) {
                        part(off ? 'off' : name, off ? 'Not open today, or not confirmed' : heading.textContent.trim(), group).rows[slug] = { row: row, slug: slug, group: group };
                    }
                });
            });
            // The yes answers lead, whatever comes first on the page.
            return list.sort(function (a, b) { return (b.name === 'yes') - (a.name === 'yes'); });
        }
        function measure(part, drive) {
            return Object.keys(part.rows).map(function (slug) {
                var item = part.rows[slug];
                var at = item.row.getAttribute('data-at').split(',');
                item.name = item.row.querySelector('a').textContent;
                item.far = kit.resortDistance({ slug: slug, lat: Number(at[0]), lon: Number(at[1]) }, drive);
                return item;
            }).sort(function (a, b) { return a.far.sort - b.far.sort || a.name.localeCompare(b.name); });
        }
        // A copy of a row with the state (where its group said it) and the distance after the name.
        function copy(item, model) {
            var row = item.row.cloneNode(true);
            row.hidden = false;
            var name = row.querySelector('a');
            var state = row.querySelector('.top-list__state');
            if (!state || !name.parentNode.contains(state)) {
                state = el('span', 'top-list__state', item.group.getAttribute('data-st'));
                name.insertAdjacentElement('afterend', state);
                state.insertAdjacentText('beforebegin', ' ');
            }
            state.classList.add('near-list__where');
            // ("PA · 1 h 50 min drive" can break after the dot, never inside the time.)
            state.textContent = state.textContent.replace(/ /g, '\u00a0') + '\u00a0· ' + kit.distanceLabel(item.far).replace('\u00a0drive', ' drive');
            // Most snowmaking: the two tables have the same two columns the other way round.
            if (item.group !== model && item.group.querySelector('.resort-list__table--guns') && row.cells.length === 3) {
                row.insertBefore(row.cells[2], row.cells[1]);
            }
            return row;
        }
        function card(part, rows, most, title, what) {
            var box = el('section', 'list-card');
            var head = el('h2', 'section-title', title + ' ');
            head.id = 'near-' + part.name;
            box.setAttribute('aria-labelledby', head.id);
            head.appendChild(el('span', '', (rows.length > most ? most + ' closest of ' + rows.length : rows.length + (rows.length === 1 ? ' resort' : ' resorts')) + (what ? ' ' + what : '')));
            box.appendChild(head);
            var shown = rows.slice(0, most).map(function (item) { return copy(item, part.group); });
            var table = part.group.querySelector('table');
            var body;
            if (table) {
                var scroll = el('div', 'state-table__scroll');
                var own = table.cloneNode(false);
                body = el('tbody');
                own.appendChild(table.tHead.cloneNode(true));
                own.appendChild(body);
                scroll.appendChild(own);
                box.appendChild(scroll);
            } else {
                body = part.group.querySelector('ul').cloneNode(false);
                box.appendChild(body);
            }
            shown.forEach(function (row) { body.appendChild(row); });
            return box;
        }
        function drawNear(near, drive) {
            var list = parts();
            var closest = Infinity;
            var total = 0;
            var byDrive = false;
            out.textContent = '';
            list.forEach(function (part) {
                var rows = measure(part, drive);
                total += rows.length;
                var yes = part.name === 'yes';
                if (rows.length) {
                    byDrive = byDrive || rows[0].far.minutes !== undefined;
                    closest = Math.min(closest, rows[0].far.miles || 0); // (one with a drive time is near)
                }
                out.appendChild(card(part, rows, yes ? MOST : MOST_OTHERS, yes ? 'Nearest to ' + (near.label.length < 25 ? near.label.replace(/ /g, '\u00a0') : near.label) : part.title, yes ? bar.getAttribute('data-what') : ''));
            });
            return { total: total, closest: closest, byDrive: byDrive };
        }

        // ---- The line under the buttons ----
        function tell(text, near) {
            var line = say.querySelector('[role="status"]');
            if (line.textContent !== text) {
                line.textContent = text;
            }
            say.querySelector('[data-near-change]').hidden = !near;
            say.hidden = !text;
        }

        var turn = 0;
        function draw() {
            var near = choice.near ? kit.myNear() : null;
            var mineOn = filtering();
            var now = ++turn;
            bar.querySelectorAll('[data-list-by]').forEach(function (button) {
                button.setAttribute('aria-pressed', (button.getAttribute('data-list-by') === 'near') === !!near ? 'true' : 'false');
            });
            mine.checked = mineOn;
            var left = filterPlaces();
            var none = 'None of these resorts is on ' + passWord() + '.';
            var dates = mineOn ? ' Only resorts on ' + passWord() + ': check each one for blackout dates.' : '';
            if (!near) {
                page.removeAttribute('data-by');
                out.hidden = true;
                out.textContent = '';
                tell(mineOn && !left ? none : dates.trim(), false);
                return;
            }
            kit.driveMinutes().then(function (drive) {
                if (now !== turn) {
                    return; // another choice was made meanwhile
                }
                var got = drawNear(near, drive);
                page.setAttribute('data-by', 'near');
                out.hidden = false;
                tell(mineOn && !got.total ? none : 'Closest to ' + near.label + ' first.' + (got.byDrive ? ' Drive times assume no traffic or snow.' : '')
                    + (got.closest > FAR && document.querySelector('[data-places]') ? ' They\'re all far from there: pick your own part of the world above.' : '') + dates, true);
            });
        }

        // ---- Where from ----
        function ask(open, quietly) {
            form.hidden = !open;
            error.hidden = true;
            if (open) {
                var near = kit.myNear();
                form.elements.q.value = near ? near.label : '';
                if (!quietly) {
                    form.elements.q.focus();
                    form.elements.q.select();
                }
            }
        }
        function busy(state) {
            Array.prototype.forEach.call(form.elements, function (f) { f.disabled = state; });
        }
        function found(place, method) {
            busy(false);
            if (!place || place.error) {
                error.textContent = place && place.error ? place.error : 'Something went wrong finding that place. Please try again.';
                error.hidden = false;
                form.elements.q.focus();
                return;
            }
            choice.near = true;
            keep();
            ask(false);
            kit.track('location_saved', { method: method });
            kit.track('list_sort', { list: topic, sort: 'near' });
            kit.setNear(place, kit.myNear() ? kit.myRadius() : kit.NEAR_DEFAULT); // (draws the list: ctms:near)
            bar.querySelector('[data-list-by="near"]').focus();
        }
        form.addEventListener('submit', function (event) {
            event.preventDefault();
            var q = form.elements.q.value.trim();
            if (!q) {
                form.elements.q.focus();
                return;
            }
            busy(true);
            kit.findPlace({ q: q }).then(function (place) { found(place, 'typed'); });
        });
        form.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') {
                cancel();
            }
        });
        function cancel() {
            ask(false);
            bar.querySelector(say.hidden || say.querySelector('[data-near-change]').hidden ? '[data-list-by="near"]' : '[data-near-change]').focus();
        }
        form.querySelector('[data-near-cancel]').addEventListener('click', cancel);
        var locate = form.querySelector('[data-near-locate]');
        locate.hidden = !navigator.geolocation;
        locate.addEventListener('click', function () {
            busy(true);
            navigator.geolocation.getCurrentPosition(function (position) {
                kit.findPlace({ lat: position.coords.latitude.toFixed(2), lon: position.coords.longitude.toFixed(2) }).then(function (place) { found(place, 'device'); });
            }, function () {
                found({ error: "We couldn't get your location. Type a town or zip code instead." });
            }, { maximumAge: 600000, timeout: 10000 });
        });
        say.querySelector('[data-near-change]').addEventListener('click', function () { ask(true); });

        // ---- The choices ----
        bar.querySelectorAll('[data-list-by]').forEach(function (button) {
            button.addEventListener('click', function () {
                var wantNear = button.getAttribute('data-list-by') === 'near';
                if (wantNear && !kit.myNear()) {
                    ask(true);
                    return;
                }
                ask(false);
                if (choice.near !== wantNear) {
                    kit.track('list_sort', { list: topic, sort: wantNear ? 'near' : 'place' });
                }
                choice.near = wantNear;
                keep();
                draw();
            });
        });
        mine.addEventListener('change', function () {
            choice.mine = mine.checked;
            keep();
            kit.track('list_passes', { list: topic, on: choice.mine ? 1 : 0 });
            draw();
        });
        ['ctms:near', 'ctms:pass', 'ctms:units'].forEach(function (name) { document.addEventListener(name, draw); });

        // Arriving: a link to one state (#vermont) shows the list by state; one to #nearest opens it nearest first.
        var hash = window.location.hash.slice(1);
        if (hash === 'nearest') {
            choice.near = true;
            if (!kit.myNear()) {
                ask(true, true); // (the page has only just opened: the keyboard stays where it is)
            }
        } else if (hash && groups.some(function (group) { return group.id === hash; })) {
            choice.near = false;
        }
        if (choice.near || choice.mine) {
            draw();
        }
    }

    CTMS.ready(initLists);
})();
