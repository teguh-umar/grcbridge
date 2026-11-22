# grcbridge (GRC Bridge)

Pushes results from the suite plugins into **grcmanager** (parime, tested 2.40.0 / 2.46.0 / 2.52.0 / 2.53.0 / 2.80.0).
grcmanager is never modified: every write goes through its own classes (`RiskIndicator::recordValue()`,
`Risk::add()` / `update()`). Data is collected and stored in our plugins; grcmanager only receives results.

Settings: Setup > ICT Tools > GRC Bridge (right `plugin_grcbridge_config`). A daily cron (`PushKri`) runs
every active mapping; **Run now** runs one. A mapping is skipped, never written, when a guard fails
(grcmanager or the source plugin missing, or on a version not in `Guards::TESTED_*`). Installing grcbridge
without grcmanager is allowed; every mapping is then skipped with the reason.

## Sources

| Source | What it writes | Direction |
|---|---|---|
| `sac_eol_pct` | % of computers on an open SAC EOL finding | one-way, manual KRI |
| `nvd_critical_os` | distinct (computer, critical OS CVE) pairs | one-way, manual KRI |
| `backup_unprotected_pct` | % of mandatory-backup computers with no current backup (backupinfo) | one-way, manual KRI |
| `drill_overdue_actions` | overdue DR-drill improvement actions (drillreport) | one-way, manual KRI |
| `risk_sync` | Risk Register risks, as grcmanager risks | two-way for title, treatment, status, owner |

The admin creates each KRI in grcmanager (type `manual`) and maps the source to it.

## Why a bridge and not a replacement

grcmanager does not replace riskregister, SAC or NVD: it has no EOL, license or OpenSCAP data (SAC), no operating-system CVE matching (NVD), and riskregister's Finding contract is used by SAC, backupinfo and drillreport. The feature-by-feature comparison is in [docs/PLUGIN-REFERENCE.md](docs/PLUGIN-REFERENCE.md).

## Entities (grcmanager 2.53+)

A bridged risk sits in the **same GLPI entity as its Risk Register risk** (`entities_id` and `is_recursive` are copied, one way; decision of 2026-11-16, 1:1). Moving the source risk moves the grcmanager risk on the next run. A "Run now" by a session that cannot reach the source entity is refused by grcmanager and counted as failed; the next cron run creates it. Before grcmanager 2.53 there is no entity column and nothing is sent.

## Risks created by `risk_sync` are governed in Risk Register

A risk that `risk_sync` creates in grcmanager is a copy kept in step; **its source of truth is Risk Register**.
The bridge deliberately does not send these fields, so grcmanager's own fields stay empty:

- **owner**: only the Risk Register manager (a user) is synced; the owner group is not mapped to a user.
- **review date** (`review_date`): it drives grcmanager's reminder mails, so it is never sent.
- **acceptance** (signed acceptance, `users_id_acceptance`), justification and treatment actions: never sent.

Consequence: grcmanager 2.50.0 "ISMS consistency checks" (GRC & Compliance > Dashboard > ISMS consistency checks) will flag these risks
with four rules, by design:

| Rule | Why it fires on a synced risk |
|---|---|
| `risk_without_owner` | grcmanager `users_id` is empty unless the Risk Register risk has a manager |
| `risk_review_overdue` ("No review date") | `review_date` is not sent |
| `risk_without_decision` | open High or Critical risk with no treatment set in grcmanager |
| `risk_accepted_without_approval` | treatment `accept` is synced, the signed acceptance is not |

These are not errors of the bridge. Read the ISMS consistency score with that in mind, or disable the four
rules (untick them in the grcmanager configuration page, card "ISMS consistency checks") if the audit view should not count bridged risks. Decision of
2026-11-16 (option A): leave it, no code change.

## Tests

`php tests/run_all.php` (offline). Build: `python -I tools/build_zip.py`.

## Rights

| Right | Name in the profile |
|---|---|
| `plugin_grcbridge_config` | see **Administration > Profiles**, tab of this plugin |

Users only see rows of the entities they can access.

## Automatic actions

| Action | Default frequency |
|---|---|
| `PushKri` | daily |

They can be switched off or rescheduled in **Setup > Automatic actions**.

## Data it stores

`glpi_plugin_grcbridge_mappings`, `glpi_plugin_grcbridge_risklinks`.

Uninstall removes these tables, with the plugin's rights, automatic actions and settings.

## Security

- Every form uses GLPI's CSRF token, and every page checks the plugin's rights and the user's entities.
- Secrets such as API keys are stored with GLPI's secured configuration, sent once and never shown again.
- Calls to outside services run only from automatic actions or an explicit button, with a timeout.
- Report a vulnerability privately as described in [SECURITY.md](SECURITY.md).

## Contributing

Rules for contributors: [CHARTER.md](CHARTER.md) and [AGENTS.md](AGENTS.md).

## Licence

GPL-3.0-or-later, author Teguh DHAMAR. See [LICENSE](LICENSE) and [NOTICE](NOTICE). To cite this plugin, see
[CITATION.cff](CITATION.cff).
