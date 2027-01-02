/* Resort page, after "Should I go?": nearby, and the good-day email. (site.js runs first and gives the helpers in CTMS.kit; each part starts with CTMS.ready.)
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

    CTMS.ready(function () {
        function start() {
            if (document.querySelector('.next-hill')) {
                fromYou();
            }
        }
        start();
        ['ctms:near', 'ctms:units', 'ctms:result'].forEach(function (name) { document.addEventListener(name, start); });
    });
})();
