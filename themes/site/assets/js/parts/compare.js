/* /compare. (site.js runs first and gives the helpers in CTMS.kit; each part starts with CTMS.ready.) */
(function () {
    'use strict';
    var CTMS = window.CTMS;
    var kit = CTMS.kit;
    var MOST = 4;

    // Saved resorts, then recently checked ones: [{slug, label, saved}], without those in the comparison.
    function yours(here) {
        var seen = here.slice();
        var out = [];
        [['ctms.favorites', true], ['ctms.recents', false]].forEach(function (from) {
            kit.store.get(from[0], []).forEach(function (place) {
                var match = /[?&]resort=([a-z0-9-]+)/.exec(place.search || '');
                if (match && seen.indexOf(match[1]) === -1) {
                    seen.push(match[1]);
                    out.push({ slug: match[1], label: String(place.label || match[1]), saved: from[1] });
                }
            });
        });
        return out;
    }

    // "Stowe, Killington and Jay Peak".
    function list(words) {
        return words.length > 1 ? words.slice(0, -1).join(', ') + ' and ' + words[words.length - 1] : (words[0] || '');
    }

    CTMS.ready(function () {
        var page = document.querySelector('[data-compare-page]');
        if (!page) {
            return;
        }
        var here = (page.getAttribute('data-slugs') || '').split(',').filter(Boolean);
        var action = document.getElementById('comparePicker').getAttribute('action');
        fillChips(page, here, action);
        if (here.length) {
            fillPasses();
            document.addEventListener('ctms:pass', fillPasses);
            fillDistances(page);
            document.addEventListener('ctms:near', function () { fillDistances(page); });
            document.addEventListener('ctms:units', function () { fillDistances(page); });
            initScroll(page);
        }
    });

    // ---- Picking: a tap adds one of the visitor's resorts -------------------------------

    function fillChips(page, here, action) {
        var mine = yours(here);
        var row = page.querySelector('[data-compare-add]');
        if (row) {
            mine.slice(0, 8).forEach(function (r) {
                var chip = kit.el('a', 'saved__chip');
                chip.href = action + '?r=' + here.concat(r.slug).join(',');
                chip.rel = 'nofollow';
                if (r.saved) {
                    chip.appendChild(row.querySelector('template').content.cloneNode(true)); // the star
                }
                chip.appendChild(kit.el('span', 'visually-hidden', 'Add '));
                chip.appendChild(document.createTextNode(r.label));
                chip.addEventListener('click', function () { kit.track('compare_add', { source: r.saved ? 'saved' : 'recent' }); });
                row.appendChild(chip);
            });
        }
        var all = page.querySelector('[data-compare-yours]');
        if (all && mine.length > 1) {
            var first = mine.slice(0, MOST);
            all.href = action + '?r=' + first.map(function (r) { return r.slug; }).join(',');
            // (Saved as "Stowe Mountain Resort, VT": the names alone are enough here.)
            all.querySelector('[data-compare-names]').textContent = list(first.map(function (r) { return r.label.replace(/,[^,]*$/, ''); }));
            all.addEventListener('click', function () { kit.track('compare_add', { source: 'yours' }); });
        }
    }

    // ---- Your pass: which of the saved passes covers each resort, and when it doesn't -----

    var facts = null;
    function factsOf(slug) {
        facts = facts || kit.readJson('compareFacts') || {};
        return facts[slug] || {};
    }

    // The saved passes that cover a resort: [{name, days, ranges, unstated}].
    function covering(slug) {
        var passes = factsOf(slug).passes || {};
        return kit.myPasses().map(function (id) { return passes[id]; }).filter(Boolean);
    }
    // Why a pass is no use on a day: 'blacked out', 'not valid' (a midweek pass at the weekend), or null when it is.
    function outOn(pass, date) {
        var hit = (pass.ranges || []).filter(function (r) { return date >= r[0] && date <= r[1]; });
        return hit.length ? (hit.some(function (r) { return !r[2]; }) ? 'blacked out' : 'not valid') : null;
    }

    // The week's days, as its table names them: [{date, name}].
    function week() {
        return Array.prototype.map.call(document.querySelectorAll('.compare-week tr[data-date]'), function (tr) {
            return { date: tr.getAttribute('data-date'), name: tr.cells[0].textContent.trim() };
        });
    }
    // Days in words, runs of three or more shortened: "Sat 2 to Mon 4 and Thu 7".
    function daysText(days, all) {
        var runs = [];
        days.forEach(function (d) {
            var last = runs[runs.length - 1];
            if (last && all.indexOf(d) === all.indexOf(last[last.length - 1]) + 1) {
                last.push(d);
            } else {
                runs.push([d]);
            }
        });
        return list([].concat.apply([], runs.map(function (run) {
            return run.length > 2 ? [run[0].name + ' to ' + run[run.length - 1].name] : run.map(function (d) { return d.name; });
        }))).replace(/ (\d)/g, '\u00a0$1');
    }

    function fillPasses() {
        var ids = kit.myPasses();
        var days = week();
        document.querySelectorAll('[data-compare-pass]').forEach(function (cell) {
            var on = covering(cell.getAttribute('data-compare-pass'));
            cell.textContent = '';
            if (!ids.length) {
                return;
            }
            on.forEach(function (pass) {
                cell.appendChild(kit.el('strong', 'compare-grid__line', 'On your ' + pass.name));
                var bits = pass.days ? [String(pass.days).replace(/^(up to )?(\d+) days?$/i, '$&\u00a0a\u00a0season')] : [];
                ['blacked out', 'not valid'].forEach(function (why) {
                    var out = days.filter(function (d) { return outOn(pass, d.date) === why; });
                    if (out.length) {
                        bits.push(why + ' ' + (out.length === days.length ? 'all week' : daysText(out, days)));
                    }
                });
                if (days.length && !days.some(function (d) { return outOn(pass, d.date); })) {
                    bits.push(pass.unstated ? 'blackout dates not stated' : 'no blackout dates this week');
                }
                if (bits.length) {
                    var text = bits.join(', ');
                    cell.appendChild(kit.el('span', 'compare-grid__line compare-grid__note', text.charAt(0).toUpperCase() + text.slice(1)));
                }
            });
            if (!on.length) {
                cell.textContent = 'Not on your ' + (ids.length > 1 ? 'passes' : 'pass');
            }
        });
        // Days every saved pass that covers the resort is no use: striped, and said for screen readers.
        document.querySelectorAll('.compare-week td[data-slug]').forEach(function (cell) {
            var on = covering(cell.getAttribute('data-slug'));
            var date = cell.parentNode.getAttribute('data-date');
            var out = on.length > 0 && on.every(function (pass) { return outOn(pass, date); });
            var said = cell.querySelector('.compare-week__pass');
            cell.classList.toggle('is-blacked', out);
            if (out && !said) {
                cell.appendChild(kit.el('span', 'visually-hidden compare-week__pass', ' (not on your pass that day)'));
            } else if (!out && said) {
                said.remove();
            }
        });
        fillBest(ids);
    }

    // Under the best day: whether their passes work there then.
    function fillBest(ids) {
        var line = document.querySelector('[data-compare-best]');
        if (!line) {
            return;
        }
        line.textContent = '';
        if (!ids.length) {
            return;
        }
        var date = line.getAttribute('data-compare-best');
        var slugs = line.getAttribute('data-slugs').split(',');
        // (unsaid: covered, by a pass whose blackout dates we haven't found.)
        var on = [], unsaid = [], out = [], off = [];
        slugs.forEach(function (slug) {
            var passes = covering(slug);
            var fine = passes.filter(function (pass) { return !outOn(pass, date); });
            var sure = fine.filter(function (pass) { return !pass.unstated; });
            (sure.length ? on : (fine.length ? unsaid : (passes.length ? out : off))).push({ name: nameOf(slug), passes: sure.length ? sure : (fine.length ? fine : passes) });
        });
        var pass = ids.length > 1 ? 'passes' : 'pass';
        var names = function (group) { return list(group.map(function (g) { return g.name; })); };
        var which = function (group) { return list(group[0].passes.map(function (p) { return p.name; })); };
        line.textContent = slugs.length === 1
            ? (on.length ? 'Your ' + which(on) + (on[0].passes.length > 1 ? ' work' : ' works') + ' there that day.'
                : (unsaid.length ? 'Your ' + which(unsaid) + (unsaid[0].passes.length > 1 ? ' cover' : ' covers') + " it. We haven't found blackout dates, so check first."
                    : (out.length ? 'Not on your ' + which(out) + ' that day.' : "It isn't on your " + pass + '.')))
            : [[on, 'On your ' + pass + ' that day'], [unsaid, 'On your ' + pass + ', blackout dates not stated'], [out, 'Not on your ' + pass + ' that day'], [off, 'Not on your ' + pass + ' at all']].filter(function (g) { return g[0].length; })
                .map(function (g) { return g[1] + ': ' + names(g[0]) + '.'; }).join(' ');
    }
    function nameOf(slug) {
        var i = (document.querySelector('[data-compare-page]').getAttribute('data-slugs') || '').split(',').indexOf(slug);
        return document.querySelectorAll('.compare-mountains thead th')[i + 1].getAttribute('abbr');
    }

    // ---- From their starting point: the drive, or the distance -----------------------------

    function fillDistances(page) {
        var near = kit.myNear();
        page.toggleAttribute('data-near', !!near);
        if (!near) {
            return;
        }
        document.querySelector('[data-compare-from]').textContent = near.label;
        kit.driveMinutes().then(function (drive) {
            document.querySelectorAll('[data-compare-near]').forEach(function (cell) {
                var slug = cell.getAttribute('data-compare-near');
                // (It may wrap in a narrow column; and another continent is over a thousand miles.)
                cell.textContent = kit.distanceLabel(kit.resortDistance({ slug: slug, lat: factsOf(slug).lat, lon: factsOf(slug).lon }, drive))
                    .replace(/\u00a0/g, ' ').replace(/\d{4,}/, function (n) { return Number(n).toLocaleString('en-US'); });
            });
        });
    }

    // ---- The tables' sideways scroll ---------------------------------------------------------

    // They share their columns' widths, so they move together: the same resorts show in each. A table
    // that fits needs no stop for the Tab key.
    function initScroll(page) {
        var boxes = Array.prototype.slice.call(page.querySelectorAll('.compare-scroll'));
        var measure = function () {
            boxes.forEach(function (box) {
                if (box.scrollWidth > box.clientWidth + 1) {
                    box.setAttribute('tabindex', '0');
                } else if (box !== document.activeElement) {
                    box.removeAttribute('tabindex');
                }
            });
        };
        boxes.forEach(function (box) {
            box.addEventListener('scroll', function () {
                boxes.forEach(function (other) {
                    if (other !== box && other.scrollLeft !== box.scrollLeft) {
                        other.scrollLeft = box.scrollLeft;
                    }
                });
            }, { passive: true });
        });
        measure();
        window.addEventListener('resize', measure);
    }
})();
