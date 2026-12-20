/*
 * Spacing audit: the gaps between stacked cards, page by page, at a phone width.
 *
 * How to run: open any page of the local site (e.g. http://127.0.0.1:8765/privacy) in Chrome,
 * paste this file into the DevTools console, then run for example:
 *
 *   await spacingAudit(['/', '/resorts/killington-resort', '/season'], 390)
 *
 * Each page loads in a hidden-behind iframe at that width. A "card" is a filled box with
 * rounded corners at least 280px wide (or a map). Cards are stacked when the next one
 * starts below the last one ends; the gap between them should be var(--stack) (20px)
 * when nothing sits between them. Gaps with a heading or text in between are listed with
 * what's there, so group spacing (var(--stack-group) above a heading) can be compared.
 * The result lists every gap that isn't 20px; an empty list means the page is consistent.
 */
window.spacingAudit = async function (pages, width = 390, expected = 20) {
    async function audit(url) {
        const frame = document.createElement('iframe');
        frame.style.cssText = `width:${width}px;height:844px;border:0;position:fixed;left:0;top:0;z-index:99999;background:#fff`;
        document.body.appendChild(frame);
        await new Promise(resolve => { frame.onload = resolve; frame.src = url; });
        await new Promise(resolve => setTimeout(resolve, 2500));
        const doc = frame.contentDocument, win = frame.contentWindow;
        const root = doc.querySelector('main') || doc.body;
        const visible = e => { const cs = win.getComputedStyle(e); return cs.display !== 'none' && cs.visibility !== 'hidden'; };
        const cards = [...root.querySelectorAll('*')].filter(e => {
            if (e.closest('footer')) return false;
            const cs = win.getComputedStyle(e);
            if (!visible(e) || cs.position === 'fixed' || cs.position === 'absolute') return false;
            const r = e.getBoundingClientRect();
            if (r.width < 280 || r.height < 30) return false;
            const filled = !['rgba(0, 0, 0, 0)', 'transparent'].includes(cs.backgroundColor);
            return (filled && parseFloat(cs.borderTopLeftRadius) >= 10) || e.matches('.screen__map, .compare-map, .lost-map');
        });
        const outer = cards.filter(e => !cards.some(o => o !== e && o.contains(e)))
            .map(e => ({ e, r: e.getBoundingClientRect() })).sort((a, b) => a.r.top - b.r.top);
        const name = e => e.tagName.toLowerCase() + [...e.classList].slice(0, 2).map(c => '.' + c).join('') + (e.id ? '#' + e.id : '');
        const blocks = [...root.querySelectorAll('h1,h2,h3,p,nav,form,ul,ol,table,figure,details,.country-filter')]
            .filter(e => visible(e) && !e.closest('footer') && e.getBoundingClientRect().height > 0);
        const gaps = [];
        // Each card against the nearest card above it in the same column (overlapping sideways).
        for (const b of outer) {
            const above = outer.filter(a => a !== b && a.r.bottom <= b.r.top + 2 && a.r.left < b.r.right && a.r.right > b.r.left);
            if (!above.length) continue;
            const a = above.reduce((x, y) => (y.r.bottom > x.r.bottom ? y : x));
            const between = blocks.filter(x => !a.e.contains(x) && !b.e.contains(x) && !x.contains(a.e)
                && x.getBoundingClientRect().top >= a.r.bottom - 1 && x.getBoundingClientRect().bottom <= b.r.top + 1);
            gaps.push({ gap: Math.round(b.r.top - a.r.bottom), from: name(a.e), to: name(b.e), between: between.map(name).slice(0, 2).join(', ') });
        }
        frame.remove();
        return gaps;
    }
    const report = {};
    for (const page of pages) {
        const gaps = await audit(page);
        report[page] = gaps.filter(g => g.between || g.gap !== expected);
    }
    return report;
};
