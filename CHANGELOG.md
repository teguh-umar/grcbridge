# Changelog — grcbridge (grcbridge)

## 0.1.5 (2026-12-30)

Final release: identical to 0.1.5-rc2 except the version number. The code is that of 0.1.4; the install also
cleans up after 0.1.5-rc1 (`cve_tickets` mapping row, its two settings, and the empty
`glpi_plugin_grcbridge_cvetickets` table). rc2 passed on staging on 2026-12-29.

## 0.1.5-rc2

- **The `cve_tickets` source of rc1 is removed** (user decision 2026-12-29, githubrepos T7): Dependabot tickets are
  made by hand in githubrepos 0.5.0 (ICT Tools > GitHub Repos > Dependabot alerts), so grcbridge makes none. Two
  automatic and manual ways would give the same CVE two tickets.
- The code is back to 0.1.4: no CveTickets, CveTicketPlan or front/cvetickets.php; Guards, GrcContract, GithubSource,
  Cron and the settings page as in 0.1.4.
- Install cleans up after rc1 (only a staging had it): it deletes the `cve_tickets` mapping row and the two
  `cve_tickets_*` settings, and drops `glpi_plugin_grcbridge_cvetickets` when it is empty. A table that still holds
  rows is kept and never written.

## 0.1.5-rc1

- **New source `cve_tickets`: GLPI tickets for Dependabot alerts** (user decision 2026-12-29, on the githubrepos
  session's proposal). Off by default, like every source.
  - **What gets a ticket.** One ticket per repository and vulnerability (the CVE, else the GHSA id) of every GitHub
    repository linked to an Appliance. Only critical and high alerts get one. The ticket is linked to every Appliance
    that uses the repository. It is an incident in the repository's entity, with urgency 5 for critical and 4 for
    high.
  - **Settings.** The ticket category and the requester group are set on the grcbridge settings page (new
    `front/cvetickets.php`, ids only). No ticket is made until both are set.
  - **VEX.** An Appliance whose grcmanager VEX statement says `not_affected` or `fixed` is left out. With no
    Appliance left, there is no ticket. The statement is chosen as grcmanager does: component before product,
    version before all versions, the latest among equals. A statement grcbridge cannot match does not count.
  - **When GitHub no longer reports the alert**, the ticket gets one followup and is never solved by grcbridge.
  - **When the alert comes back after its ticket was solved or closed**, a new ticket is made and linked to the old
    one. A ticket closed while the alert is still reported is left alone.
  - **Limits.** At most 50 new tickets per run: critical first, then the highest CVSS; the rest wait for the next
    run. A repository whose alerts could not be read is left alone.
  - **Reads and writes.** githubrepos is read only through its Api; this source needs Api revision 1 and has no
    legacy path. grcmanager is read through `ProductSbom::statements()`, which is added to GrcContract with the
    `vexstatements` columns. Writes go only through core Ticket, Item_Ticket, Ticket_Ticket and ITILFollowup, and to
    the new table `glpi_plugin_grcbridge_cvetickets`. Nothing is written to githubrepos or grcmanager.
- New `src/Aggregate/CveTicketPlan.php` (the rules, pure) and `src/CveTickets.php` (the run). The source runs in the
  daily PushKri task after product_sbom.
- Tests: new `cve_tickets_test.php` (43 checks). guards, contract and GithubSource tests are extended.

## 0.1.4 (2026-12-29)

Final release: identical to 0.1.4-rc2 except the version number. rc1 and rc2 passed on staging on 2026-12-29 with
githubrepos 0.3.0-rc3 and grcmanager 2.120.0. A read-only check against githubrepos 0.4.0-rc1 (same Api, VERSION 1 /
REVISION 1) also passed.

## 0.1.4-rc2

- **product_sbom: a repository with only a Git tag also sends its SBOM** (user decision 2026-12-29, amends D3
  "version = release tag"). The product version is the GitHub release name, or else the tag name. A repository with
  neither (`version_kind` none) is still skipped.
- New `ProductSbomPlan::hasVersion()`.
- The run summary says "no release or tag N". The settings page shows a tag version as "<name> (tag)".
- Tests: `product_sbom_test.php` 55 → 61 checks. A tag alone is imported under its name; none, an empty kind and an
  unknown kind are skipped.

## 0.1.4-rc1

- **githubrepos read through its public Api.** githubrepos 0.3.0-rc3 and later ship `GlpiPlugin\Githubrepos\Api`
  (VERSION 1, REVISION only goes up, keys only added), on the same rules as backupinfo's and sophosinfo's Api.
  - With `Api::VERSION` 1 and `REVISION` >= 1, code_repository and product_sbom pass GR-6 by the Api revision,
    whatever the githubrepos version, so a new githubrepos release needs no grcbridge release.
  - Then grcbridge reads githubrepos only through `Api::links()`, `repository()` and `supplyChain()` (new
    `src/GithubSource.php`). No githubrepos table or internal class (RepoMap, SupplyChain, Repo) is read.
  - GR-3 checks that those methods are there and public static.
  - code_repository keeps its rule: only links a person made (`how` confirmed or both), the earliest link row first.
    Links made only by the Git URL or the GitHub topic are still left out.
  - product_sbom keeps using every link. Nothing from githubrepos is sent as a VEX statement.
- **A read githubrepos could not do (Api `ok` = false) writes nothing and forgets nothing.**
  - code_repository: the run ends with status error and the reason, and the settings page shows it.
  - product_sbom: if the links cannot be read, the run ends with status error and imports nothing. If one
    repository's supply chain cannot be read, that link is skipped with the reason. No push row and no grcmanager SBOM
    is removed.
- A githubrepos without the Api (0.2.0, 0.3.0-rc1, 0.3.0-rc2) is still read the old way, only on the versions in
  the tested lists, which are unchanged.
- Settings page: the githubrepos row says "yes (Api revision N)".
- Tests: new `tests/github_source_test.php` (33 checks): Api method checks with fake classes, the link rule, the
  "never read" case, and GR-6 with and without the Api.

## 0.1.3 (2026-12-24)

Final release: identical to 0.1.3-rc1 except the version number. rc1 passed on staging on 2026-12-24 (riskregister
2.3.3-rc1, sac 1.8.1-rc1, grcmanager 2.118.0). The contract path was checked with the versions given as riskregister 2.3.4 and
sac 1.8.2, against the live classes and tables.

## 0.1.3-rc1

- **riskregister and sac accepted by contract.** Before this rc, a new riskregister or sac release needed a new
  grcbridge release.
  - A riskregister from `2.3.3` or a sac from `1.8.1` that is not in its tested list now passes GR-6. The new
    guard GR-6b (`SourceContract::check()`) then checks, before each run, that everything the source reads is
    still there.
  - Only plain version numbers qualify; an untested pre-release still needs the list, and the refusal says so.
  - Older versions still pass only through the tested lists, which are unchanged.
- **riskregister:**
  - risk_sync: `Risk::getFromDB()` and `update()`, plus the values it maps both ways:
    `Risk::STATUSES` ⊇ Open, In Treatment, Closed; `Risk::TREATMENT_OPTIONS` ⊇ Mitigate, Transfer,
    Avoid, Accept. Every `risks` and `riskcategories` column it reads.
  - sac_eol_pct: `Finding` and `Finding_Item`; `Finding::STATUSES` ⊇ Closed; every `findings` and
    `findings_items` column it reads.
- **sac** (sac_eol_pct): the classes `Eol\EolScan` and `FindingWriter`, and `Summary::CLEARED_MARKER`
  = `Signal cleared on ` (a private constant, read through Reflection).
  - Limit: the literal `SAC/eol` that EolScan writes into `assessment_ref` is a string in code, not a
    constant, so the contract cannot check it. The staging test of each sac upgrade covers it.
- If something is missing or changed, the run is skipped and the reason names it, for example
  `riskregister contract: Risk::STATUSES no longer has "In Treatment"`. A check that throws is refused,
  never fatal.
- Settings page: the riskregister and sac rows say "yes (by contract; latest tested: …)" or "no (<reason>; …)".
- Test hook for the staging negative check only: `PLUGIN_GRCBRIDGE_SOURCE_CONTRACT_FAIL` (`riskregister`, `sac`
  or `*`) in `config/local_define.php`. Never set it in production.
- Tests:
  - new `tests/source_contract_test.php` (41 checks): fake plugins with the expected shape, and one
    per change;
  - `guards_test.php`: sac 1.8.2 and riskregister 2.3.4 now pass GR-6 by contract; an untested pre-release
    does not.
## 0.1.2 (2026-12-23)

Final release: identical to 0.1.2-rc1 except the version number. rc1 passed on staging on 2026-12-23 against
grcmanager 2.118.0, which is not in the tested list and was accepted by contract.

## 0.1.2-rc1

- **grcmanager accepted by contract.** A new grcmanager release no longer needs a new grcbridge release. A version
  `2.117.3` or later that is not in `TESTED_GRCMANAGER` passes the version guard (GR-2). Before each run, the new guard
  GR-2b (`GrcContract::check()`) then checks that everything the source uses is still there with the same shape:
  - classes, public methods (static or not, parameter and return types);
  - the risk value lists risk_sync writes (statuses, treatments, probabilities, impacts, category `technical`);
  - the table columns read or written.
  If something is missing or changed, the run is skipped and the reason names it, for example
  `grcmanager contract: RiskIndicator::recordValue() parameter 2 is int, expected string`.
- Versions before `2.117.3` still pass only through the tested list. The production build `2.99.0.1266` stays accepted.
- A change of meaning with the same shape (for example another KRI unit) is not seen by the contract. The staging
  test of each grcmanager upgrade still covers that.
- The settings page shows only the newest three tested versions of each plugin. The full lists stay in `Guards`.
  The grcmanager row says "by contract" when the contract accepts an untested version.
- Checked against grcmanager 2.118.0: the classes grcbridge uses are byte-identical to 2.117.3, except
  `BackupCoverage.php`. That file adds the scheduled Veeam read (#958) and a dashboard card; `import()` and
  `canManage()` are unchanged.
- Tests: new `tests/grc_contract_test.php` (36 checks, a fake grcmanager with the expected shape and one with a change
  per class).

## 0.1.1 (2026-12-23)

Final release: identical to 0.1.1-rc1 except the version number. rc1 passed on staging on 2026-12-23
(backupinfo 0.6.2-rc1, sophosinfo 0.4.0-rc1).

## 0.1.1-rc1

- backupinfo `0.6.2-rc1`/`0.6.2` and sophosinfo `0.4.0-rc1`/`0.4.0` added to the tested-version lists. Nothing else
  changes. These lists are only the fallback for a backupinfo or sophosinfo without its public `Api`. With the Api
  present (backupinfo REVISION 1, sophosinfo VERSION 1 REVISION 3 on these rcs), the revision is the guard, and both
  rcs already passed it on 0.1.0. Checked from backupinfo 0.6.1 and sophosinfo 0.3.3: `Api.php` is unchanged in both.
  The changes are the suite rename and the shared `lib/berkahsuite/` (r10).

## 0.1.0 (2026-12-23)

Final release: identical to 0.1.0-rc33 except the version number. rc33 passed on staging on 2026-12-23
(GLPI 11.0.13, grcmanager 2.117.3, sac 1.8.1-rc1, riskregister 2.3.3-rc1).

## 0.1.0-rc33

- sac `1.8.1-rc1`/`1.8.1` and riskregister `2.3.3-rc1`/`2.3.3` added to the tested versions. Nothing else changes.
  Checked from sac 1.8.0 and riskregister 2.3.2: both changes are text only (suite rename to Berkah Suite, shared
  library `lib/berkahsuite/`, scrubbed test data). Nothing changes on what grcbridge reads or writes: the risk,
  category, finding and finding-item tables, `assessment_ref` `SAC/eol` and `Risk::update()`.

## 0.1.0-rc32 (unreleased)

- grcmanager `2.117.3` added to the tested versions. Nothing else changes. Checked from 2.110.0 against the
  verified 2.117.3 release zip:
  - unchanged signatures: `RiskIndicator::recordValue()`, `Risk` add/update, `BackupCoverage::canManage()`/`import()`,
    `ApplicationSecurity`, `ProductSbom::importSbom()`/`applianceOfSbom()`/`deleteSbom()`;
  - identical files: `EvidenceSourceSettings` and `EvidenceSourceFolder`;
  - same limits and ID pattern in `SbomParser`;
  - no migration on the risk and KRI tables.

  What changes in grcmanager are its rights. They are split per section: risks and KRIs move to
  `plugin_grcmanager_risk` (taken from `plugin_grcmanager_sensitive`), backup coverage and application security to
  `plugin_grcmanager_asset` (taken from `plugin_grcmanager`). So "Run now" for `backup_coverage_push` now needs
  `plugin_grcmanager_asset` UPDATE. The returns of `BackupCoverage::import()` and `importSbom()` gain keys; grcbridge
  ignores them.

## 0.1.0-rc31 (unreleased)

- **New source `product_sbom`: a product SBOM per linked Appliance in grcmanager's Product SBOM tab** (owner
  decisions D1-D3, 2026-12-16; design: githubrepos `docs/superpowers/specs/2026-12-16-sbom-sca-design.md`, part 2).
  For every Appliance linked to a GitHub repository (githubrepos 0.3.0 `SupplyChain::links()`: a person's link, a Git
  URL match or a topic; a rejected pair never), the daily task and "Run now" build one CycloneDX 1.5 document from
  githubrepos' SPDX SBOM and its open Dependabot alerts, and import it through grcmanager's own
  `ProductSbom::importSbom()` (never a grcmanager table).
  - **Product version = the repository's release tag.** A tag without a release, or no release, is listed, not
    imported. A repository without a usable SBOM is listed too.
  - **Components:** every SPDX package except the repository itself; purl as `bom-ref` (the SPDXID when there is
    none); licence from `licenseConcluded`, else `licenseDeclared`.
  - **Vulnerabilities:** one per advisory, named by its CVE when it has one (so grcmanager's CVE enrichment and KEV
    flags apply), else by its GHSA id; score and severity from GitHub; `affects` = every component of the alert's
    package (matched by purl type and name). An alert whose package is not in the SBOM is counted as unmatched.
  - **No VEX status is ever sent** (no `analysis` in the document): grcmanager would replace a statement a person
    wrote. A test pins this.
  - **Imported only when the document changed** (its SHA-256, kept in the new table `glpi_plugin_grcbridge_sbompushes`
    per Appliance, repository and version). After a successful import, the SBOM grcbridge itself imported earlier for
    the same version is deleted with `ProductSbom::deleteSbom()`, which keeps the VEX statements, so a person's triage
    still applies. A new release gives a new SBOM; the older version's SBOM stays.
  - The settings page lists the linked Appliances with their release and the last import. Nothing is called while it
    is shown.
  - Mapping seeded **inactive**; no KRI. Guard: githubrepos `0.3.0-rc1` or `0.3.0` (`TESTED_GITHUBREPOS_SBOM`, listed
    ahead of its final), `SupplyChain::links()`/`forRepo()` and grcmanager `ProductSbom::importSbom()`,
    `deleteSbom()`, `applianceOfSbom()` must exist.

## 0.1.0-rc30 (unreleased)

- **Berkah Suite for GLPI, shared r10** (rename phase 2; suite plan `docs/berkah-suite-rename-plan.md`). The
  shared suite classes now live in `lib/berkahsuite/` under the namespace `GlpiPlugin\Berkahsuite` (ConfigTab r10,
  Menu r4, AssetTab r4, loader r2), and the settings page is `front/berkahsuite.settings.php`. Hooks, the config
  context and the menu sector are named `berkahsuite`. Behaviour is unchanged:
  - the suite settings (menu label, version check) are copied once from the old `pgnsuite` context;
  - `lib/pgnsuite/` keeps only transition bridges, so a suite plugin still on r9 shows one menu and one Setup
    entry, not two;
  - r10 also reads the old hook names, and the old settings address still opens the page where this plugin had it.
- build_zip compares `lib/berkahsuite/` and the transition files with `shared/berkahsuite/`. Charter 1.2.

## 0.1.0-rc29 (2026-12-15)

- **New source `code_repository`: grcmanager's secure development "Code repository" filled from githubrepos**
  (owner request and decisions, 2026-12-15; design: suite `docs/grcbridge-code-repository-design.md`). For every
  Appliance with a repository link in githubrepos (its own `RepoMap::links()`: rejected pairs and "no source"
  decisions are not links), the daily task and "Run now" write the address into the Appliance's secure development
  sheet, through grcmanager's own `ApplicationSecurity::saveFor()` (never a grcmanager table).
  - Written **without `http(s)://`**, as `git@<host>:<owner>/<repo>.git`: a URL in a form field trips the
    production WAF when someone later saves the sheet. grcmanager accepts that form, and its code security view
    reads it as GitHub owner/repo. grcmanager shows it as text, not as a link.
  - **Only an empty address is filled**; a set one is never overwritten. If it names another repository, the
    Appliance is listed as "differs" on this page for a person to decide.
  - **Several repositories:** the first linked one (lowest link id), or the one an administrator chooses on this
    page (the choice is posted as ids, never as an address; stored in the `plugin:grcbridge` configuration).
  - **No sheet yet:** one is created with only the address; every other field keeps grcmanager's default.
  - The rest of an existing sheet is passed back unchanged (`saveFor()` sanitizes the whole form).
  - Mapping seeded **inactive**; no KRI. Guard: githubrepos 0.2.0 (`TESTED_GITHUBREPOS`), and
    `ApplicationSecurity::getForAppliance()`, `saveFor()` and `getTable()` must exist. Appliances in the trash are
    ignored.
## 0.1.0-rc28 (2026-12-15)

- **New source `backup_report_file`: the daily backup report as a file in grcmanager's evidence folder** (option A).
  The daily task writes `backupinfo-YYYYMMDD.csv` (host, ip, job, last_success, last_attempt, result; the same
  formula-safe CSV as the backup push, all Backup jobs of all entities) into the sub-folder `backup-report` of the
  evidence folder an administrator set in grcmanager (Setup > Plugins > GRC Manager > Connectors > Evidence: watched
  sources; needs grcmanager 2.109.0 or later, #1449). In the evidence validities tab, choose that sub-folder as the
  watched source of the backup report evidence. grcmanager then proposes a renewal from the file date; nothing
  changes without a click there.
  - Mapping seeded **inactive**; no KRI; it runs without a user session, so the daily task runs it (and "Run now").
  - Written only from current data (sync ok, active connection, not older than 48 h) and only with at least one row;
    otherwise skipped with the reason, so a stale report never gets a fresh date. Needs backupinfo with its `Api`.
  - One file per day (same day replaces it, via a hidden temporary file renamed when complete); this plugin never
    deletes a file. The folder is created by grcmanager's own rules (no `..`, no link out of the evidence folder);
    if the evidence folder is not set, the source is skipped with that reason.
  - It shows the date of the last report, not a proof that restores work.
## 0.1.0-rc27 (2026-12-15)

- **sophosinfo is accepted by its public `Api`, not by version** (like backupinfo since rc23). With `Api::VERSION` 1,
  the three coverage sources need `Api::REVISION` 1 or higher and the ticket source 2 or higher. A new sophosinfo
  release with the same Api no longer needs a grcbridge release (0.3.1, 0.3.2 and 0.3.3 each did). The version lists
  now apply only to a sophosinfo without that Api, or with another `Api::VERSION`. The sync and 48 h rules are
  unchanged. The settings page shows "yes (Api revision N)" for sophosinfo. sophosinfo must raise `REVISION` for any
  change of a returned field.
- **CSV formula neutralisation in the backup push file** (finding of the suite's security check): a host, address or
  job cell that starts with `=`, `+`, `-`, `@`, a tab or a carriage return gets a leading apostrophe. grcmanager's
  importer keeps that apostrophe as part of the text (it does not strip it); real host names do not start with these
  characters, so a match is not affected, only such a job label would show the apostrophe. Dates and the result are
  not touched. `fputcsv` now passes its `$escape` argument explicitly (empty, as grcmanager reads the file), which
  removes the PHP deprecation notice.
- **Shared suite revision r9** (ConfigTab and the settings front file; Menu, AssetTab and the loader are unchanged): the
  version-manifest read is checked against GLPI's URL allowlist, the shared settings page requires a logged-in user, and
  the sub-navigation shows no versions.

## 0.1.0-rc26 (2026-12-15)

- sophosinfo `0.3.2` (final) added to the tested versions, for the coverage and the ticket sources. Its code is the same
  as 0.3.2-rc2 (only version and changelog differ). Without this, a VM with sophosinfo 0.3.2 skips all four Sophos
  sources with "not tested". Install this grcbridge before or together with sophosinfo 0.3.2.
## 0.1.0-rc25 (2026-12-15)

- **Shared suite revision r8**: ConfigTab, Menu and AssetTab are loaded through the new `lib/pgnsuite/load.php`, which
  picks the newest active copy among the suite plugins instead of whichever plugin GLPI loads first. If anything goes
  wrong, grcbridge's own copy is used, as before. No change to settings, mappings or data.
- sophosinfo `0.3.2-rc2` added to the tested versions, for the coverage and the ticket sources (`Api` unchanged, run
  on staging by the sophosinfo session). The final `0.3.2` is not listed.
## 0.1.0-rc24 (2026-12-14)

- **Shared settings page ConfigTab r7**: a "Plugin version" box at the top of each plugin's section (installed
  version, latest release, status, last check) and the same two columns in the "Versions" section. **New outgoing
  request:** when an admin opens the settings page, GLPI reads the suite's public list of released versions on GitHub
  (`teguh-umar/pgn-glpi-suite-versions`), at most every 12 hours, with a short timeout and GLPI's proxy settings.
  Nothing about this GLPI is sent. It is on by default; "Check for new versions" in the General section turns it off.
- sophosinfo `0.3.2-rc1` added to the tested versions, for the coverage and the ticket sources (`Api` unchanged from
  0.3.1, by git diff). The final `0.3.2` is not listed.
- grcmanager `2.110.0` added to the tested versions. From 2.108.0, by git diff: `RiskIndicator`, `RiskIndicatorValue`,
  `KriRules`, `BackupCoverage`, `Services/Backup` and `RiskRegisterImport` are unchanged; `Risk.php` only gains form
  data for a new feature; the new per-section rights cover another section (People). Run on staging with 2.110.0.
## 0.1.0-rc23 (2026-12-10)

- **backupinfo with its public `Api` (revision 1 or higher) is accepted whatever its version.** The version list now
  applies only to a backupinfo without the `Api` (0.5.x). Before, every new backupinfo release stopped both backup
  sources with "not tested".
- grcmanager `2.108.0` added to the tested versions (KRI, risk and backup-import code unchanged by git diff, apart
  from search additions in `Risk.php`).
- Note for backupinfo 0.6.0-rc6 (as told by its maintainer session): a Computer backed up only by one-time or manual
  jobs, or with a per-Computer RPO of 0, counts as protected once it has a backup, however old. It is a rule change in
  backupinfo, so `backup_unprotected_pct` can drop without any backup having improved.
## 0.1.0-rc22 (2026-12-10)

- riskregister `2.3.2` added to the tested versions, for `sac_eol_pct` and `risk_sync`. The risk and category
  tables and the Finding classes are unchanged from 2.2.0 (git diff). `risk_sync` was run on staging with 2.3.2;
  `sac_eol_pct` was not (sac is not installed there).

## 0.1.0-rc21 (2026-12-10)

- **Fix (since rc16): `backup_coverage_push` could not run from the settings page.** It was skipped with
  `KRI not mapped` although it writes to no KRI, and saving its mapping always stored no KRI. It needs none now, and
  the settings page shows its target instead of a KRI list. So on rc16 to rc20 the push did not run unless the
  mapping row was edited by hand.
- sophosinfo `0.3.1` added to the tested versions (`Api` unchanged from 0.3.0, by git diff).
## 0.1.0-rc20 (2026-12-10)

- **Backup sources read backupinfo's public `Api` (revision 1, backupinfo 0.6.0)** when it is there. On backupinfo
  0.5.x they read the same classes as before.
- On 0.6.0 only:
  - `backup_unprotected_pct` and `backup_coverage_push` write nothing when the backup data is not current: a sync of an
    active connection failed or never ran, there is no active connection, or the oldest sync is older than 48 h. The
    mapping shows `skipped` with the reason. One broken connection is enough.
  - The push leaves out copy jobs and objects of inactive connections, sends `last_attempt` from the newest run
    (it was a copy of `last_success`), and sends `success`, `warning`, `failed` or `unknown` (it was `ok`, `failed` or
    empty).
- backupinfo `0.5.2`, `0.6.0-rc1` and `0.6.0-rc2` added to the tested versions. The final `0.6.0` is not listed yet.
- **Fix (rc17 to rc19): the daily task `PushKri` did not run the four Sophos sources**, so their KRIs got a value
  only from "Run now". It runs them now; an inactive mapping is still skipped.
- sophosinfo `0.3.1-rc1` added to the tested versions (`Api` unchanged from 0.3.0, by git diff).

## 0.1.0-rc19 (2026-12-10)

- **Fix `backup_coverage_push` (rc16 to rc18): every row was sent as `failed`.** backupinfo stores `abnormal_chain`
  as a tinyint 0/1, and the builder treated any non-empty value, `0` included, as a failure. Only a non-zero flag is a
  failure now. If the mapping was run with an earlier version, grcmanager's Backup coverage (and what it computes from
  it) holds wrong results: run it again, once per entity; the import replaces the rows of that source and entity.
- grcmanager `2.107.0` added to the tested versions (`recordValue()` and the KRI tables unchanged from v2.106.0,
  checked by the grcmanager owner). Not installed on staging.
- sophosinfo `0.3.0-rc1`, `0.3.0-rc2` and `0.3.0` accepted for the three coverage KRIs, which were skipped on 0.3.x
  ("not tested"). The ticket source keeps `0.3.0-rc1` and `0.3.0`.
- The `sophos_uncovered_pct` comment names the excepted Computers (`computers_excepted`, sophosinfo revision 3) when
  there are any. They are already out of the value.
- Tests: `abnormal_chain` 0/1 as integer and string, the new versions, the excepted comment.
## 0.1.0-rc18 (2026-12-10)

- **grcmanager `2.99.0.1266` added to the tested versions** (the production VM's build; the string exists only in that
  zip, git says 2.99.0, which stays untested). Checked by the grcmanager owner on the zip: `RiskIndicator::recordValue()`
  and the KRI tables are identical to 2.86.0 and 2.106.0. Without it every mapping on the VM is skipped
  ("grcmanager 2.99.0.1266 not tested"). When the VM moves to an official release, its version string must be listed too.
- **sophosinfo `0.2.0-rc2` added** for the three coverage KRIs (Api v1 unchanged; installed on staging, not run against
  grcbridge there yet).
- **New one-way source `sophos_open_tickets`** (higher is worse): the number of open tickets that sophosinfo opened for
  Sophos findings, from `Api::ticketSummary()` (contract revision 2, sophosinfo 0.3.0). The KRI value comment lists the
  ticket NUMBERS only, per finding, newest first, e.g. `open Sophos tickets 5 (health_bad 2: #1207 #1201; stale 3: ...)`.
  At most 10 numbers per finding, then `+N more`; the whole comment is capped at 245 bytes (grcmanager's comment column is
  TEXT and, in MySQL strict mode, a comment that does not fit makes `recordValue()` return false and loses the day's value).
  grcmanager shows the comment as escaped plain text, so the numbers are not clickable without a grcmanager change.
  Nothing is written to `RiskIndicator.tickets_id` (that field belongs to `RiskIndicator::createTicket()`), and grcbridge
  creates no tickets.
- Guard: sophosinfo active, `Api::ticketSummary()` present, `Api::REVISION >= 2`; tested sophosinfo `0.3.0-rc1` and
  `0.3.0`, **listed before any staging run** (sophosinfo 0.3.0 does not exist yet). Same not-current rules as the other
  Sophos KRIs (sync failed, older than 48 h, or revision below 2: not written). If the sophosinfo ticket feature is off,
  the Api answers zeros and the KRI is written as 0.
- Installer seeds `sophos_open_tickets` inactive and unmapped (idempotent).
- Tests: `tests/sophos_tickets_test.php` (21 checks). Not run against a real sophosinfo 0.3.0.
## 0.1.0-rc17 (2026-12-09)

- Shared library: ConfigTab r6 (canonical copy, byte-identical): installed versions on the ICT Tools settings page. API unchanged (CONTRACT_VERSION 1).

Three one-way KRI sources from sophosinfo's read-only `GlpiPlugin\Sophosinfo\Api` (contract v1,
`coverageSummary()`), all "higher is worse": `sophos_uncovered_pct`, `sophos_unhealthy_pct`
(suspicious + bad, over linked), `sophos_stale_pct`. Counts only, no host or user data.

- Installer seeds the three mapping rows inactive and unmapped (idempotent).
- Guard: sophosinfo active, `Api` class, `coverageSummary()`, `Api::VERSION >= 1`; tested
  versions `0.2.0-rc1` and `0.2.0`. **Both are listed before the staging check has run**: confirm on
  staging, or take them out, before the next release candidate.
- Not written (mapping skipped with the reason) when `sync_ok` is false, `synced_at` is missing or
  older than 48 h, or the denominator is 0.
- Reads all entities (no session in cron). Only one Sophos source may feed KRIs in production:
  with sophosinfo as the source, grcmanager's own Sophos Central connector must stay off.
- grcmanager `2.106.0` added to the tested versions: `RiskIndicator::recordValue()` is line-for-line identical to 2.86.0 (checked by the grcmanager owner on tags v2.86.0 and v2.106.0); the KRI tables are unchanged. Staging write test (2026-12-09, grcmanager 2.106.0, sophosinfo 0.2.0-rc1): guard passes; `Writer::write()` wrote a fictitious manual KRI and a same-day second write replaced the first (one row); the full run skipped with "sophosinfo data not current" because the staging seed connection never synced. The Sophos figures are therefore not yet written end to end by the cron path.
- Tests: `tests/sophos_kri_test.php` (26 checks). Not yet run against a real sophosinfo.

### Installer: TIMESTAMP columns (from the suite CI work)

Found by the new suite CI (`glpi-install` on GLPI 11.0.13, PR #1): installing the plugin logged GLPI 11's warning `Usage of "DATETIME" fields is discouraged, please use "TIMESTAMP" fields instead`, twice.

- `glpi_plugin_grcbridge_mappings.last_run` and `glpi_plugin_grcbridge_risklinks.last_sync` are created as `TIMESTAMP NULL DEFAULT NULL`, like `date_creation` and `date_mod`.
- Existing installs: the install/upgrade hook converts either column once if it is still `DATETIME` (`ALTER TABLE … MODIFY … TIMESTAMP NULL DEFAULT NULL`). Values are kept. The step runs on every install/upgrade and does nothing once converted.

## 0.1.0-rc16 (2026-11-26)

New one-way mapping **`backup_coverage_push`**: pushes the per-computer backup
status that backupinfo already holds into grcmanager's **Backup coverage**
module. grcmanager matches the hosts to GLPI assets itself and computes its own
KRI `critical_assets_without_backup` plus ISO A.8.13 evidence.

- Installer seeds mapping row `backup_coverage_push` (`kri_id = 0`, `is_active =
  0`), idempotent, like `risk_sync` (feeds no KRI; Active allowed without one).
- Guard: backupinfo (tested 0.5.1-rc2 / 0.5.1), grcmanager (tested 2.80.0 /
  2.86.0), and `method_exists('\GlpiPlugin\Grcmanager\BackupCoverage',
  'import')`. Failed guard -> skipped with the reason.
- Context check: no logged-in user (cron) -> skipped,
  `needs "Run now" by an admin: grcmanager accepts this import only in a user
  session`. Never fakes a session, never switches users, never writes
  grcmanager tables directly.
- Run now (user session): also requires
  `\GlpiPlugin\Grcmanager\BackupCoverage::canManage()`; without it -> error
  `you need the grcmanager Backup coverage update right`.
- Rows (pure builder `Aggregate/BackupCoveragePush::rows()` / `::csv()`,
  unit-tested): one row per backupinfo object that is not `source_deleted` and
  whose matched GLPI item is in the user's active entity (v1). Columns
  `host,ip,job,last_success,last_attempt,result`; `result` = `failed` when
  `abnormal_chain` is set, `ok` when `last_backup` is set, otherwise empty.
  CSV via `fputcsv` on `php://temp`, UTF-8, LF, with header line. Source
  label `other`.
- Calls `BackupCoverage::import('other', $csv)` and records on the mapping:
  `last_status` ok/error, `last_value` = imported count,
  `last_message` = `imported N (matched M, unmatched U) for entity "<name>"`,
  or the errors from grcmanager.
- No new front endpoint; reuses `front/cron.php` "Run now" (POST `mapping_id`
  + `run`, CSRF checked by GLPI 11).
- Pure builder unit tests (15 checks); guard tests added to
  `tests/guards_test.php` (42 checks). Offline selfcheck passes.

## 0.1.0-rc15 (2026-11-25)

- grcmanager 2.86.0 added to the tested versions (the version guard is an exact list). Checked against
  2.86.0: Risk, RiskIndicator and RiskIndicatorValue keep every public method, and recordValue() has the
  same signature.
- **grcmanager older than 2.80.0 is no longer accepted.** The tested list is now 2.80.0 and 2.86.0; 2.40.0, 2.46.0,
  2.52.0 and 2.53.0 are removed, so the guard skips every mapping on those versions ("grcmanager X not tested").
  Upgrade grcmanager to 2.80.0 or later before installing this release. No other code change.

## 0.1.0-rc14 — 2026-11-22 (release candidate)

grcmanager **2.80.0** is added to the tested list; before this, rc13's guard skipped all five mappings on 2.80.0 ("grcmanager 2.80.0 not tested").

- `Guards::TESTED_GRCMANAGER` adds `2.80.0`. No other code change; one guard check added to `tests/guards_test.php`.
- Staging 2 (grcmanager 2.80.0, grcbridge rc14, backup taken first): one real run of all five mappings. The four KRI mappings each wrote one value to the KRI they feed (indicator values 77-80, `is_automatic` 1, status and last value updated on the indicator); the columns written are the same as before.
- `risk_sync`: created 0, unchanged 10, to grcmanager 1, deleted in grcmanager 1, failed 1. The one failure is the same refusal that was already recorded on 2.53.0 (a closed source risk with treatment "mitigate" and no action is refused by grcmanager; `validateTreatmentPlanAndComputeRiskLevel` is identical in 2.53.0 and 2.80.0). It is a rule, not a 2.80 regression.
- Cleaned up by id; the five tables (risks, indicators, indicator values, mappings, risk links) match the pre-run snapshot on every column.
- Not tested: a risk created from Risk Register on 2.80.0 (the run created none) and the entity fields on 2.80.0.

## 0.1.0-rc13 — 2026-11-17 (release candidate)

Found by trying `parime/glpi-plugin-security` v1.8.2 (its checks run locally against grcbridge and in staging 2).

- **The settings right is now assignable from the UI.** `plugin_grcbridge_config` had no tab on Setup > Profiles, so only Super-Admin had it (given at install) and any other profile needed a database write. New "GRC Bridge" tab (`src/Profile.php`, same pattern as the other suite plugins) with Read and Update. Read shows the settings section without buttons; Update allows Save and Run now. `RightDefinition` now carries the mask and the matrix.
- `front/cron.php` uses the standard `Session::checkRight(CONFIG, UPDATE)` (HTTP 403) instead of a hand-written check. Same behaviour.
- Checked on staging 2 with a limited profile: without the right, settings and Run now are 403; with Read only, the page shows no Run now button and a forged POST with a valid CSRF token is 403; with Read and Update both work. Anonymous requests to every front file are redirected to login by GLPI.
- Not changed, by design: the Semgrep rule families (raw Twig output, `or die`, request `entities_id`, CSV cells, vendor autoload) match nothing in grcbridge (checked by pattern; Semgrep itself is not available on this Windows machine). The tool's charter checks (README in two languages, CITATION, 18 locales) and its Twig and git-archive checks do not apply (our zip is built from an allowlist; `ConfigSection` writes HTML in PHP like the other suite sections).

## 0.1.0-rc12 — 2026-11-16 (release candidate)

grcmanager **2.53.0** (adds an entity to risks, issue #536) is tested, and `risk_sync` follows it.

- `Guards::TESTED_GRCMANAGER` adds `2.53.0`. Zip SHA-256 `722d7aa3…b55f`. `RiskIndicatorValue`, `KriAlert` and the base classes are unchanged; `RiskIndicator` and `Risk` only gain entity filtering. The KRI path is untouched.
- **Entity follows the source risk (one way).** From 2.53 a grcmanager risk has `entities_id` and `is_recursive`. Without this change a created risk landed in the root entity from cron but in the admin's active entity from "Run now" (RR-28 from entity 2 landed in entity 1), so where a risk appeared depended on who ran the sync. `risk_sync` now sends the Risk Register risk's `entities_id` and `is_recursive`, only when the grcmanager column exists, so 2.40.0 to 2.52.0 behave as before. Moving a risk between entities in Risk Register moves the grcmanager risk on the next run. Existing links are updated once on the first run (the one-way hash changes).
- A "Run now" by a session whose active entities do not include the source risk's entity is refused by grcmanager; the risk is counted as failed and the next cron run (no session, no filter) creates it. Super-Admin on all entities is not affected.
- grcmanager's own 2.53 migration puts existing grcmanager risks in the root entity; after the first run bridged risks sit in their source entities.
- Staging 2 (grcmanager 2.53.0): all five mappings give the same values as on 2.52.0; two-way risk sync both directions OK; new tests for the entity fields (39 checks in `risk_sync_test`).

## Unreleased

Documentation only (decision of 2026-11-16, option A; no code change, no version bump):

- New `README.md`. It states that risks created by `risk_sync` are governed in Risk Register, and that grcmanager 2.50.0 "Consistency checks" will flag them on four rules by design: `risk_without_owner`, `risk_review_overdue`, `risk_without_decision`, `risk_accepted_without_approval`. Owner (group not mapped to a user), `review_date` (drives reminder mails) and signed acceptance are intentionally not sent.

## 0.1.0-rc11 — 2026-11-16 (release candidate)

`Guards::TESTED_GRCMANAGER` adds `2.52.0` (upstream released 2.47.0 to 2.52.0 on 2026-11-15/16). No other code change.

- Release zip SHA-256 `186d32e5…76de`. `RiskIndicator`, `RiskIndicatorValue`, `KriAlert` and `Risk` differ from 2.46.0 only by the base-class namespace (`Compatibility` renamed `Compat`; all base classes are otherwise identical, the old namespace stays as an alias for one version). grcbridge uses neither namespace directly.
- Staging 2 (grcmanager 2.52.0): all five mappings give the same values as on 2.46.0 (backup 100.00 instead of 75.00 only because the fake backup aged past its RPO); two-way risk sync both directions OK; the guard skipped every mapping until 2.52.0 was listed.
- Known interaction, no code change: grcmanager 2.50.0 "Consistency checks" flag the risks created by `risk_sync` (no owner, no review date, High risk without a treatment decision, accepted without signed acceptance). See the hub entry.

## 0.1.0-rc10 — 2026-11-15 (release candidate)

`Guards::TESTED_RISKREGISTER` adds `2.2.0` (riskregister final, tag `riskregister-v2.2.0`). No other code change.

- Diff `riskregister-v2.1.1..v2.2.0`: the risk table, `GrcLink` and `Risk::update()` behaviour are unchanged for our fields; `Risk` now refuses a blank `code` (an unrelated edit, which is all `RegisterWriter` sends, is not blocked), and the Tools ICT asset sections are new.
- Staging 2 (riskregister 2.2.0 + grcmanager 2.46.0 + this build): a riskregister edit reached grcmanager and a grcmanager edit reached riskregister, as on 2.1.1; the guard skipped the sync (nothing written) until 2.2.0 was listed.

## 0.1.0-rc9 — 2026-11-15 (release candidate)

`Guards::TESTED_RISKREGISTER` adds `2.1.1` (riskregister final, tag `riskregister-v2.1.1`). No other code change.

- riskregister 2.1.1 vs the 2.1.0 tree: `Risk::update()` and the risk table are unchanged; the new `GrcLink` class only SELECTs `glpi_plugin_grcbridge_risklinks` (`riskregister_risks_id`, `grcmanager_risks_id`, `state`) to show "Also in GRC Manager" on the risk form, so those link columns must stay as they are.
- Staging 2 (riskregister 2.1.1 + grcmanager 2.46.0 + this build): `GrcLink` reads the links (active, gone); a riskregister edit flows to grcmanager (title with the `[RR-id]` prefix) and a grcmanager edit flows back; the expected refused close is still reported as failed and retried.
- backupinfo `0.5.1` (final, production target) re-run on staging: `backup_unprotected_pct` = 75.00, same as with `0.5.1-rc2`. `0.5.2-rc1` is not added; only its final will be, after a test.

## 0.1.0-rc8 — 2026-11-15 (release candidate)

`Guards::TESTED_GRCMANAGER` adds `2.46.0` (upstream released 2.41.0 to 2.46.0 on 2026-11-13/14). No other change.

- Checked against the release zip (SHA-256 `d8889eba…59a8`): `RiskIndicator`, `RiskIndicatorValue` and `KriAlert` are byte-identical to 2.40.0; `Risk` only gains an `external_ref` column/field (CSV import, additive).
- Re-run on staging after the grcmanager upgrade: all five mappings give the same values as on 2.40.0 (sac 15.79, nvd 228, backup 75.00, drill 2, risk_sync links unchanged, same expected refused close).
- grcmanager 2.46.0 can import/export its own risk register as CSV. It does not touch the `risk_sync` link (the bridge keys on its own link table, not `external_ref`).

## 0.1.0-rc7 — 2026-11-14 (release candidate)

Two more one-way KRI sources (approved by the orchestrator and the user, 2026-11-14), both reading the
source plugin's own tables or public API, read-only:

- `backup_unprotected_pct`: % of mandatory-backup Computers with no current backup. Uses backupinfo's
  `Policy::mandatoryIds()`, `DbObjectStore::matched()`, `Rpo::fromConfig()` and `Policy::countCoverage()` (the
  Coverage page's own rule, without the session entity filter); deleted/template Computers excluded.
  An empty policy list writes nothing (skipped). Unit `%`, higher is worse.
- `drill_overdue_actions`: number of overdue DR-drill improvement actions, with drillreport's own
  ActionFollowup definition (date_due before today, status open/in_progress, drill not deleted).
  Higher is worse; 0 is written (a real value).
- Guards: backupinfo `0.5.1-rc2` and `0.5.1` (the two differ only in the version string and changelog),
  drillreport `1.0.0`. Seeded inactive and unmapped on install and on upgrade; an admin maps each to a
  manual KRI like the others.

## 0.1.0-rc6 — 2026-11-14 (release candidate)

`risk_sync` is now a real two-way sync (user decision: same risk, same source). It replaces the rc5
one-way rule for these fields; everything else in rc5 stands.

- Two-way fields: title, treatment, status (open / in treatment / closed), owner. The sync keeps the
  last synced value of each (`base_json` on the link, added by the upgrade) and compares both sides to it:
  only one side changed = it flows to the other; both changed = the side whose risk row was modified
  later wins (tie: riskregister); the link row says which fields conflicted.
- One-way riskregister -> grcmanager: description, category, rating, residual (the 5x5 and 4x4 scales
  cannot be mapped back). grcmanager's justification, acceptance, treatment actions and review date are
  never touched, and `review_date` is not synced either way (it drives reminder mails).
- A status one side cannot express (riskregister "Treated", grcmanager "accepted") is left alone.
- Writes into riskregister go through its own `Risk::update()` (`RegisterWriter`), never raw SQL.
- Closing in riskregister a risk grcmanager refuses to close (Mitigate/Transfer without a treatment
  action) is reported as failed on the link and retried every run until the action exists.
- The first run after upgrading rc5 has no base: where the sides differ, the later edit wins.

## 0.1.0-rc5 — 2026-11-14 (release candidate)

New third source **`risk_sync`**: Risk Register risks are created in grcmanager and kept in step.
grcmanager is not modified; every write goes through `Risk::add()` / `update()` (Writer), which also
computes grcmanager's score and level.

- Ownership by field. The bridge sends only title (`[RR-<id>] name`), description, category,
  probability/impact and residual. Never sent: treatment, justification, acceptance, treatment actions,
  `review_date` (it drives grcmanager's reminder mails), status (except closing). A hash of the owned
  fields is kept per link, so an admin's edit of an owned field survives until the source risk changes.
- Scale: Risk Register 5x5 is mapped to grcmanager 4x4 so the level grcmanager computes equals the
  Risk Register level in all 25 cells. Labels are approximate; the description holds the true
  likelihood x impact = score. The grcmanager `computed_score` therefore differs from the Risk Register score.
- Link/note: the grcmanager description names the source and carries the link to the Risk Register risk.
- A risk closed or deleted at source is closed in grcmanager (never deleted); reopened at source reopens it.
  If grcmanager refuses to close (a mitigated/transferred risk needs a treatment action) it retries next run.
  A risk the admin deletes in grcmanager is recorded as `gone` and never recreated.
- Table `glpi_plugin_grcbridge_risklinks` (created on upgrade, kept on uninstall); mapping row `risk_sync`,
  inactive until an admin ticks Active. Guards: riskregister 2.1.0 + grcmanager 2.40.0, classes present.
- Not built: asset links (`linked_items_*`), per-entity filtering (grcmanager has no entity column),
  a link back inside Risk Register (that is riskregister's code).

## 0.1.0-rc4 — 2026-11-14 (release candidate)

- `Guards::TESTED_NVD` adds `2.7.0` (the version running on the production VM). Re-run on staging
  against the real nvd 2.7.0 tree: cron value equals the read-only prototype (228 pairs, 127 distinct
  CVEs, 7 hosts resolved, 4 without CPE). The lower resolve rate than on 2.7.1-rc1 (9 resolved, 568
  pairs) is nvd 2.7.0's own Windows Server 2012 R2 classification gap, not a bridge difference.

## 0.1.0-rc3 — 2026-11-14 (release candidate)

- Settings stay where production has them: Setup > ICT Tools (shared ConfigTab page).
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

Settings (Setup > ICT Tools > GRC Bridge): per mapping a KRI dropdown (manual, active KRIs only),
Active, **Save** and **Run now**. Both buttons need UPDATE on `plugin_grcbridge_config`; READ shows
the page without buttons. Save validates the KRI server-side and forces Active off when no KRI is chosen.

Guard state, last run/status/value/message are tracked in `glpi_plugin_grcbridge_mappings`.
Uninstall keeps the table; reinstall reuses it.
