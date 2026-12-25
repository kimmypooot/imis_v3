# CSC-EIS hub SSO integration Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** CSC-EIS (`../hge_ml_lara`) signs staff in through IMIS's hub SSO instead of its own password form, keeping exactly one local break-glass administrator account.

**Architecture:** Add an `ImisSsoController` (`show`/`store`) that redeems IMIS's one-time token at `POST /api/v1/sso/validate`, links/creates a `users` row by a new `imis_user_id` column, and maps `role_code` directly onto the existing `role` ENUM. Gate the existing `/login` route to one configured break-glass username. Add `/sso/logout` for single sign-out, which needs database-backed sessions (switching from `file`).

**Tech Stack:** Laravel 12, PHP 8.4, Blade + vanilla JS (no Inertia), MySQL, PHPUnit.

**Spec:** `docs/superpowers/specs/2026-12-17-hge-ml-lara-hub-sso-design.md`

## Global Constraints

- All work happens inside `hge_ml_lara`, which has its own strict protocol: before any create/change/delete/run there, give a short plain-English summary and wait for an explicit yes — one yes per summary. This applies to every task below, independent of this plan's approval.
- **Do not run `vendor/bin/phpunit` (or any test) against this server's live connection.** This session's `.env` points at the real database (`u390694310_spels`) and there is no test database on this host. Write and self-review every test; the user runs the suite on the Windows/XAMPP machine (which has its own `csc_eis_test`) to get real pass/fail.
- `php artisan migrate` run from this session runs against the real, live database — each migration-running step needs its own explicit yes (CLAUDE.md Hard Stop).
- No Inertia: the SSO splash is a Blade view styled like `resources/views/auth/login.blade.php` / `resources/views/human_check.blade.php` (same `auth-glass-card`, CSP nonce on inline scripts, no inline event handlers).
- `CredentialVerifier`, `OwnPasswordCheck`, and `ConfirmIdentityController` are **not modified** — they keep checking the signed-in person's own stored hash, unaffected by how sign-in happened.
- Break-glass username is `admin` in production (`config('hge.breakglass_username')`, default from `HGE_BREAKGLASS_USERNAME`), and `tester` in the test environment (`phpunit.xml`), chosen to match `TestCase::makeUser()`'s default username so the large majority of existing login-flow tests keep passing unchanged.
- `role_code` from IMIS maps 1:1 onto `users.role` (`administrator`, `user` — the only two values the ENUM allows); anything else is refused.

## Review Focus

- A null `role_code` (person has no CSC-EIS `ApplicationAccess` grant in IMIS) must refuse sign-in with a clear message, not create an unrolled account or default to `user`.
- An IMIS username that collides with an *existing* CSC-EIS username must link to that existing row — except when that row is the designated break-glass account, which must never be silently taken over or re-roled.
- A disabled CSC-EIS account signing in via SSO must be refused with a clear message, not briefly authenticated then bounced by `EnforceSessionRules` on the next request.
- `/login` must keep refusing a non-breakglass username even when the password is correct (not just when it's wrong) — the whole point of gating.
- `/sso/logout`'s `sid` lookup must tolerate an unknown or already-ended `sid` without error (per `docs/sso-logout.md`), and must never be reachable through the normal CSRF-protected session flow (server-to-server only).

---

## Task 1: Config, schema, and environment groundwork

**Files:**
- Modify: `config/hge.php`
- Modify: `config/services.php`
- Create: `database/migrations/2026_12_17_000001_add_imis_user_id_to_users_table.php`
- Create: `database/migrations/2026_12_17_000002_create_sessions_table.php`
- Modify: `app/Models/User.php`
- Modify: `.env`, `.env.example`, `.env.production.example`, `.env.e2e`
- Modify: `phpunit.xml`

**Interfaces:**
- Produces: `config('hge.breakglass_username')` (string), `config('services.imis.sso_url')`, `config('services.imis.audience')`, `config('services.imis.portal_url')`, `config('services.imis.asset_origin')` (all string|null); `users.imis_user_id` (nullable unique unsigned bigint); `sessions` table with Laravel's standard columns plus nullable `imis_sid` char(64), indexed.

- [ ] **Step 1: Plain-English summary + yes**

Before creating/editing anything in this task: summarize (what/why/touches/risk/question) per `hge_ml_lara`'s protocol — this task only adds config keys, two additive migrations, and env file edits; nothing destructive, no data touched yet. Wait for yes.

- [ ] **Step 2: Add `breakglass_username` to `config/hge.php`**

```php
'breakglass_username' => env('HGE_BREAKGLASS_USERNAME', 'admin'),
```

- [ ] **Step 3: Add the `imis` block to `config/services.php`**

```php
'imis' => [
    'sso_url' => env('IMIS_SSO_URL'),
    'audience' => env('IMIS_SSO_AUDIENCE'),
    'portal_url' => env('IMIS_PORTAL_URL'),
    'asset_origin' => env('IMIS_ASSET_ORIGIN'),
],
```

- [ ] **Step 4: Write migration `add_imis_user_id_to_users_table`**

Adds `imis_user_id` as `$table->unsignedBigInteger('imis_user_id')->nullable()->unique()->after('id');`. `down()` drops it. No guard needed (unlike the baseline migration) — this table already exists everywhere and the column is genuinely new.

- [ ] **Step 5: Write migration `create_sessions_table`**

Laravel's standard `sessions` table (`id` string primary, `user_id` nullable foreign-id indexed, `ip_address` nullable string(45), `user_agent` nullable text, `payload` longText, `last_activity` integer indexed) plus `$table->char('imis_sid', 64)->nullable()->index();`. This table does not exist yet on this install (session driver has always been `file`), so no guard against an existing table is needed.

- [ ] **Step 6: Add `imis_user_id` to `User::$fillable`**

`App\Models\User::$fillable` gains `'imis_user_id'`.

- [ ] **Step 7: Update env files**

In `.env`: add `SESSION_DRIVER=database` (replacing `file`), and a new block:
```
IMIS_SSO_URL=https://<imis APP_URL>/api/v1/sso/validate
IMIS_SSO_AUDIENCE=spels.cscro8.com
IMIS_PORTAL_URL=https://<imis APP_URL>
IMIS_ASSET_ORIGIN=https://<imis APP_URL>
HGE_BREAKGLASS_USERNAME=admin
```
Get the exact IMIS origin from Manage Systems → Application #21 → Hub connection's generated `.env` block (now that its URL is corrected) rather than guessing. Mirror the same additions (with placeholder/example values) into `.env.example` and `.env.production.example`. In `.env.e2e`, add `HGE_BREAKGLASS_USERNAME=admin` and leave `SESSION_DRIVER=file` as-is (E2E's own session needs are unaffected by this change; database sessions are not required for Playwright runs unless a later task's tests need them — none do).

- [ ] **Step 8: Add the test-environment override to `phpunit.xml`**

Add `<env name="HGE_BREAKGLASS_USERNAME" value="tester"/>` next to the other `<env>` entries. This is what keeps the existing test suite passing (see Task 3).

- [ ] **Step 9: Self-review the diff**

Re-read every changed file; confirm no other `config/services.php` or `config/hge.php` key was disturbed, and that `.env`'s existing values (DB, APP_KEY, etc., already fixed earlier in this session) are untouched outside the lines this step adds.

- [ ] **Step 10: Commit is deferred**

This project is "uncommitted by the user's choice" per its own CLAUDE.md (git log shows no commits during the Laravel conversion) — do not run `git add`/`git commit` unless the user asks for it later. Skip the usual commit step for every task in this plan.

---

## Task 2: Extract `SessionStarter` (shared sign-in session setup)

**Files:**
- Create: `app/Services/SessionStarter.php`
- Modify: `app/Http/Controllers/Auth/LoginController.php`

**Interfaces:**
- Consumes: `App\Models\User`, `App\Http\Middleware\EnforceSessionRules::passwordFingerprint(User): string`, `App\Services\SecurityMonitor::available()/agentHash()/rememberOrigin()/record()`.
- Produces: `App\Services\SessionStarter::begin(Request $request, User $user): void` — regenerates the session, clears human-check session keys, sets `last_activity` and `password_fingerprint`, and runs the "new browser/place" origin watch. Task 4's `ImisSsoController` will call this too.

- [ ] **Step 1: Plain-English summary + yes**

This step only moves existing code between two files; it changes no behavior. Confirm before editing.

- [ ] **Step 2: Create `SessionStarter::begin()`**

Move `LoginController`'s `watchOrigin()` private method body into a private `SessionStarter::watchOrigin()`, and move the four lines currently in `LoginController::store()` (`$request->session()->regenerate()`, the `forget(['human_check_user', 'human_check_intended'])`, `put('last_activity', ...)`, `put('password_fingerprint', ...)`) plus the `watchOrigin()` call into `SessionStarter::begin(Request $request, User $user): void`. Exact same logic, new home.

- [ ] **Step 3: Update `LoginController::store()`**

Replace the moved lines with `SessionStarter::begin($request, $user);` right after `Auth::login($user);`. Remove the now-unused `watchOrigin()` method and the now-unused `use App\Services\SecurityMonitor;`, `use App\Http\Middleware\EnforceSessionRules;`, and `use Illuminate\Support\Facades\Log;` imports from `LoginController` (all three were only used inside the code that moved).

- [ ] **Step 4: Self-check**

Diff `LoginController.php` before/after: confirm the only behavioral surface is the extraction (no logic changed, no import left dangling, no import missing). Ask the user to run `vendor/bin/phpunit tests/Feature/AuthTest.php tests/Feature/SecurityMonitorTest.php` on their machine to confirm nothing broke (these are the files exercising `watchOrigin`'s effects); note this in your handoff rather than claiming it passes.

---

## Task 3: Gate `/login` to the break-glass username

**Files:**
- Modify: `app/Http/Controllers/Auth/LoginController.php`
- Modify: `tests/Feature/AuditRun3FixesTest.php`

**Interfaces:**
- Consumes: `config('hge.breakglass_username')`.
- Produces: `LoginController::attempt()` now returns `null` (treated as any other failed attempt — same lock/rate-limit path) when the verified user's username isn't the configured break-glass username.

- [ ] **Step 1: Plain-English summary + yes**

What: after this, typing the right password for any account except one configured name no longer signs you in at `/login` — everyone else must come in through `/sso`. Why: matches the design decision to keep exactly one local-password fallback account. Touches: only this one method's behavior; no data changes. Risk: this is the whole point of the change, not a side effect — flag plainly that every other local account becomes unable to sign in via `/login` starting now, even knowing its password. Confirm before editing.

- [ ] **Step 2: Write the failing test** (in a new `tests/Feature/Auth/LoginGateTest.php`)

```php
class LoginGateTest extends TestCase
{
    use DatabaseTruncation;

    public function test_a_non_breakglass_username_is_refused_even_with_the_right_password(): void
    {
        config(['hge.breakglass_username' => 'admin']);
        $this->makeUser('someoneelse', 'Secret-pass-1');

        $this->post('/login', ['username' => 'someoneelse', 'password' => 'Secret-pass-1'])
            ->assertStatus(401)->assertSee('INVALID USERNAME OR PASSWORD.');
        $this->assertGuest();
    }

    public function test_the_breakglass_username_still_signs_in(): void
    {
        config(['hge.breakglass_username' => 'admin']);
        $this->makeUser('admin', 'Secret-pass-1', 'administrator');

        $this->post('/login', ['username' => 'admin', 'password' => 'Secret-pass-1'])
            ->assertRedirect(route('dashboard'));
    }
}
```

- [ ] **Step 3: Note expected failure (cannot run here)**

Cannot run `vendor/bin/phpunit` against the live DB in this session (Global Constraints). State plainly that this step is unverified locally; the user confirms on Windows.

- [ ] **Step 4: Implement the gate**

```php
private function attempt(string $username, string $password): ?User
{
    $user = CredentialVerifier::verify($username, $password);

    return ($user !== null && $user->username === config('hge.breakglass_username')) ? $user : null;
}
```

- [ ] **Step 5: Fix the one existing test that logs in as a non-breakglass username expecting success**

In `tests/Feature/AuditRun3FixesTest::test_an_ordinary_username_still_signs_in()`, change the signed-in username from `'plain'` to a freshly made `'tester'` user (matching the `phpunit.xml` test override from Task 1 Step 8), e.g.:
```php
$this->makeUser('tester', 'Secret-pass-1');
$this->post('/login', ['username' => 'tester', 'password' => 'Secret-pass-1'])->assertRedirect(route('dashboard'));
```
No other existing test needs a change: every other `/login`-success assertion in the suite already uses the default `TestCase::makeUser()` username `'tester'`, which the Task 1 Step 8 override makes the test-environment's break-glass account.

- [ ] **Step 6: Self-review against the whole suite**

Re-grep `grep -rn "post('/login'" tests/` (done already during planning — results: `SecurityMonitorTest.php`, `AuditRun3FixesTest.php`, `SecurityAuditFixesTest.php`, `AuthTest.php`, `LoginLockTest.php`). Confirm by reading: every success-expecting call uses username `tester`; every other call either expects a failure/lock status already (unaffected by the gate) or was just fixed in Step 5. Ask the user to run the full suite on Windows to confirm.

---

## Task 4: `ImisSsoController` and the `/sso` splash

**Files:**
- Create: `app/Http/Controllers/Auth/ImisSsoController.php`
- Create: `resources/views/auth/sso.blade.php`
- Modify: `routes/web.php`
- Create: `tests/Feature/Auth/ImisSsoTest.php`

**Interfaces:**
- Consumes: `App\Services\SessionStarter::begin()` (Task 2), `App\Services\ActivityLogger::log(?int, string, ?string)`, `config('services.imis.*')`, `config('hge.breakglass_username')`.
- Produces: `GET /sso` (name `sso`), `POST /sso` (name `sso.store`). On success: authenticated session, redirect to `route('dashboard')`.

- [ ] **Step 1: Plain-English summary + yes**

What: add the page IMIS sends staff to, and the logic that reads IMIS's answer and signs them in. Why: this is the core of the SSO feature. Touches: two new files, one new route group; no existing page's behavior changes. Risk: none to existing data — new accounts are created only when a real IMIS-redeemed token names someone not already linked. Confirm before creating.

- [ ] **Step 2: Write the failing tests**

```php
class ImisSsoTest extends TestCase
{
    use DatabaseTruncation;

    private const VALIDATE_URL = 'http://imis.test/api/v1/sso/validate';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.imis.sso_url' => self::VALIDATE_URL, 'services.imis.audience' => 'eis.test']);
    }

    private function fakeImis(array $overrides = []): void
    {
        Http::fake([self::VALIDATE_URL => Http::response(['success' => true, 'user' => array_merge([
            'id' => 42, 'username' => 'jamorden', 'fname' => 'Juan', 'lname' => 'Amorden',
            'email' => 'juan@example.com', 'role_code' => 'user', 'position' => 'HR Specialist I', 'sid' => null,
        ], $overrides)])]);
    }

    public function test_a_valid_token_creates_the_account_and_signs_in(): void
    {
        $this->fakeImis();
        $this->post('/sso', ['sso_token' => 'abc123'])->assertRedirect(route('dashboard'));

        $user = User::sole();
        $this->assertAuthenticatedAs($user);
        $this->assertSame(42, $user->imis_user_id);
        $this->assertSame('user', $user->role);
        $this->assertSame(1, DB::table('activity_log')->where('user_id', $user->id)->where('action', 'login')->count());
    }

    public function test_a_returning_user_gets_the_role_imis_holds_now(): void
    {
        $existing = $this->makeUser('jamorden', 'Secret-pass-1', 'user');
        $existing->update(['imis_user_id' => 42]);
        $this->fakeImis(['role_code' => 'administrator']);

        $this->post('/sso', ['sso_token' => 'abc123'])->assertRedirect(route('dashboard'));
        $this->assertSame('administrator', $existing->fresh()->role);
        $this->assertSame(1, User::count());
    }

    public function test_a_null_role_code_is_refused(): void
    {
        $this->fakeImis(['role_code' => null]);
        $this->post('/sso', ['sso_token' => 'abc123'])->assertRedirect(route('login'))->assertSessionHas('error');
        $this->assertGuest();
        $this->assertSame(0, User::count());
    }

    public function test_an_unknown_role_code_is_refused(): void
    {
        $this->fakeImis(['role_code' => 'something-else']);
        $this->post('/sso', ['sso_token' => 'abc123'])->assertRedirect(route('login'))->assertSessionHas('error');
        $this->assertGuest();
    }

    public function test_a_disabled_local_account_is_refused(): void
    {
        $existing = $this->makeUser('jamorden', 'Secret-pass-1', 'user', 'disabled');
        $existing->update(['imis_user_id' => 42]);
        $this->fakeImis();

        $this->post('/sso', ['sso_token' => 'abc123'])->assertRedirect(route('login'))->assertSessionHas('error');
        $this->assertGuest();
    }

    public function test_an_imis_username_cannot_take_over_the_breakglass_account(): void
    {
        config(['hge.breakglass_username' => 'jamorden']);
        $breakglass = $this->makeUser('jamorden', 'Secret-pass-1', 'administrator');
        $this->fakeImis();

        $this->post('/sso', ['sso_token' => 'abc123'])->assertRedirect(route('login'))->assertSessionHas('error');
        $this->assertGuest();
        $this->assertNull($breakglass->fresh()->imis_user_id);
    }

    public function test_an_unreachable_imis_is_refused(): void
    {
        Http::fake(fn () => throw new \Illuminate\Http\Client\ConnectionException('timed out'));
        $this->post('/sso', ['sso_token' => 'abc123'])->assertRedirect(route('login'))->assertSessionHas('error');
        $this->assertGuest();
    }

    public function test_the_splash_page_shows_with_the_token(): void
    {
        config(['services.imis.sso_url' => self::VALIDATE_URL]);
        $this->get('/sso?sso_token=abc123')->assertOk()->assertSee('abc123');
    }

    public function test_sso_is_off_when_no_imis_url_is_set(): void
    {
        config(['services.imis.sso_url' => null]);
        $this->get('/sso?sso_token=abc123')->assertRedirect(route('login'));
    }
}
```

- [ ] **Step 3: Note expected failure (cannot run here)** — same note as Task 3 Step 3.

- [ ] **Step 4: Implement `ImisSsoController`**

Model directly on `../rooms/app/Http/Controllers/Auth/ImisSsoController.php`'s `show()`/`store()`/`refuse()` shape (already reviewed), with these CSC-EIS-specific differences:
- `show()` returns `view('auth.sso', ['token' => $token])` instead of an Inertia response.
- Role resolution: `$role = in_array($imis['role_code'] ?? null, ['administrator', 'user'], true) ? $imis['role_code'] : null;` then refuse when `$role === null` (message: `'You have not been given a CSC-EIS role in IMIS. Please contact your administrator.'`).
- Linking: `User::where('imis_user_id', $imis['id'])->first()`; if none, `User::where('username', $imis['username'])->first()`. If that existing row's `username === config('hge.breakglass_username')`, refuse (message: `'Your IMIS account clashes with the local administrator account. Please contact your administrator.'`) rather than linking to it. Otherwise use it, or `new User` when nothing matched.
- Refuse upfront if the resolved existing user is `! isActive()` (message: `'Your account is disabled. Please contact your administrator.'`), before overwriting anything.
- New-row defaults: `'password' => Hash::make(Str::random(40)), 'status' => 'active'` (the `password` column is `NOT NULL`; this value is never meant to be usable — gating in Task 3 and the lack of a real password both keep it that way). Do not set `password`/`status` when updating an *existing* row — only `imis_user_id`, `username`, `name`, `email`, `role`.
- No `photo_url` column exists and none is added — CSC-EIS's Blade pages don't render an avatar; skip storing it (YAGNI).
- After `Auth::login($user)`, call `SessionStarter::begin($request, $user);` then `App\Services\ImisSidStore::remember($request, $imis['sid'] ?? null);` (Task 5) then `ActivityLogger::log($user->id, 'login', 'Signed in via IMIS');`.
- `refuse()` mirrors `LoginController`'s private helper: `redirect()->route('login')->with('error', $message)`.

- [ ] **Step 5: Write `resources/views/auth/sso.blade.php`**

Same shell as `resources/views/auth/login.blade.php` (icon, title block, dark-mode script, `auth-glass-card`), replacing the form with: a short "Signing you in…" message, a hidden `<form method="post" action="{{ route('sso.store') }}" id="sso-form">` containing `@csrf` and `<input type="hidden" name="sso_token" value="{{ $token }}">`, and an inline `<script nonce="{{ csp_nonce() }}">document.getElementById('sso-form').submit();</script>` that submits it on load. No visible button needed — this is a transit page.

- [ ] **Step 6: Add routes**

In `routes/web.php`, add (outside the existing `guest` group, mirroring ROOMS):
```php
Route::middleware('throttle:30,1')->group(function () {
    Route::get('/sso', [ImisSsoController::class, 'show'])->name('sso');
    Route::post('/sso', [ImisSsoController::class, 'store'])->name('sso.store');
});
```

- [ ] **Step 7: Self-review**

Confirm `show()`/`store()` both redirect already-authenticated users to `dashboard` first (matching ROOMS), confirm every `refuse()` path leaves `Auth::check()` false and creates/alters no `users` row, and confirm the new-row `password` is never derivable (random, never logged, never returned).

---

## Task 5: Single sign-out (`/sso/logout`)

**Files:**
- Create: `app/Services/ImisSidStore.php`
- Create: `app/Http/Controllers/Auth/SsoLogoutController.php`
- Modify: `app/Http/Controllers/Auth/ImisSsoController.php`
- Modify: `routes/web.php`
- Create: `tests/Feature/Auth/SsoLogoutTest.php`

**Interfaces:**
- Produces: `App\Services\ImisSidStore::remember(Request $request, ?string $sid): void`. `POST /sso/logout` (no name needed; server-to-server only), request body `{"sid": "<64 chars>"}`, response `{"success": true}`.

- [ ] **Step 1: Plain-English summary + yes**

What: add the address IMIS calls when someone signs out, so CSC-EIS ends its own session for them too. Why: matches every other hub system's sign-out contract. Touches: two new files, one route exempted from the CSRF check (it's called server-to-server, never from a browser form). Risk: none — an unknown or missing `sid` is defined as a no-op, not an error. Confirm before creating.

- [ ] **Step 2: Write the failing tests**

```php
class SsoLogoutTest extends TestCase
{
    use DatabaseTruncation;

    public function test_a_known_sid_ends_that_session(): void
    {
        DB::table('sessions')->insert(['id' => 'sess-1', 'payload' => 'x', 'last_activity' => time(), 'imis_sid' => str_repeat('a', 64)]);

        $this->postJson('/sso/logout', ['sid' => str_repeat('a', 64)])->assertOk()->assertJson(['success' => true]);
        $this->assertDatabaseMissing('sessions', ['id' => 'sess-1']);
    }

    public function test_an_unknown_sid_is_not_an_error(): void
    {
        $this->postJson('/sso/logout', ['sid' => str_repeat('b', 64)])->assertOk()->assertJson(['success' => true]);
    }

    public function test_a_malformed_sid_is_ignored_not_errored(): void
    {
        $this->postJson('/sso/logout', ['sid' => 'too-short'])->assertOk()->assertJson(['success' => true]);
    }

    public function test_the_route_needs_no_csrf_token(): void
    {
        // The test environment's VerifyCsrfToken is disabled by default for postJson(); this proves
        // the route is reachable without a session/auth cookie at all, matching a server-to-server call.
        $this->postJson('/sso/logout', ['sid' => str_repeat('c', 64)])->assertOk();
    }
}
```

- [ ] **Step 3: Note expected failure (cannot run here)** — same note as Task 3 Step 3.

- [ ] **Step 4: Implement `ImisSidStore::remember()`**

```php
class ImisSidStore
{
    public static function remember(Request $request, ?string $sid): void
    {
        if ($sid === null) {
            return;
        }

        $request->session()->put('imis_sid', $sid);
        $request->session()->save(); // forces the row to exist now, not only at request-termination
        DB::table('sessions')->where('id', $request->session()->getId())->update(['imis_sid' => $sid]);
    }
}
```

The ordering comment matters: the database session handler only persists the row at request termination by default, so the row may not exist yet when this runs — `save()` forces it first.

- [ ] **Step 5: Implement `SsoLogoutController`**

Per `docs/sso-logout.md`'s reference implementation exactly: validate `$sid` is a 64-character string before querying, then `DB::table('sessions')->where('imis_sid', $sid)->delete();`, return `response()->json(['success' => true]);` unconditionally.

- [ ] **Step 6: Wire `ImisSsoController::store()` to call `ImisSidStore::remember()`**

(Already written into Task 4 Step 4's description — confirm it's actually present after Task 4 lands, since these two tasks touch the same method.)

- [ ] **Step 7: Add the route**

```php
Route::post('/sso/logout', SsoLogoutController::class)
    ->withoutMiddleware([\App\Http\Middleware\ValidateCsrfToken::class])
    ->middleware('throttle:60,1');
```
Reference the app's own replacement CSRF middleware class here, not Laravel's base one — `bootstrap/app.php` substitutes it for the whole `web` group, so excluding the base class would do nothing.

- [ ] **Step 8: Self-review**

Confirm the route is reachable with no session cookie and no CSRF token (simulate with a plain `postJson` in the test, already covered), and that `imis_sid` is never written to any log (`ActivityLogger`, `Log::`) anywhere it's handled.

---

## Task 6: Update CSC-EIS's own CLAUDE.md

**Files:**
- Modify: `CLAUDE.md` (in `hge_ml_lara`)

- [ ] **Step 1: Plain-English summary + yes**

What: write up what was built, in this project's own documentation file, the way its own rules require after any finished work. Why: its CLAUDE.md explicitly requires this. Touches: only that one file. Risk: none. Confirm before editing.

- [ ] **Step 2: Write the report**

Per CSC-EIS's own CLAUDE.md §2 headings (What was done / How it was checked / What was found or fixed along the way / What changed in this file / Needs your attention / What happens next). In particular:
- Resolve item 8 (SSO): mark it done, replacing its text with what was actually built (break-glass account, role mapping, single sign-out) and keep item 8(c)'s step-up-box redesign as the one deliberately deferred follow-up.
- Note under "Needs the user's attention": the test suite was written but not run here (no test DB on this host); it needs a real run on Windows before this is trusted in production. Also note the AI-key re-entry need from the `APP_KEY` regeneration earlier in this session, if not already recorded.
- Update "Next task" at the top per its own instruction to always keep that section current.

- [ ] **Step 3: Final handoff**

Tell the user: what to run on Windows (`vendor/bin/phpunit`), what to put in IMIS's generated `.env` block if any value still reads as a placeholder, and that migrations run in Task 1 already touched the real database (state exactly which ones, so it's auditable).
