# Changelog — grcbridge (grcbridge)

## 0.1.0-rc4 — 2026-11-14 (release candidate)

- `Guards::TESTED_NVD` adds `2.7.0` (the version running on the production VM). Re-run on staging
  against the real nvd 2.7.0 tree: cron value equals the read-only prototype (228 pairs, 127 distinct
  CVEs, 7 hosts resolved, 4 without CPE). The lower resolve rate than on 2.7.1-rc1 (9 resolved, 568
  pairs) is nvd 2.7.0's own Windows Server 2012 R2 classification gap, not a bridge difference.

## 0.1.0-rc3 — 2026-11-14 (release candidate)

- Settings stay where production has them: Setup > PGN Suite (shared ConfigTab page).
  New `front/settings.php` (wrench in Setup > Plugins, Save/Run redirect) delegates to that page.
  If another plugin loaded an older ConfigTab revision first (no `displayPage()`, which made the
  suite page fatal), it draws the GRC Bridge section alone under the same Setup breadcrumb.
- `setup.php` registers the section only when the loaded ConfigTab has `register()` and `HOOK`.

## 0.1.0-rc2 — 2026-11-14 (release candidate)

- `Guards::TESTED_NVD` now lists `2.6.0` and `2.7.1-rc1`. The bridge was re-run against the real
  nvd 2.7.1-rc1 tree on staging: same result as the read-only prototype (568 pairs, 252 distinct
  CVEs, 9 hosts resolved, 2 without CPE). The nvd 2.7.1 final version string is added only after it
  is built (same tree, new version string). No other change.

## 0.1.0-rc1 — 2026-11-14 (release candidate)

First release candidate. Pushes two aggregate KRI values into grcmanager once a day
from a cron task:

- `sac_eol_pct`: % of computers on an open, non-cleared SAC EOL finding (unit `%`)
- `nvd_critical_os`: count of distinct (computer, critical OS CVE) pairs from nvd

Design decisions (locked by the user, 2026-11-14):
- The bridge never creates KRIs: an admin creates a `manual` KRI in grcmanager's UI
  (root entity) and the bridge maps a mapping source to it.
- Aggregates only: never copy per-asset data into grcmanager.
- One bridge value per KRI per day; a same-day re-run replaces the previous value.
- Denominator for `sac_eol_pct` = all non-deleted, non-template Computers (not only servers).
- `nvd_critical_os` = DISTINCT (computers_id, vuln_id) pairs; distinct CVE count goes in the comment.
- Denied scope (parked, v1 does not build): per-entity KRIs, auto KRI creation, threshold
  setting, more mappings, production deploy.

Side effect: `KriAlert::check()` raises a notification event on a status change (to the KRI
owner and the CISO group). A red value from the bridge can send real mail in production —
documented here; admins should give each bridged KRI an owner and set thresholds in
grcmanager before mapping.

Guards (a mapping is skipped, never written, with the reason in the mapping row): grcmanager
active + `recordValue()` present + version in the tested list (2.40.0); source plugins active and
on a tested version (sac 1.8.0, riskregister 2.1.0, nvd 2.6.0); the mapped KRI exists, is `manual`
and active; nvd has OS data. The tested lists are code (`Guards::TESTED_*`), extended only with a
new RC.

Settings (Setup > PGN Suite > GRC Bridge): per mapping a KRI dropdown (manual, active KRIs only),
Active, **Save** and **Run now**. Both buttons need UPDATE on `plugin_grcbridge_config`; READ shows
the page without buttons. Save validates the KRI server-side and forces Active off when no KRI is chosen.

Guard state, last run/status/value/message are tracked in `glpi_plugin_grcbridge_mappings`.
Uninstall keeps the table; reinstall reuses it.
