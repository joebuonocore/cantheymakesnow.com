# Playbook and rulebook proposals: cantheymakesnow.com

Proposed edits with their evidence, for Joe to approve. Tagged playbook or rulebook.

| Date | Tag | Proposal | Evidence | Status |
| --- | --- | --- | --- | --- |
| 2026-12-21 | playbook (Measurement) | Read the scorecard's "Organic sessions" as GA4 new users by first user source / medium (google / organic), not sessions by session source. Keep sessions as a behaviour metric only | GA4's session source falls back to the last non-direct source, so a reader who first came from Google and returns by bookmark counts as google / organic again. Here GA4 showed 866 google / organic sessions against 211 Search Console clicks (Dec 12 to 18), and 652 against 311 the week before; active users fell 21% while sessions rose 26%. Consistent with §12.4 (Search Console for clicks, GA4 for behaviour). Two weeks on one site, so a note, not yet a change | Watching |
| 2026-12-15 | playbook (crawl script) | Measure title length without the site-wide " \| Site Name" suffix, or flag only titles whose part before the suffix passes 60 characters | The crawl flags 294 of 302 cantheymakesnow.com titles, nearly all because of the 22-character brand suffix, so the check can't point at the few titles that matter. One week only: the playbook's rule is eight weeks of alarms with no change, so this is a note, not yet a proposal to act on | Done 2026-12-18 (approved by Joe): crawl.py now finds the site-name ending most titles share and measures length without it. The live crawl that day flagged 11 titles instead of nearly every page. |
