# CSC-EIS (hge_ml_lara) hub SSO integration

## Intent and why

CSC-EIS (`../hge_ml_lara`, DB `csc_eis`; on-screen name "CSC-EIS", legacy
code name HGE) is a separate Laravel app for Latin Honor and Barangay
Official eligibility verification. It currently has its own local
username/password sign-in, its own brute-force lock, and its own
"re-type your password" step-up checks for sensitive actions.

Its own CLAUDE.md (item 8) already calls for single sign-on with IMIS,
calling it "planned... not designed or built yet," and names what falls
away once it lands: the local sign-in page and its two-round lockout,
plus a redesign of every "type your password again" box, because staff
may end up with no local password at all.

On the IMIS side, this app is already fully registered as Application
#21, "HGE Latin Honor Verification": `hub_connected_at` is set, a feed
URL is configured, and 6 `ApplicationAccess` grants already exist for
it. Its two `ApplicationRole` rows already carry machine codes
`administrator` and `user`, matching CSC-EIS's own role names.
`IMIS_SSO_AUDIENCE` is not a stored setting at all — `HubConnection::
environment()` derives it live from the application's launch URL every
time the `.env` block is shown on Manage Systems → the app → Hub
connection. That URL was stale (`https://hge.cscro8.com/sso`, an old
domain) and has been corrected to `https://spels.cscro8.com/sso` to
match CSC-EIS's real `APP_URL` (2026-12-17). **There is no remaining
IMIS-side task.** The only IMIS-side step is opening that tab to read
off the already-generated block when writing CSC-EIS's `.env`.

This integration is entirely CSC-EIS-side work: it becomes a "Laravel
system under IMIS" exactly like ROOMS, PSED, GAD Corner, JPortal, TRAINS
and PROCTAD already are, each a separate Laravel app that trusts a
one-time token from IMIS instead of running its own credential store.

## Goals

- Staff open CSC-EIS from the IMIS portal/Systems Directory and land
  signed in, with no separate CSC-EIS password for ordinary use.
- CSC-EIS keeps no staff passwords except one break-glass administrator
  account, for when IMIS itself is unreachable.
- A role change or removal in IMIS (the `administrator` / `user`
  ApplicationRole) takes effect the next time the person opens CSC-EIS.
- Signing out of IMIS also ends the person's CSC-EIS session (single
  sign-out, per `docs/sso-logout.md`).
- CSC-EIS's existing authorization (`role:administrator` middleware,
  `User::hasRole()`), audit log, and security-monitoring tables are
  untouched in shape; they just get their `role` from IMIS now instead
  of from a local password form.

## Non-goals

- Not touching HGE/BOE business logic, extraction, review, reports, or
  the security-monitoring rules themselves.
- Not renaming the database, folder, or site address (CSC-EIS's own
  CLAUDE.md item 11 keeps that rename a separate, not-yet-approved step).
- Not building the "Barangay running term" or other domain rules.
- Not changing IMIS's `ApplicationRole` codes or the Hub Connection
  mechanism itself — it already supports this app.

## Anti-goals

- No system where losing connectivity to IMIS locks every CSC-EIS
  administrator out at once — hence the break-glass account (user
  decided: keep one, 2026-12-17).
- No weakening of the existing step-up re-authentication
  (`CredentialVerifier`, `OwnPasswordCheck`, `/confirm-identity`) by
  quietly skipping it for IMIS-linked accounts that have no local
  password — those flows must be redesigned, not bypassed.
- No session that outlives the IMIS session that created it once IMIS
  signals a logout.

## Constraints

- **CSC-EIS's own CLAUDE.md protocol is strict and applies regardless of
  this document's approval**: before any create/change/delete/run inside
  `hge_ml_lara`, a short plain-English summary plus an explicit "yes" in
  chat is required, one yes per summary. This design's approval covers
  IMIS's side and the overall shape; building inside `hge_ml_lara` still
  needs its own per-step confirmations.
- CSC-EIS is a plain Blade + vanilla-JS app, not Inertia — the SSO splash
  page is a Blade view, not an Inertia page (ROOMS's Inertia version is a
  reference for the *logic*, not the view layer).
- **Resolved (2026-12-17):** this server's copy of CSC-EIS is now runnable
  — `composer install` done, `.env` points at the real database
  (`u390694310_spels` on `127.0.0.1`, same data the live site uses), and
  `APP_KEY` is set (freshly generated; the 5 AI keys under `app_settings`
  that were encrypted under the lost old key will need retyping on the
  ADMIN page — accepted by the user, not this work's problem to fix).
- **No test database exists on this host** and the DB user cannot create
  one (shared-hosting restriction, no CREATE privilege). This means: code
  and tests get written and reviewed here, but **the automated test
  suite (`vendor/bin/phpunit`) must not be run against this connection**
  — its `DatabaseTruncation`/`RefreshDatabase` tests would truncate the
  real, live data. Running the suite to verify each task happens on the
  user's Windows/XAMPP machine, which already has its own `csc_eis_test`
  database per `phpunit.xml`.
- Any migration run from this session (`php artisan migrate`) runs
  against the real, live database — each such step needs its own
  plain-English summary and yes, per CSC-EIS's Hard Stops list.
- Audience binding: IMIS binds the SSO token to `host:<host[:port]>`, so
  `IMIS_SSO_AUDIENCE` must match whatever host CSC-EIS is actually reached
  at (`spels.cscro8.com` in production).
- CSC-EIS's current `.env` has `SESSION_DRIVER=file` (its own
  `.env.example` template already defaults to `database`, unused so
  far). The single sign-out contract's reference implementation assumes
  a queryable `sessions` table with an `imis_sid` column — this doesn't
  work against file sessions. **Decided:** switch to `SESSION_DRIVER=
  database` as part of this work (adds Laravel's standard `sessions`
  migration); low-risk, matches the app's own unused template default,
  and avoids inventing a second, bespoke sid-to-session map.

## Approaches considered

1. **Follow the existing hub-SSO recipe exactly** (chosen). CSC-EIS adds
   an `ImisSsoController` (`show` renders a "signing you in" Blade splash
   with the token, `store` redeems it at `POST /api/v1/sso/validate`),
   links by a new nullable unique `users.imis_user_id`, maps
   `role_code` → CSC-EIS's existing `role` column (`administrator` /
   `user`) directly since the codes already match, and adds the
   `/sso/logout` endpoint from `docs/sso-logout.md`. This is the same
   shape every other Laravel hub system uses, so IMIS needs no new code,
   only finishing the Hub Connection step already half-done for
   Application #21.
2. **Directory-API style, no SSO** (rejected). Treat CSC-EIS like ETTS/
   ICT SRTS/CARES — IMIS pushes a staff directory, CSC-EIS keeps its own
   login. Rejected: CSC-EIS's own CLAUDE.md already decided on SSO, and
   keeping local passwords for every staff member is exactly what it
   wants to stop doing.
3. **Custom one-off protocol instead of the standard token exchange**
   (rejected). Nothing about CSC-EIS's needs differs from ROOMS/PSED/GAD
   Corner, so a bespoke mechanism would only add risk and documentation
   debt for no benefit.

## Decided

- **Break-glass**: keep exactly one existing administrator account with
  its local password, for when IMIS can't be reached. **Decided (user,
  2026-12-17): the `admin` account.**
- **Gating, not nulling**: `/login` itself checks the submitted username
  against one configured break-glass username
  (`config('hge.breakglass_username')`) before running the normal
  password check; every other username is refused there and pointed at
  `/sso`. This avoids touching the `password` column's nullability or
  relying on `password_verify()` quietly failing — the other accounts'
  real bcrypt hashes stay in the row (history/audit), simply unreachable
  through the gated route.
- **Role mapping**: `role_code` from IMIS maps 1:1 onto CSC-EIS's
  `role` column (`administrator`, `user`) — no translation table needed,
  since the ApplicationRole codes were already set to match. A null
  `role_code` (person has no `ApplicationAccess` grant for this
  application in IMIS) is refused at sign-in, same as ROOMS's reference
  controller — not silently given a default role.
- **Linking**: by `users.imis_user_id` first, falling back once to an
  existing CSC-EIS account by username (never by email, matching every
  other hub system's rule to avoid silently merging into the wrong
  account), then creating a new row on first sign-in. **Carve-out:** the
  username-fallback match explicitly skips the designated break-glass
  account, so an IMIS user who happens to share that username can never
  take it over or have it silently re-roled.
- **Step-up boxes, interim behavior** (the full redesign stays a
  follow-up, per CLAUDE.md item 8(c)): `CredentialVerifier`,
  `OwnPasswordCheck`, and `ConfirmIdentityController` are untouched by
  this pass — they already check the signed-in person's own stored
  password hash, which has nothing to do with how they signed in.
  Gating `/login` (not nulling passwords) means these keep working
  exactly as today for anyone who still remembers their old CSC-EIS
  password; a converted administrator who doesn't gets the existing
  "your password is incorrect" response, same as always. **This is a
  known, visible limitation carried forward, not a new failure mode**:
  no code changes here, and the real fix (letting these re-confirm
  through IMIS instead of a local password) stays the follow-up design
  CLAUDE.md item 8(c) already calls for.

## What's left to the builder

- **IMIS side**: none. Application #21 is already fully hub-connected
  (verified: `hub_connected_at` set, `ApplicationRole` codes match,
  6 `ApplicationAccess` grants exist, and `hub_connected_at` alone is
  what gates token issuance — `SSO_HUB_HOSTS` is a separate,
  legacy-PHP-only mechanism and does not need CSC-EIS's host added).
  Before cutover, confirm every staff member who should reach CSC-EIS
  already has an `ApplicationAccess` grant for it in IMIS — anyone
  without one is refused at first SSO sign-in with no local fallback.
- **CSC-EIS side** (each step needs its own plain-English summary + yes,
  per its CLAUDE.md):
  - Migration: add nullable unique `imis_user_id` (bigint) to `users`;
    switch `SESSION_DRIVER` to `database` and add the standard
    `sessions` table migration.
  - `config/services.php`: `imis.sso_url`, `imis.audience`,
    `imis.portal_url`, `imis.asset_origin`; `config/hge.php`:
    `breakglass_username`.
  - `App\Http\Controllers\Auth\ImisSsoController` (`show`/`store`),
    modeled on `../rooms/app/Http/Controllers/Auth/ImisSsoController.php`
    but rendering a Blade view, not Inertia; refuses a null `role_code`.
  - `/sso` route (guest) as the normal entry point; `/login` stays but
    is gated to the break-glass username only.
  - `/sso/logout` route (no CSRF, no session-auth middleware), storing
    `imis_sid` on the (now database-backed) session per
    `docs/sso-logout.md`'s reference implementation.
  - `config('hge.breakglass_username')` defaults to `admin`.
  - Update CSC-EIS's own CLAUDE.md (item 8) once built, per its own
    "write a report" rule.
