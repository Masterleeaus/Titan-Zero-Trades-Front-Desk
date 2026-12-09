# Readiness report for #364 (data retention, multi-site, downgrade, production readiness)

Date: 2026-12-09. Branch: agent/A18 (base claude/busy-hopper-8oe3b3 at fc1969a). Evidence detail: docs/evidence/A18.md.
Status values follow docs/SUBMISSION-CHECKLIST.md: Done, Partial, Open, Owner decision.

## Result

Not ready for sign-off. The acceptance tests for downgrade pass locally. Two items need an owner decision, and some runtime checks fail on both this base and this branch. Production-readiness sign-off is an owner decision and is not ticked here.

## Item by item

1. Data-retention period and erase scope for the AI connector event log: Owner decision. Code default is 30 days, allowed range 1 to 365 (tests/ai-connector/run-ai-connector-tests.php passes, 127/127). Disclosure still says retention is null until the owner decides. Not decided here.

2. Multi-site: Partial. The runtime suite in multisite mode ran: 614 passed, 5 failed, 1 gap, 8 skipped (the 5 failures are the same on single site). This is one network from the provisioning step, not a tenant matrix. The owner's test matrix (multisite, update and rollback from existing customer data) is still open (#444 item 4).

3. Downgrade acceptance tests: Done locally, with local doubles only. See "Tested downgrade" below.

4. Production-readiness assessment: Owner decision. Not signed off. Open items are in the gap list.

## Tested downgrade

What was tested: downgrade from the paid/agent state to Free in two cases, revoked state and expired cache. Result: downgrade to Free happens, local location rules stay in force, no local feature is disabled, bookings, local rules and privacy exports are kept. Company-scoped rules are refused for another company's booking. A bulk rule change that touches another company's rule is refused, and the stored rules stay as they were. A revoked location grant ends access at once without changing the rules.

Commands and results (run on 2026-12-09):
- php -d error_reporting=-1 tests/unit/test-downgrade-multisite-acceptance.php: 14 passed, 0 failed.
- php tests/ai-services/run-downgrade-journey-tests.php: 19 passed, 0 failed.

Not tested: a real downgrade on a WordPress site with real Central responses. central.titanzero.io is not reachable from this container, and no Central login was tried. The upgrade and downgrade run from 3.0.128 (tests/runtime/upgrade-from-3.0.128.sh) was NOT run here; CI runs it and it needs the 3.0.128 ZIP, which is not in the repo.

## Every unverified gap

Retention and sign-off
- Retention period and erase scope for the AI connector log: Owner decision.
- Production-readiness sign-off: Owner decision.

Runtime (executed and failing on this branch and on the base fc1969a, so not caused by this lane)
- Public booking form does not render its nonce, security code image and sequence (oversell HTTP check, and reschedule HTTP check). Open.
- Outage: a booking.created event is not queued while the webhook endpoint is down (2 checks, webhook called 0 times). Open.
- AI setup review form does not post back to the setup review step. Open.

Runtime (not executed, or a gap)
- Public booking POST with name and email only: not sent, because calendar 1 needs the CAPTCHA answer. Gap. Needs a disposable calendar with CAPTCHA off.
- 10 single-site skips and 8 multisite skips. They include in-suite skips for the HTTP checks that need their own script (for example the HTTP auth checks, covered by tests/runtime/http-auth-tests.sh, not run here) and the uninstall-with-data-drop check (the separate uninstall-wipe check did run and passed). Skips are not passes.
- Upgrade and downgrade from 3.0.128 (tests/runtime/upgrade-from-3.0.128.sh): Open, not run here.
- Clean install from the built ZIP (scripts/build-package.sh): Open, not run here.

Plugin Check (docs/evidence/A18.md section 1)
- 1 ERROR left: "Tested up to" in readme.txt is 7.1, Plugin Check uses 7.2. Open, lead to change.
- 37 WARNING rows left: 19 DirectQuery, 15 NoCaching (own custom tables), 2 PostNotIn_exclude, 1 load_plugin_textdomain. Owner decision on whether to accept these with the reasons in the evidence file or to change the code.

Licence and provenance (docs/evidence/A18.md section 5)
- GPL-2.0 text byte check against gnu.org: Open. Fetch refused by the agent proxy (HTTP 403). Notices say the bytes match; that is not verified.
- includes/class-tzfd-business-knowledge.php says "GPL-2.0-or-later" while the plugin and the notices say GPL-2.0-only. Owner decision (licence statement).
- THIRD-PARTY-NOTICES.txt section 9 names addons/quotes/quotes-pdf.addon.php, which is not shipped. Lead to change.
- The v3.0.128 release commit is not settled (ca912ee in #445, 22dc106 in PR #361; trees differ in 43 files). Owner decision. Manifests exist for both (see A18.md).
- Main manifest (docs/provenance/SHA256SUMS-main-eb7b8bd.txt) not regenerated in this lane. Open.

Hook prefix (#455)
- Renames are in this base (#468). The further owner-applied renames (#497, booking hook tzfd_process_data) are on main, not in this base. Owner decision was applied on main, so nothing is open here. Open for the branch that is merged to release: confirm #497 is in it.

## Lines the lead should change (not edited here)

readme.txt
- Line 11: "Tested up to: 7.1" should be 7.2 once the owner accepts the runtime failures above. Plugin Check ERROR depends on it.
- Line 90: "This is a new plugin, not an upgrade" conflicts with the changelog's version-bump note. Owner decision 1 in docs/SUBMISSION-CHECKLIST.md. Align the FAQ too.
- AI and external-service wording: not checked in this lane (the old "does not use an AI service" lines are no longer in readme.txt on this base). Check against the connector before submission; see owner decision 3 in docs/SUBMISSION-CHECKLIST.md.

changelog.txt (Unreleased section)
- Add: Plugin Check triage on 3.1.0 (52 to 37 WARNING rows, no behaviour change for valid input): sanitised reads, nonce annotations, and the reasons for the rows left.
- Add: provenance manifests for v3.0.128 (ca912ee and 22dc106) and for this branch.

THIRD-PARTY-NOTICES.txt (lead)
- Top "PLUGIN LICENCE" block: "Its bytes match ... gpl-2.0.txt" should say not verified in this lane (fetch refused).
- Same block: "none states or later" is wrong while includes/class-tzfd-business-knowledge.php says GPL-2.0-or-later. Correct after the owner decides that header.
- Section 9: remove or correct the quotes-pdf reference.
- The Cupertino file is named 1.8.20 but holds 1.14.2 (already noted in the notices; keep it).

## Sign-off

Downgrade: tested locally, passes. Multi-site: runtime ran, same 5 failures. Retention: owner decision. Production readiness: owner decision, not signed.
