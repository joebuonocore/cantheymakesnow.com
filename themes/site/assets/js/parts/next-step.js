/* Resort page, "Should I go?": how far it is and the visitor's pass, nearby hills, and the good-day email. (site.js runs first and gives the helpers in CTMS.kit; each part starts with CTMS.ready.)
   The good-day form is sent by site.js like every alert form (initAlerts). */
(function () {
    'use strict';
    var CTMS = window.CTMS;
    var kit = CTMS.kit;

    // With a starting point saved, each hill's drive or distance from there, in place of its distance from this
    // resort. It has a line to itself, so nothing moves.
    var asked = 0;
    function fromYou() {
        var ask = ++asked; // only the newest answer counts
        kit.driveMinutes().then(function (drive) {
            if (ask !== asked) {
                return;
            }
            document.querySelectorAll('.next-hill').forEach(function (row) {
                var far = kit.resortDistance({ slug: row.getAttribute('data-slug'), lat: Number(row.getAttribute('data-lat')), lon: Number(row.getAttribute('data-lon')) }, drive);
                var line = row.querySelector('[data-far]');
                line.hereHtml = line.hereHtml || line.innerHTML; // (both units, as the server wrote it)
                if (far && (far.minutes !== undefined || far.miles <= 500)) { // (further than that, how near it is to here says more)
                    line.textContent = (far.minutes === undefined ? kit.distanceText(far.miles) : kit.driveText(far.minutes)) + ' from you';
                } else {
                    line.innerHTML = line.hereHtml;
                }
            });
        });
    }

    var askedHere = 0;
    // Beside today's facts, above the days: how far this resort is from there, and their passes on the first of the days.
    function going() {
        var far = document.querySelector('[data-go-far]');
        if (far) {
            var here = { slug: far.getAttribute('data-slug'), lat: Number(far.getAttribute('data-lat')), lon: Number(far.getAttribute('data-lon')) };
            var ask = ++askedHere;
            far.hidden = !kit.resortDistance(here, null);
            far.toggleAttribute('data-by-drive', kit.store.get('ctms.radiusUnit', 'mi') === 'h'); // (its room is kept until the answer comes)
            kit.driveMinutes().then(function (drive) {
                if (ask === askedHere) {
                    far.lastChild.textContent = kit.distanceLabel(kit.resortDistance(here, drive));
                }
            });
        }
        var box = document.querySelector('[data-go-pass]');
        var access = document.getElementById('passAccess');
        var mine = kit.myPasses();
        if (!box || !access) {
            return;
        }
        box.hidden = !mine.length;
        if (!mine.length) {
            return;
        }
        var data = JSON.parse(access.textContent) || {};
        var date = box.getAttribute('data-date');
        var on = mine.filter(function (id) { return data[id]; });
        var names = function (ids) { return ids.map(function (id) { return kit.shortPass(data[id].name); }).join(' + '); };
        var out = function (id) { return (data[id].ranges || []).filter(function (r) { return date >= r[0] && date <= r[1]; })[0]; };
        var good = on.filter(function (id) { return !out(id); });
        box.firstChild.textContent = mine.length > 1 ? 'Your passes' : 'Your pass';
        box.lastChild.textContent = good.length ? names(good)
            : (on.length ? names(on) + (on.some(function (id) { return out(id)[2]; }) ? ', not valid ' : ', blacked out ') + box.getAttribute('data-day') : 'not valid here');
    }

    CTMS.ready(function () {
        function start() {
            if (document.querySelector('.next-hill')) {
                fromYou();
            }
            going();
        }
        start();
        ['ctms:near', 'ctms:units', 'ctms:result', 'ctms:pass'].forEach(function (name) { document.addEventListener(name, start); });
    });
})();
