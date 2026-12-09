# Threat model and verified readiness: Scheduling & Enquiries Manager

Plugin: `titan-zero-trades-front-desk` (folder and slug). Covers issue #334, which carries the open work from #263 and #7 and #8.
Recorded 2026-11-23 on branch `b14/issue-334-session-switch`. This is an engineering record. It does not claim WordPress.org review or approval.

## 1. What is protected

- Booking rows: customer name, contact details, notes, and the appointments themselves.
- Customer links: cancellation and reschedule links, and the portal sign-in links.
- Portal sessions: a signed-in client can see only their own bookings.
- Staff actions: changing bookings, settings, staff access and exports.
- Tenant data: each company's calendars, bookings and queue rows, kept apart by company id.
- Secrets: the missed-call inbound secret and the hosted AI key, held server side.

## 2. Who can reach the plugin

- Anonymous visitors: booking page, enquiry form, cancellation and reschedule links, portal sign-in.
- Customers with a link or a signed-in portal session.
- Logged-in WordPress users: staff, administrators and subscribers.
- Outside systems: signed missed-call and SMS callbacks, and the hosted AI service (only with consent).

## 3. Main threats and the control for each

- Forged or replayed customer link. Control: HMAC token bound to the booking version and an expiry (14 days for cancellation). A change to the booking makes an old link stop working. Tests: B13 in `customer-cancel-http-tests.sh`, and the token checks in `wp-runtime-tests.php`.
- Cancelling or changing a booking without a form post. Control: GET only shows the form. POST needs a nonce tied to the booking id and a confirmation button. Tests: B13 (400 without confirmation, 403 with a forged nonce).
- Replay of a confirmed cancel. Control: the stored booking changes, so the link no longer matches. Test: B13 replay returns 404 and stages no second event.
- Portal session switching and session reuse. Control: a link sign-in ends the session already held in that browser. Sessions last 2 hours. Sign-out deletes the session. Tests: `portal-session-switch-tests.php` (P1 to P10).
- One client reading another client's bookings. Control: bookings are read by the session email and company only. Tests: P9 and P10 in `portal-session-switch-tests.php`.
- Cross-tenant access. Control: company id is checked on every read and on every queued customer event. Tests: P2 (other-company session), and the tenant checks in `security-runtime-tests.php`.
- Brute force on sign-in. Control: a per-address window and a per-email throttle (`class-tzfd-client-portal.php`). Not re-tested in this round.
- Forged signed requests (missed-call, SMS). Control: signed-request check, with replay refused. Tests: `runtime-tests.php` and `http-auth-tests.sh`, including the concurrent replay test.
- Replayed signed webhook (Twilio, telephony, messaging, missed-call). Control: one atomic claim per signature before any write. A replay is answered 200 with `replayed: true` and writes nothing. A failed write releases the claim so the provider's retry is processed. Tests: `tests/security/replay-claim-tests.php`, `twilio-status-replay-concurrency-test.sh`, `http-auth-tests.sh`.
- Unauthenticated admin actions and REST routes. Control: capability and nonce checks in every admin-post handler, and a `permission_callback` on every REST route. Tests: `http-auth-tests.sh` (anonymous, invalid nonce, subscriber refusals).
- Delegated calendar access widening a user's rights. Control: a calendar's delegated list never opens a screen or record on its own; `tz_fd_access` is required. Tests: `tests/security/delegated-calendar-tests.php`, `delegated-calendar-capability-test.sh`.
- Refusal reported as a server error. Control: every refused capability check sends 403 through `wp_die( ..., array( 'response' => 403 ) )`. Tests: `tests/security/refusal-status-tests.php`, `http-auth-tests.sh` (FAQ screens and handlers).
- Overselling a slot. Control: a per-calendar capacity lock and a re-check before the write. Tests: the lock primitives A4 to A17 pass. The full public-form run (A18) is still open.
- Data exposure on uninstall. Control: data is kept unless the owner opts in. Tests: F1 to F3 pass. F4 (opt-in wipe) runs in its own process through `uninstall-wipe-check.php`.
- Downgrade or upgrade breaking bookings. Control: the upgrade and downgrade script. Tests: see section 5.
- Hosted AI leaking data. Control: no hosted call without recorded consent. Tests: H6 and the unit suite.

## 4. What this round added

- Session switch ends the older session in the same browser (`open_session`). Logged as a decision, see section 7.
- Customer cancel is now run end to end over HTTP on the disposable site.
- Portal session and booking exposure checks are in the runtime run.

## 5. Verified readiness, 2026-11-23

Each line is a run of the runtime suite on the shared site under `flock /home/claude/team/locks/runtime.lock`. The run logs are kept by the team, not in the repo.

- Single site, WordPress 7.1.4, PHP 8.3.6: 391 passed, 0 failed, 0 gap, 9 skipped.
- Single site, WordPress 6.6 (oldest supported, `Requires at least: 6.6`), PHP 8.3.6: 391 passed, 0 failed, 0 gap, 9 skipped.
- Multisite, WordPress 7.1.5, PHP 8.3.6: 392 passed, 0 failed, 0 gap, 7 skipped.
- Upgrade and downgrade from the 2.0.1 base (`upgrade-from-3.0.128.sh`): 10 passed, 0 failed. Data carry-over is skipped by owner decision (no customers yet).
- HTTP authorization, replay and customer cancel checks: passing in each run above.

## 6. Not verified yet

- PHP 8.1, 8.2 and 8.4. Only PHP 8.3.6 is installed on the test machine, and no other PHP version can be installed from the package manager here.
- Oversell through the public front desk form (A18). The form is rendered by script and needs a security code. The guided booking engine in `class-tzfd-guided-booking.php` is not on any public path.
- Customer reschedule end to end (part of B13).
- Session-switch exposure through the public form, beyond the unit-level checks above.

## 7. Decisions

- 2026-11-23: A new sign-in ends the older session held in the same browser. Reason: session switching must not leave the older session valid. The checklist decision of 2026-11-18 (#263 scan) defines "session-switch" as portal session switching.
- 2026-11-23: The cancel test expects HTTP 404 on a replayed confirmation, not 409. Reason: the link is bound to the booking version, and the cancel changes that version, so the link no longer resolves.
- 2026-11-23: A cancellation by the customer does not send a customer e-mail in the test configuration (no e-mail is captured). Recorded as an observation for the owner, not changed.

## 8. Authorisation review of REST, AJAX, callbacks and admin-post (A20, 2026-12-09)

Issue #389. Full findings with file and line are in `docs/evidence/A20.md`. This section lists the surfaces reviewed and the state after the fixes in this round.

Surfaces reviewed:

- Admin-post: 49 hook lines in the plugin. Six are public (`admin_post_nopriv_`): human handoff, enquiry, customer cancel, customer reschedule, client portal request and client portal sign-out. In the handlers read in full this round, the staff ones check the capability first, then the nonce, and the public ones check a nonce, a honeypot or a signed token before any write. The remaining handlers were checked by search only (see the evidence file, section 1).
- AJAX: no `wp_ajax_` action is registered. Nothing is exposed through admin-ajax.
- REST: 14 routes, each with a `permission_callback`. No route uses `__return_true`. Staff routes need `tz_fd_access` (or `manage_options` for knowledge changes). Signed routes (Twilio status, Twilio call status, telephony call events, messaging replies, missed-call, service contract) verify an HMAC before the callback runs. The cancel-assistant route is public: it checks the guard only, then the booking token in its handler. The guided-booking route is public and checks a `wp_rest` nonce.
- Callbacks: Twilio and telephony replays are claimed once, atomically (see section 3, replay line, and issue #188 in the evidence file).
- Per-calendar access: the delegated list no longer opens any screen or record on its own. The page capability `tz_fd_access` is required (issue #189).
- Refusals: a refused capability check answers 403 (issue #187).

Controls checked and found in place: nonce on every admin POST form; `$wpdb->prepare()` or `%i` placeholders on the queries read (the one query built in a variable is prepared first); constant-time signature comparison (`hash_equals`); upload of pack and CSV files checked with `is_uploaded_file()`, size and extension, then parsed as data and never stored or served.

Known gaps, not changed in this round (see the evidence file for the reasons):

- Upload check is by file extension, not by MIME sniffing. The content is parsed as data only.
- No rate limit on the public guided-booking step and the public cancel-assistant route. Neither makes a remote call.
- Outgoing webhook keeps its version 1 signature, which does not cover the timestamp. Receivers must check the version 2 header.
- The password add-on treats an empty password as no password (by design, documented in code).

## 9. For the owner to review

- Confirm that no e-mail should go to the customer on a self-cancel, or name the template to send.
- Confirm the 14-day cancellation link lifetime and the 2-hour portal session.
