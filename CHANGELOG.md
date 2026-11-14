# Changelog — grcbridge (grcbridge)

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

Guard state, last run/status/value/message are tracked in `glpi_plugin_grcbridge_mappings`.
Uninstall keeps the table; reinstall reuses it.
