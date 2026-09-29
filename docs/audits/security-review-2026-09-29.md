# Security review — Cursed Battle V2 — 2026-09-29

Reviewer: `security-team` agent (report-only). The agent's role forbids writing files, so the orchestrator saved this report verbatim from the agent's hand-back and then added the "Status after fixes" section directly below. The review covered commit `3b5b897` plus the then-uncommitted Phase 3 work (Pint formatting, `.github/workflows/ci.yml`, the first extension of `docs/DEPLOY.md`). **`DEPLOY.md:NNN` and `ci.yml:NNN` line numbers below refer to those files as reviewed**, before the corrections listed in the status section shifted them.

## Status after fixes (orchestrator, 2026-09-30)

| Finding | Status |
|---|---|
| S-03 Livewire advisory | **Fixed.** `livewire/livewire` 3.8.2 → 3.8.10 via `composer update livewire/livewire` (lockfile diff: 6 lines). The other 14 composer advisories remain; the review judges all of them not reachable. |
| S-15 `/storage/{path}` routes | **Fixed.** `config/filesystems.php`: local disk `'serve' => false`; guard test `tests/Feature/HardeningTest.php` (fails on the old config, passes on the new). |
| S-17 `.gitignore` gaps | **Fixed.** `.env.*` (with `!.env.example`), `*.sql`, `*.sql.gz`, `*.age` added. |
| S-01, S-04, S-05, S-06, S-08, S-09, S-13, S-16 and the §7 items | **Applied to `docs/DEPLOY.md`** (documentation only; nothing has been run on a server): `SESSION_SECURE_COOKIE=true`, `SESSION_ENCRYPT=true`, HSTS/headers/CSP-Report-Only, `limit_req`, catch-all server blocks, `chmod 600 .env`, `certbot --redirect`, the mail decision, firewall/SSH, `request_terminate_timeout`, key rotation, and the corrected backup/restore runbook (log file created before the cron line, script owned by root, off-box copy inside the script, restore test that no longer reads the live database). |
| S-14 CI supply chain | **Partly applied.** `shivammathur/setup-php` pinned to commit `f3e473d116dcccaddc5834248c87452386958240` (release 2.37.2; the SHA was cross-checked against two GitHub API endpoints), `persist-credentials: false` on both checkouts. Not added: `composer audit` / `npm audit` CI steps — `composer audit` fails today by design (14 unreachable advisories), so audits are a documented manual pre-release step instead (`DEPLOY.md`, Notes). |
| Registration gate (blocker 3) | **Addressed without code.** New `DEPLOY.md` section "Registration gate": nginx basic auth on `/register`, or `return 404` once every tester has an account. The code-side allowlist (F-03 option A) remains the owner's call. |
| S-02 (cap on Livewire calls per request), S-07 (persistent middleware), S-10 (`AuthenticateSession`), S-11 (`password.confirm` on `PATCH /profile`), S-12 (throttles, `Password::defaults()`) | **Not applied — code changes that need an owner decision or a real-browser check.** They change session/UX behaviour or Livewire request handling, and `Livewire::test()` cannot exercise them. S-02 is the one to schedule first (Medium, and its config half is already in `DEPLOY.md`). |

Answers to the review's "could not verify" list: `actions/checkout@v7` (v7.0.1, 2026-07-20) and `actions/setup-node@v7` (v7.0.0, 2026-07-14) exist — read from the GitHub API. CI itself has not run on GitHub (nothing is pushed); its steps were run locally in a clean `HEAD` checkout with a fresh `.env`: `npm run build`, Pint, and the Pest suite on MySQL 8.0.42 all passed.

## Summary

**Severity counts:** 0 Critical, 0 High, 3 Medium, 12 Low, 2 Info (17 findings, S-01 to S-17).

**Go / no-go:**
- **Private, invite-only playtest: GO once 3 blockers are done.**
  1. Production `.env` gets `SESSION_SECURE_COOKIE=true`, nginx sends HSTS, and certbot runs with `--redirect` (S-01).
  2. `chmod 600 .env` after DEPLOY.md's recursive chmod (S-04).
  3. Registration is actually gated. Either add an email allowlist (a few lines of code), or the owner accepts in writing that an unlisted URL is the only gate. The exploit audit's GO depends on this too.
- **Open public registration: NO-GO.** Needed first:
  - the F-01/F-04 ADR (from the exploit audit);
  - working SMTP plus a verification check that also covers Livewire requests (S-06, S-07);
  - F-03's registration throttle;
  - a code-side cap on actions per Livewire request (S-02);
  - S-05 and S-09 to S-12;
  - the dependency upgrades;
  - the CSP switched from report-only to enforced.

**Top 5:**
1. **S-01 (Medium).** Session and remember-me cookies are sent without the `Secure` flag and there is no HSTS. Someone on a tester's Wi-Fi can steal their session. The fix is config only.
2. **S-04 (Low, blocker).** DEPLOY.md:226 `chmod -R 755` leaves `.env` (APP_KEY, DB password) readable by every local user. One line fixes it.
3. **S-02 (Medium).** This makes F-05 worse:
   - One Livewire POST can carry about 45,000 actions under the 2M body limit.
   - The pool has 20 workers and no `request_terminate_timeout`.
   - So one tester can stall the whole site.
   - Reasoned from code and config, not load-tested.
   - The config half of the fix is ready in §7; the code-side cap comes later.
4. **S-03 (Medium).** Livewire 3.8.2 is affected by GHSA-g3hc-697w-wm82 (DOM XSS / prototype pollution). The one code path I could identify is not reachable in this app; the rest is undisclosed. The fix is a patch release: `composer update livewire/livewire` to 3.8.3.
5. **S-06 + S-07.** F-02 cannot safely be switched on as things stand:
   - With `MAIL_MAILER=log` and `LOG_LEVEL=info`, every email is silently dropped, because the log mailer writes at debug level. Enabling `MustVerifyEmail` would lock every account out.
   - Livewire 3.8.2 does re-run `auth` on `/livewire/update`, but not `verified` or `EnsureCharacterExists`. Snapshots can be replayed from another account.
   - Also worth doing early: S-13. The backup cron line fails because `deploy` can't create its log in `/var/log`, and a failed redirect stops the command, so nightly backups never run.

**Advisories:**
- **composer:** 15 advisories across 5 packages, all shipped in production.
  - 0 reachable.
  - 14 not reachable: 10 commonmark, 2 guzzle, 1 laravel debug page (needs `APP_DEBUG=true`), 1 flysystem.
  - 1 unknown: Livewire.
- **npm:** 2 advisories (nanoid, postcss), both build-time dev tools. `npm audit --omit=dev` finds 0. Neither is reachable.

**Could not verify:**
- The Livewire advisory's full code path (withheld by the advisory).
- S-02's per-request cost (not load-tested).
- Ubuntu 24.04 package facts: nodejs version, the contents of nginx `fastcgi_params`, php.ini production values. §7 gives the commands to check them.
- Whether `actions/checkout@v7` and `setup-node@v7` exist, and whether CI has ever run.
- The CSP in a real browser (only report-only mode is proposed).
- The first `composer audit` failed (connection reset); the retry with `--locked` succeeded.
- I did not read `.env` or run the test suite.
---

# Full report

## 1. Scope, method, commands, versions

**Scope.** The ten brief items. This builds on `docs/audits/exploit-audit-2026-09-29.md`, whose F-IDs are cited rather than re-derived. The review covers the working tree:
- `app/` has uncommitted changes, but `git diff -- app/` shows they are Pint formatting only.
- `docs/DEPLOY.md` has +172 lines.
- `.github/` is untracked.

**Versions.**
- PHP 8.3.14 (dev CLI)
- Laravel Framework 12.64.0 (`php artisan --version`)
- livewire/livewire v3.8.2 (`vendor/composer/installed.json`)
- Composer 2.8.10; Node v24.15.0 and npm 11.14.1 (dev box)
- Locked: guzzlehttp/guzzle 7.15.1, league/commonmark 2.8.3, league/flysystem 3.35.2

**Commands (all read-only).**
- `php artisan route:list -v` (34 routes)
- A read-only `php artisan tinker --execute '...'` that runs Livewire's persistent-middleware filter over the real route table: `gatherRouteMiddleware` for 8 pages, filtered by `getPersistentMiddleware()`. No database access.
- `composer audit` failed with curl error 35. The retry `composer audit --locked --format=plain` gave 15 advisories in 5 packages. `--no-dev --format=summary` gave the same 15. `--abandoned=report` flagged nothing.
- `npm audit`, `npm audit --omit=dev` (0), `npm audit --json`, `npm ls nanoid postcss --all`
- `composer why`, `composer show --no-dev --locked --name-only`
- `git diff --stat`, `git ls-files`, and `git grep` for secret patterns (file and line only, values masked)
- `git log --all` for committed env files and deleted secret-looking files (0)
- grep and sed over `vendor/livewire` (src + dist) and `vendor/laravel/framework`
- Web fetches:
  - GHSA-g3hc-697w-wm82 (GitHub advisory and repository advisory)
  - GHSA-jh5r-qr3c-85q8
  - Livewire v3.8.3 release notes
  - laravel.com/docs/12.x/deployment

**Sources read.**
- `CLAUDE.md`
- The exploit audit
- `routes/{web,auth,console}.php`, `bootstrap/app.php`, `app/Providers/AppServiceProvider.php`
- All of `app/Livewire/*`
- `app/Models/*`
- `app/Http/Middleware/EnsureCharacterExists.php`
- All of `app/Http/Controllers/Auth/*`, `ProfileController.php`, `Requests/Auth/LoginRequest.php`, `Requests/ProfileUpdateRequest.php`
- `app/Services/{MarketService,TrainingService,WorkService,RegenService,OpponentService,LandingStats}.php`, in the relevant parts
- `config/{app,auth,session,logging,filesystems,game,database}.php`
- `.env.example`, `.gitignore`, `composer.json`, `package.json`, `vite.config.js`, `phpunit.xml`
- `.github/workflows/ci.yml`, `docs/DEPLOY.md` (current), `scripts/win-scheduler.vbs`
- `resources/views/layouts/{app,guest,navigation}.blade.php`, `components/{activity-countdown,modal,landing-layout}.blade.php`, `livewire/status-bar.blade.php`
- Grep sweeps of all views and of `resources/js`
- Livewire internals:
  - `Mechanisms/PersistentMiddleware/PersistentMiddleware.php`
  - `HandleRequests/HandleRequests.php`
  - `HandleComponents/{HandleComponents,Checksum}.php`
  - `Drawer/Utils.php`
  - `FrontendAssets/FrontendAssets.php`
  - `Features/SupportFileUploads/*Controller.php`
  - `dist/livewire.js`
- Framework internals:
  - `Foundation/Configuration/{Middleware,ApplicationBuilder}.php`
  - `Session/Middleware/StartSession.php`, `Session/{Store,SessionManager}.php`
  - `Cookie/CookieServiceProvider.php`
  - `Auth/SessionGuard.php`, `Auth/Notifications/ResetPassword.php`
  - `Http/Middleware/TrustProxies.php`
  - `Mail/Transport/LogTransport.php`, `Mail/Markdown.php`
  - `Filesystem/{FilesystemServiceProvider,ServeFile,ReceiveFile}.php`
  - `Validation/Rules/Password.php`
  - `Encryption/EncryptionServiceProvider.php`, `Routing/RoutingServiceProvider.php`
  - `config/hashing.php`

## 2. Findings (sorted by severity)

| ID | Sev | Area | File:line | Description | Effort | Type |
|---|---|---|---|---|---|---|
| S-01 | **Medium** | Session/TLS | DEPLOY.md:136-165, :95-120, :425; config/session.php:172 | Cookies are sent without `Secure`, and there is no HSTS | S | DEPLOY/ops |
| S-02 | **Medium** | Availability | HandleRequests.php:138-155; HandleComponents.php:478-519; DEPLOY.md:83, :118 | One account can exhaust php-fpm (makes F-05 worse) | S+S | code + DEPLOY |
| S-03 | **Medium** | Dependency | composer.lock (livewire 3.8.2) | GHSA-g3hc-697w-wm82 affects exactly this version | S | code (dep) |
| S-04 | Low | Secrets | DEPLOY.md:225-226 | `.env` becomes 0755; the PHP process owns all of the code | S | DEPLOY |
| S-05 | Low (latent) | Host header | ResetPassword.php:96-99; DEPLOY.md:95-120 | No catch-all server block or `trustHosts`, so emailed links can be poisoned | S | DEPLOY (+1-line code) |
| S-06 | Low | Mail/logs | DEPLOY.md:162, :164; LogTransport.php:54 | Every email is silently dropped, and F-02 can't be switched on | S | DEPLOY/ops |
| S-07 | Low (latent) | Livewire authz | PersistentMiddleware.php:15-24; Checksum.php:22-35 | Only `auth` re-runs on `/livewire/update`; snapshots can be replayed across accounts | S | code |
| S-08 | Low | nginx | DEPLOY.md:95-120 | No security headers or `server_tokens off`; PHP location and dotfile rule differ from Laravel's docs | S | DEPLOY |
| S-09 | Low | Session at rest | DEPLOY.md:155; Session/Store.php:129-132 | Session payloads are stored as plain PHP-serialized text | S | DEPLOY |
| S-10 | Low | Sessions | PasswordController.php:23-25; bootstrap/app.php:13-18 | Changing or resetting a password leaves other sessions alive | S | code |
| S-11 | Low | Account takeover | ProfileController.php:27-37 | The email can be changed without the password | S | code |
| S-12 | Low | Passwords | routes/auth.php:54, :56; web.php:43; Password.php:172 | Password checks with no dedicated throttle; `min(8)`; login limit keyed by email+IP | S | code |
| S-13 | Low | Backups | DEPLOY.md:265, :283, :290-291, :316, :509-511 | Restore test checks the live database; backup cron never runs; script ownership | S | DEPLOY |
| S-14 | Low | CI | ci.yml:32-34, :70-72, :84, :92 | Third-party action pinned by tag; token left in `.git/config`; no audit step | S | ops (CI) |
| S-15 | Low | Attack surface | config/filesystems.php:36 | Unused `GET` and `PUT /storage/{path}` routes are registered | S | code (config) |
| S-16 | Info | Ops | DEPLOY.md:47, :190-191, :547 | Build tools run on the server; `pail` is missing after `--no-dev` | S | DEPLOY |
| S-17 | Info | Repo hygiene | .gitignore:3-5 | Doesn't ignore `.env.*` variants or database dumps | S | ops |

No game-rule items. F-01 and F-04 stay with the exploit audit and its ADR.

### S-01 — Medium — Cookies are sent without `Secure`, and there is no HSTS

**Where.**
- `config/session.php:172` reads `'secure' => env('SESSION_SECURE_COOKIE')`, which is null when unset.
- `StartSession.php:230` passes that value to the session cookie.
- `CookieServiceProvider.php:19-21` makes it the default for every cookie, including `remember_web_*` and `XSRF-TOKEN`.
- DEPLOY.md's production `.env` block (:136-165) never sets `SESSION_SECURE_COOKIE`.
- The nginx and TLS sections (:95-120, :420-428) add no `Strict-Transport-Security`.

**Attack.**
1. A tester on café Wi-Fi types the bare domain, or follows an `http://` link.
2. The first request goes out over plain HTTP, carrying the session cookie and the 400-day remember cookie (`SessionGuard.php:62`, 576,000 minutes), before certbot's 301 redirect.
3. Someone on the same network reads both cookies, or strips the redirect, and replays them.
4. They are now logged in as the tester until the tester logs out.

**Fix.**
- Add `SESSION_SECURE_COOKIE=true` to the production `.env`.
- Add the HSTS header (§7.3).
- Run `certbot --nginx --redirect` (§7.6).

**Verify.**
- `curl -sI https://<domain>/login | grep -i set-cookie`: both cookies include `secure`.
- `grep -i strict-transport` on the same response finds the header.

### S-02 — Medium — One authenticated account can exhaust the php-fpm pool (makes F-05 worse)

**Where.**
- `HandleRequests.php:138-155` processes every component in the request.
- `HandleComponents.php:100-109` only checks that each call has the right shape.
- `HandleComponents.php:478-519` runs every call, with no limit on how many.
- `throttle:game` counts one hit per HTTP request (bootstrap/app.php:17).
- DEPLOY.md:118 sets `client_max_body_size 2M`.
- DEPLOY.md:83 sets `pm.max_children = 20`, and the pool config (:74-88) has no `request_terminate_timeout`.

**Attack.**
1. A tester copies the Battle snapshot.
2. They POST `/livewire/update` with `calls` holding `{"path":"","method":"search","params":[]}` repeated to about 2 MB, which is roughly 45,000 calls.
3. Each `search()` opens a transaction and locks the character row.
4. 20 such POSTs, well inside the 120/min limit, hold all 20 workers.
5. Everyone else gets 502 or 504 errors.

**Why the requests run so long.**
- On Linux, `max_execution_time` counts CPU time only, not time spent waiting on MySQL (PHP manual, `set_time_limit`).
- FPM's `request_terminate_timeout` defaults to off.

**Evidence status.** The exploit audit's `ThrottleBatchingTest` proves the batching (150 calls in one request). The per-call cost and wall-clock time are reasoned, not measured.

**Fix, part 1: code (the real fix, for laravel-expert).**

```php
// middleware appended to 'web' next to throttle:game
if ($request->routeIs('*livewire.update')) {
    $n = collect((array) $request->input('components'))
        ->sum(fn ($c) => count((array) ($c['calls'] ?? [])) + count((array) ($c['updates'] ?? [])));
    abort_if($n > 10, 429); // placeholder cap
}
```

**Fix, part 2: config (§7.3, §7.4).**
- `client_max_body_size 128k`. This still allows about 2,800 calls per request, so it is not enough on its own.
- `limit_req` on `POST /livewire/update`.
- `request_terminate_timeout = 30s` in the FPM pool.

**Verify.**
- With the code fix, `php artisan test tests/Exploits/ThrottleBatchingTest.php` goes green.
- With the config fix, a POST body over 128k returns 413.

### S-03 — Medium — livewire/livewire 3.8.2: GHSA-g3hc-697w-wm82 (CVE-2026-81887)

**Advisory.**
- Affects versions up to and including 3.8.2; fixed in 3.8.3.
- DOM XSS / prototype pollution in "client-side component state".
- No authentication needed, but a user has to interact. "No known workaround."
- The code path is withheld. The only fix in 3.8.3 that could be it is PR #10467, "Improve query string parsing and effect handling".
- The bundle ships on every page: `layouts/app.blade.php:61`, `guest.blade.php:67`, `landing-layout.blade.php:49`.

**Reachability.**
- **Query-string half: not reachable here.**
  - The client parser `fromQueryString` (`dist/livewire.js:9127-9150`) can write through `__proto__`.
  - It is only reached through `track2()` (:8984), called from Alpine's `$queryString` magic (:8948-8954) or from Livewire's `#[Url]` handler (:10245-10255).
  - The app declares no `#[Url]` (grep of `app/`: 0) and never uses `$queryString` (grep of `resources/`: 0).
- **"Effect handling" half: unknown**, because it is undisclosed.

**Fix.** `composer update livewire/livewire`. Version 3.8.3 is inside `^3.0` (composer.json:12). This changes the lockfile, so it is the owner's call.

**Verify.** `composer audit --locked` no longer lists the advisory, and the default suite still shows 229 passing.

### S-04 — Low — `.env` ends up world-readable

**Where.** DEPLOY.md:225-226 runs `chown -R deploy:deploy` and then `chmod -R 755` over the app, so `.env` becomes 0755. php-fpm runs as `deploy` (:76), which owns all the code.

**Impact.**
- Any other local account can read `.env`. The APP_KEY lets them forge Livewire snapshots (Checksum.php:22-35) and encrypted cookies. The DB password gives them the whole database.
- This needs code running on the server first, hence Low.

**Fix.** §7.2. Later, as extra hardening: make the code read-only to the pool user, with only `storage/` and `bootstrap/cache` writable.

**Verify.** `stat -c '%a %U' .env` shows `600 deploy`.

### S-05 — Low now; Medium as soon as mail is delivered — Emailed links can be poisoned via the Host header

**Where.**
- `ResetPassword.php:96-99` builds the reset link with `url(route(..., false))`, which takes the host from the request's `Host` header.
- No `trustHosts` is configured. `Middleware.php:456` only adds that check when you ask for it; bootstrap/app.php:13-18 doesn't.
- DEPLOY.md never removes Ubuntu's default nginx site and never adds a catch-all server block. Once certbot adds `listen 443 ssl` to our block, it becomes the implicit default on port 443, so any Host value reaches Laravel over HTTPS.

**Attack (once mail is delivered).**
1. The attacker GETs `/forgot-password` with `Host: evil.example` to collect a session cookie and CSRF token.
2. They POST the victim's email with the same Host header.
3. The victim receives a genuine email whose link points to `https://evil.example/reset-password/<token>`.
4. One click gives the attacker the token and the account. Signed verification links work the same way.

**Today.** Not exploitable, because no mail leaves the server (S-06).

**Fix.**
- Catch-all server blocks in nginx (§7.3c).
- Optionally, in code: `$middleware->trustHosts();`. It defaults to APP_URL's host (Middleware.php:656-661).

**Verify.** `curl -sk -o /dev/null -w '%{http_code}' -H 'Host: evil.example' https://<domain>/login` returns `000`.

### S-06 — Low — Every email is silently dropped (extends F-02)

**Where.** DEPLOY.md:164 sets `MAIL_MAILER=log` and :162 sets `LOG_LEVEL=info`. `LogTransport.php:54` writes each email at `debug` level, which is below the `info` threshold of the log channels (config/logging.php:64, :71). So nothing is written.

**Effects.**
1. Forgot-password tells the tester "We have emailed your password reset link" (PasswordResetLinkController.php:40-41), but nothing is sent or logged.
2. If F-02's fix goes in as-is, nobody can verify. Every existing account has a null `email_verified_at`, so `verified` (web.php:25, :28) bounces all of them to `/verify-email` permanently.
3. If someone "fixes" this by setting `LOG_LEVEL=debug`, live reset and verification links get written into `laravel.log`.

**Fix.** §7.1: either configure SMTP, or keep the log mailer, leave verification off, and reset passwords by hand. Never raise `LOG_LEVEL` to debug to "see" mail.

### S-07 — Low, latent until F-02 is fixed — `/livewire/update` re-runs `auth` but not `verified` or `EnsureCharacterExists`

This corrects my earlier project memory and the exploit audit's §3 statement that "a character-less user cannot obtain a game component's signed snapshot".

**What Livewire 3.8.2 does.** It has persistent middleware:
- `PersistentMiddleware.php:38-45`: after the snapshot's signature is verified, it looks up the original page route from the signed memo.
- `:137-178`: it gathers that route's middleware and keeps only the entries on its allow-list (`:15-24`).
- `Utils.php:177-188`: it runs them; a redirect response aborts the request.

**Empirical check (tinker over the real route table).** For battle, market, train, work, hospital, home, faction and profile, the middleware re-run on `/livewire/update` is exactly `[Authenticate, SubstituteBindings]`.
- `EnsureEmailIsVerified` and `EnsureCharacterExists` are dropped.
- `ThrottleRequests:game` is not on the allow-list. It runs once, from the update route's own `web` group (HandleRequests.php:22-24), so there is no double counting.

**Snapshots.** The memo path is covered by the signature (Checksum.php:25-30 only leaves out `memo.children`). But nothing in a snapshot identifies the user or session, so a snapshot captured on account A is accepted from account B.

**What that means today.**
- **Logged-out replay** is rejected by `Authenticate`. Auth really is enforced on the endpoint.
- **A user with no character replaying a game snapshot** gets an error, never a write:
  - `Battle::character(): Character` (Battle.php:37-41) throws a TypeError.
  - Market `buy`, `equip` and `unequip` pass null to typed service parameters (MarketService.php:32, :77, :115): TypeError.
  - `Train::train` (TrainingService.php:37) and `Work::work` (WorkService.php:36): TypeError.
  - In production, HandleRequests.php:143-149 turns a TypeError into a 419 **and never logs it**.
  - Paths that only re-render, such as `Market.php:106` reading `->faction` on null, give a logged 500.
  - StatusBar (StatusBar.php:31-35, :84; `status-bar.blade.php:2`) and Home (Home.php:21, :50) handle a null character.
- **After F-02's `MustVerifyEmail` goes in:**
  1. An unverified account replays a FactionSelect snapshot taken from any verified account that has no character yet.
  2. It then replays game snapshots.
  3. It plays without ever verifying, which defeats F-02's anti-alt purpose.

**Fix.** Ship this in the same change as F-02, in `AppServiceProvider::boot()`:

```php
Livewire::addPersistentMiddleware([
    \Illuminate\Auth\Middleware\EnsureEmailIsVerified::class,
    \App\Http\Middleware\EnsureCharacterExists::class,
]);
```

These only re-run where the original route declares them, so `/faction` and `/profile` are unaffected.

**Verify.** Re-run the tinker check. A test needs a raw POST to `/livewire/update`; `Livewire::test()` skips persistent middleware (`isLivewireRoute()` is false in tests, PersistentMiddleware.php:40).

### S-08 — Low — The nginx block differs from Laravel's documented config and sends no security headers

**Where:** DEPLOY.md:95-120.

**Problems.**
- **PHP location.** `location ~ \.php$` with `$document_root$fastcgi_script_name` (:103-108) runs any `.php` file under `public/`. Laravel's documented block only passes `^/index\.php(/|$)`, uses `$realpath_root`, and adds `fastcgi_hide_header X-Powered-By`. This is not exploitable today: `public/` holds only `index.php`, nothing accepts uploads, and FPM's default `security.limit_extensions` blocks tricks like `/x.png/y.php`. So `cgi.fix_pathinfo` doesn't matter once the documented location is used.
- **Dotfiles.** `location ~ /\.` (:114-116) also blocks `/.well-known`. Laravel's documented form is `~ /\.(?!well-known).*`.
- **Headers.** There is no `server_tokens off`, X-Frame-Options, `nosniff`, Referrer-Policy, Permissions-Policy or CSP, and no IPv6 `listen`.

**Impact is limited.**
- `SameSite=lax` (session.php:202) already stops a cross-site iframe from carrying the session cookie, so clickjacking game actions doesn't work in current browsers.
- Reset pages load fonts from fonts.bunny.net (guest.blade.php:12-13), but browsers' default `strict-origin-when-cross-origin` already strips the token from the Referer. The header just makes that explicit.

**What a realistic CSP looks like.**

| Directive | Constraint | Evidence |
|---|---|---|
| `script-src` | Needs `'unsafe-eval'` | Alpine inside Livewire evaluates expressions with `new AsyncFunction` (`dist/livewire.js:1232-1237`); 3.8.2 has no CSP-safe build option (no `csp` key in `vendor/livewire/livewire/config/livewire.php`) |
| `style-src` | Needs `'unsafe-inline'` | `@livewireStyles` injects an inline `<style>` (FrontendAssets.php:100-109); views use inline `style=` (e.g. navigation.blade.php:124, :155, :165; welcome.blade.php:21, :34) |
| Inline scripts | None | No `<script>` blocks in views; Livewire (FrontendAssets.php:207) and Vite load external scripts |
| Inline handlers | One | The Log Out `onclick` at navigation.blade.php:88. Replace it with `x-on:click.prevent="$el.closest('form').submit()"` before enforcing |
| Third-party origins | Only fonts.bunny.net | app.blade.php:12-13, guest.blade.php:12-13, landing-layout.blade.php:12-13. Font Awesome is self-hosted (public/css/all.css, public/webfonts) |
| `img-src` | Needs `data:` | Tailwind forms uses `data:` SVGs |
| `frame-ancestors` | Must be `'self'`, not `'none'` | Livewire renders error pages into a same-origin iframe (livewire.js:4138-4140) |

**Honest limit.** Because of Alpine's evaluator, any HTML injection that can add an `x-init` attribute runs script whatever the CSP says. The CSP's real value here is framing, `object-src`, `base-uri`, `form-action`, and blocking data exfiltration through `connect-src` and `img-src`. Ship it as Report-Only first.

**Fix:** §7.3.

### S-09 — Low — Session payloads are stored as plain PHP-serialized text

**Where.** `SESSION_ENCRYPT=false` (DEPLOY.md:155; session.php:50). Sessions are serialized with PHP's own format by default (SessionManager.php:198), and `Store.php:129-132` reads them back with `unserialize()`.

**Impact.**
1. Every nightly dump carries live session payloads in clear. DEPLOY.md:250 already says so.
2. Anyone who can write to the `sessions` table gets PHP object injection into the app. No SQL injection exists today (§4).

**Fix.** Set `SESSION_ENCRYPT=true` before launch. Turning it on later logs everyone out once.

**Verify.** A session payload no longer base64-decodes to text starting with `a:`.

### S-10 — Low — Changing or resetting a password leaves other sessions alive

**Where.**
- `PasswordController.php:23-25` only updates the password hash.
- `NewPasswordController.php:46-49` also rotates `remember_token`, which kills remember-me cookies but not live sessions.
- No `AuthenticateSession` middleware anywhere (route:list; bootstrap/app.php:13-18).

**Impact.** A stolen session survives the victim's password change.

**Fix.** `$middleware->appendToGroup('web', \Illuminate\Session\Middleware\AuthenticateSession::class);`. Because it is in the group, it also covers `/livewire/update`.

**Verify.** Log in from two browsers and change the password in one. The other's next request goes to `/login`.

### S-11 — Low — The email address can be changed without the password

**Where.** ProfileController.php:27-37 with ProfileUpdateRequest.php:19-29. `PATCH /profile` only requires `auth` (web.php:42).

**Attack.**
1. With a stolen session, the attacker changes the email to their own.
2. Once mail works, they run forgot-password.
3. They now own the account for good.

**Fix.** Add `->middleware('password.confirm')` to web.php:42. That also puts Breeze's currently unused confirm-password route to use.

### S-12 — Low — Weak spots for password guessing

**Password checks with no dedicated throttle.** Each has only `throttle:game` (120 per minute per user), so someone with a stolen session can test about 170,000 passwords a day to learn the victim's password:
- `POST confirm-password` (auth.php:54; ConfirmablePasswordController.php:27-34). No route uses `password.confirm`, so this route is dead code.
- `PUT password` (auth.php:56; PasswordController.php:19).
- `DELETE profile` (web.php:43; ProfileController.php:45-47).

**Password policy.** `Password::defaults()` is never configured, so the rule is Laravel's bare `min(8)` (Password.php:166-173).

**Login limit.** Login allows 5 attempts per 60 seconds (LoginRequest.php:63, :46), keyed on email plus IP (:84). Guessing is therefore unlimited across IPs. Login does not reveal which emails exist: every failure gets the same message (:49) and failures are timeboxed (SessionGuard.php:97-104).

**Fix.**
- Add `throttle:6,1` to those three routes.
- In `AppServiceProvider`: `Password::defaults(fn () => $this->app->isProduction() ? Password::min(10) : Password::min(8));`
- For public launch: add `->uncompromised()`, which calls the Have I Been Pwned range API, and a per-email login limiter (watch for lockout abuse).

### S-13 — Low — Defects in the backup/restore runbook added by the orchestrator

1. **The restore test checks the live database.** :316 runs `DB_DATABASE=... php artisan migrate:status` after `config:cache` (:208). Laravel's docs say that once config is cached, `.env` isn't loaded, so the command-line variable is ignored and this always "passes".
2. **Nightly backups never run.** The cron line at :283 appends to `/var/log/cursed-battle-backup.log`. `deploy` can't create files in `/var/log`, and when a redirect fails the shell doesn't run the command. The logged regen cron (:509-511) has the same trap: it would silently stop regen, the exact failure the top callout warns about.
3. **Script ownership.** The backup script sits in `/usr/local/bin` owned by `deploy` (:265), which is also the php-fpm user. The web process can therefore rewrite a script the owner is told to run by hand before every migration (:285).
4. **The off-box copy does nothing as written.** :290-291 use `$FILE`, which only exists inside the script. `age` is also missing from the install list.
5. **Off-box copies can be deleted.** Whoever takes over the server gets the SSH key and can delete the off-box copies too.

**Fix:** §7.7.

### S-14 — Low — CI supply chain

**Problems.**
- `shivammathur/setup-php@v2` (ci.yml:34, :72) is a third-party action pinned to a tag that can move.
- `actions/checkout` (:32, :70) leaves the GitHub token in `.git/config`, where the install scripts that `composer install` (:39, :84) and `npm ci` (:92) run for dependencies can read it.
- There is no `composer audit` or `npm audit` step.

**What limits the damage.**
- `permissions: contents: read` (:20-21).
- The trigger is `pull_request`, not `pull_request_target` (:16-18), so fork PRs get a read-only token and no secrets.
- The workflow uses no secrets.
- The MySQL `root/root` (:51, :66-67) belongs to a throwaway container on the runner's loopback, which is fine.

**Fix.**
- Pin third-party actions to a full commit SHA, with the tag in a comment.
- Add `persist-credentials: false` to both checkouts.
- Add `composer audit --locked` and `npm audit --omit=dev --audit-level=high` steps. The composer step will fail today, by design, until the §3 upgrades land.

### S-15 — Low — Unused file-serving routes are registered

**Where.** `config/filesystems.php:36` has `'serve' => true`, so FilesystemServiceProvider.php:98-112 registers `GET` and `PUT /storage/{path}`. route:list shows both, without `web` middleware.

**Why it's Low.**
- Both routes require a signed URL, and the app never creates one (grep for `temporaryUrl` / `Storage::`: 0).
- Livewire's upload routes are also signature-gated (FileUploadController.php:29, FilePreviewController.php:20) and unused.
- If the APP_KEY leaked, though, `PUT` would let an attacker write arbitrary files into `storage/app/private`.

**Fix.** Set `'serve' => false`.

**Verify.** `php artisan route:list --path=storage` shows no rows.

### S-16 — Info — Build tools run on the production server

- **Build on the server.** DEPLOY.md:190-191 and :440 run `npm ci && npm run build` on the VPS. That installs 228 dev packages, including the two npm advisories.
- **Node version.** :47 installs `nodejs` from apt, but Vite 7 needs Node 20.19+ or 22.12+ (ci.yml:78). Check `apt-cache policy nodejs`; I did not verify this.
- **pail.** :547 recommends `php artisan pail`, but pail is a dev dependency (composer.json:18) and :189 installs with `--no-dev`, so the command won't exist.
- **Fix.** Build `public/build` in CI and ship it, or delete `node_modules` after the build. Replace the pail advice with `tail -f storage/logs/laravel-$(date +%F).log`.

### S-17 — Info — `.gitignore` gaps

- `.gitignore` only covers `.env`, `.env.backup` and `.env.production` (:3-5), with no dump patterns.
- Add `.env.*`, `!.env.example`, `*.sql`, `*.sql.gz` and `*.age`.
- The tracked files are clean today (§4).

### Additions to exploit-audit findings

**F-02 (email verification is off).** It can't be switched on as-is: S-06 (mail), S-07 (Livewire), S-11 (email changes). A changed email resets `email_verified_at` (ProfileController.php:31-33), but with verification off nothing asks the user to re-verify.

**F-03 (no registration throttle).**

Throttle proposal (placeholder numbers; the owner decides):

```php
RateLimiter::for('register', fn (Request $r) => [Limit::perHour(3)->by($r->ip()), Limit::perDay(10)->by($r->ip())]);
// routes/auth.php:18
Route::post('register', [RegisteredUserController::class, 'store'])->middleware('throttle:register');
```

Lightest invite-only options in Laravel 12, with no package (described only, not implemented):
- **A — email allowlist (recommended).**
  - Set `GAME_INVITE_EMAILS=a@x,b@y` in `.env`.
  - `config/game.php` reads it with `array_filter(array_map('trim', explode(',', env('GAME_INVITE_EMAILS', ''))))`.
  - Add `Rule::in(config('game.invite_emails'))` to the `email` rule at RegisteredUserController.php:35, with a generic error message so the form doesn't reveal who is invited.
  - This gives exactly one account per invited address, which also blunts F-01 alt accounts.
  - Changing the list requires re-running `php artisan config:cache`.
- **B — signed links.**
  - Generate `URL::temporarySignedRoute('register', now()->addDays(7))` in tinker.
  - Add `signed` middleware to GET and POST `register`.
  - The form action must keep the query string.
  - Links can be reused until they expire.
- **C — a shared code in `.env`, checked with `hash_equals`.** The weakest option.

**F-05 (unlimited actions per Livewire request).** See S-02 (re-rated Medium).

**F-10 (auth forms reveal which emails exist).**
- Login does not leak: one generic message, and failures are timeboxed.
- Forgot-password leaks at most 6 lookups per minute per IP (auth.php:29), plus a 60-second per-user token throttle (config/auth.php:100).
- Registration's `unique` rule still leaks (it is covered by F-03's throttle).

## 3. Dependency audit

| # | Package (installed) | Advisory | Sev | Fixed | Reachability |
|---|---|---|---|---|---|
| 1 | livewire/livewire 3.8.2 | GHSA-g3hc-697w-wm82 / CVE-2026-81887 | Medium | 3.8.3 | **Unknown, partly ruled out** (S-03): query-string path unreachable (no `#[Url]`, no `$queryString`); effect-handling half undisclosed |
| 2 | laravel/framework 12.64.0 | GHSA-jh5r-qr3c-85q8 / CVE-2026-102279 | Low | 12.69.0 | **Not reachable in production**: the debug page needs `APP_DEBUG=true` (DEPLOY.md:139). Reachable on dev boxes |
| 3 | guzzlehttp/guzzle 7.15.1 | GHSA-v5mv-p594-2x33 / CVE-2026-69246 | High | 7.15.2 | **Not reachable**: the app makes no outbound HTTP calls (grep `Http::`/curl/`file_get_contents` in app/: 0) |
| 4 | guzzle 7.15.1 | GHSA-f7vp-7xgx-4w4r / CVE-2026-69245 | Medium | 7.15.2 | **Not reachable**: no cookie jar, no outbound HTTP |
| 5 | league/commonmark 2.8.3 | GHSA-8rr7-cvq3-gmfh | High | 2.10.0 | **Not reachable** (see note) |
| 6 | commonmark | GHSA-jjv6-8j6v-6j52 | High | 2.9.1 | Not reachable |
| 7 | commonmark | GHSA-f8fg-pg57-v4j8 | High | 2.9.1 | Not reachable |
| 8 | commonmark | GHSA-j8pm-gj4c-rq4x | High | 2.9.1 | Not reachable |
| 9 | commonmark | GHSA-mj63-m3rc-8ppr | Medium | 2.9.0 | Not reachable |
| 10 | commonmark | GHSA-mh25-x5hq-wrqp | High | 2.9.0 | Not reachable |
| 11 | commonmark | GHSA-jfm3-95jq-q3rf | High | 2.9.0 | Not reachable |
| 12 | commonmark | GHSA-g2gp-3wwq-f4ph | High | 2.9.0 | Not reachable |
| 13 | commonmark | GHSA-2q4p-g7hv-5rgv / CVE-2026-71488 | High | 2.9.0 | Not reachable |
| 14 | commonmark | GHSA-29pj-957v-52mc / CVE-2026-71478 | Medium | >2.8.3 | Not reachable |
| 15 | league/flysystem 3.35.2 | GHSA-cxf4-7mrp-vvpr / CVE-2026-102601 | Low | >3.35.2 | **Not reachable**: the only client-supplied paths go through the signed-only `/storage/{path}` routes, which check the signature before Flysystem runs (S-15) |
| 16 | nanoid 3.3.16 (via postcss, dev) | GHSA-2v37-7h3g-55p8 | High | 3.3.18 | **Not reachable**: build-time only (`--omit=dev` finds 0), not in the browser bundle (app.js imports only axios), and it needs a custom generator with size 0 |
| 17 | postcss 8.5.22 (dev) | GHSA-fxqj-rqcc-2cmp | Moderate | >8.5.22 | **Not reachable**: build-time only, and it only processes the repo's own CSS |

**CommonMark note.** The app never parses Markdown (grep of app, resources, routes, config: 0). Laravel only uses it for its own mail templates, with just the Core and Table extensions (Mail/Markdown.php:193-204). The Attributes, SmartPunct, Footnote, heading-slug and XML-output issues therefore can't be triggered. The core-parser denial-of-service issues need attacker-written Markdown, which never reaches the parser.

**Upgrading.** All of these fit the current version constraints. No abandoned packages were flagged.

**Removing laravel/breeze is safe.**
- It is a dev dependency (composer.json:16), so production never has it.
- No code references it: grep for `Laravel\Breeze` in app, tests, config, routes, resources and database gives 0 hits, apart from the generated `bootstrap/cache/packages.php`.
- The auth controllers only use Illuminate classes.

## 4. Checked and fine

**Routes and authorization.**
- Every game route has `auth`, `verified` and `EnsureCharacterExists` (web.php:28-38). `/faction` has `auth` and `verified` (:25). `/profile` has `auth` (:40-44). Guest routes use `guest` (auth.php:14-37).
- Reachable without logging in: `/`, the auth forms and their POSTs, `/up`, Livewire's JS files, `/livewire/update` (where `auth` is re-run per snapshot, S-07), and the signed-only routes (S-15).
- A logged-in user with no character is sent to `/faction` from every game route (EnsureCharacterExists.php:22-24).
- **IDOR:** no action takes a character or user id.
  - Battle.php:78, :93 take no arguments.
  - Market takes a slot and item ids, all re-validated (Market.php:54-176; MarketService locks and checks ownership at :87-91, :120-126).
  - Train takes a whitelisted stat; Work takes an occupation id checked with `findOrFail` plus the level gate.
  - The defender comes from `opponent_id` (Battle.php:96).

**Mass assignment.**
- `User` fillable is name, email, password (User.php:22-26). The profile update fills only name and email (ProfileUpdateRequest.php:19-29).
- `Character` fillable is `user_id` and `faction` (Character.php:46), set only through the relation, after a whitelist (FactionSelect.php:57, :63).
- `CharacterItem` (CharacterItem.php:15) is only written with server values (MarketService.php:62).
- `Item`, `Occupation` and `CombatLog` use `$guarded = []`, but only seeders and CombatService.php:364 write to them.
- `$request->all()` appears nowhere.
- `preventSilentlyDiscardingAttributes(!production)` (AppServiceProvider.php:32) drops unexpected keys in production and throws in dev/test. That is the right way round.

**Auth mechanics.**
- bcrypt at 12 rounds (framework hashing.php:32; the `hashed` cast at User.php:47).
- The session is regenerated on login (AuthenticatedSessionController.php:29) and on registration (SessionGuard.php:584-589).
- Logout invalidates the session and regenerates the CSRF token (:39-43).
- Account deletion requires the password (ProfileController.php:45-56).
- Reset tokens expire after 60 minutes, are throttled to one per 60 seconds (auth.php:99-100), stored hashed, and single-use. One note: the token sits in the URL path, so it appears in nginx access logs.
- Verification links are `signed` and throttled (auth.php:43-45).

**Throttling and `$request->ip()`.**
- The `game` limiter allows 120 per minute, per user id or IP (AppServiceProvider.php:41-42), and is appended to `web` (bootstrap/app.php:17). It covers `POST /login`, `/register` and `/livewire/update` once each.
- Laravel's TrustProxies middleware is active but trusts nothing, because `trustProxies` is never called (TrustProxies.php:52-94). So `ip()` is `REMOTE_ADDR`, which is correct for DEPLOY's setup of nginx in front of php-fpm with nothing ahead of it.
- This only changes if a CDN or proxy is put in front. Then set `trustProxies(at: <proxy CIDRs>)` plus nginx `real_ip_header`. Never use `'*'` while clients can reach nginx directly, or they can fake `X-Forwarded-For` to dodge the per-IP limits.

**Cookies.** `http_only` is true (session.php:185), `same_site` is lax (:202), the cookie is host-only (:159), the lifetime is 120 minutes (:35), and old sessions are cleaned up at 2% of requests (:117). Missing: S-01 and S-09.

**Errors.**
- `APP_DEBUG=false` is in DEPLOY.md (:139, :9), and `config/app.php:42` defaults to false anyway.
- There are no custom error views, so production shows Laravel's generic 404, 419, 429 and 500 pages, with no traces.
- No Ignition, Telescope, Horizon or log-viewer routes exist.
- `/up` catches exceptions but never shows the message (ApplicationBuilder.php:219-236). It sits outside `web`, so it isn't throttled, but it is cheap.
- No app code logs request data (grep `Log::` in app/: 0). LOG_LEVEL is info.

**Injection.**
- Six `DB::raw` calls, all using server-side integers or constants: WorkService.php:66, :129 (an `(int)` product, :114-115), TrainingService.php:60, and :115 (column name whitelisted at :39-41 and again at :105-109), RegenService.php:60-71.
- No `whereRaw`, `orderByRaw`, `selectRaw` or `DB::statement` anywhere.

**XSS.**
- No `{!!` in any view.
- The only `@js` is a boolean (modal.blade.php:19).
- Every value put into a JS attribute is a server constant, an integer, or a Carbon date: faction-select.blade.php:19, market.blade.php:114-326, item-card.blade.php:43, work.blade.php:136, train.blade.php:148, activity-countdown.blade.php:29, :37, navigation.blade.php:62.
- User names are escaped (navigation.blade.php:73).
- No `href` or `src` value comes from a user.

**Redirects, CSRF, CORS, uploads.**
- Redirects are only `intended()` redirects to the app's own routes; the Host-header case is S-05.
- CSRF protection is on for `web` with no exclusions, and Livewire sends the token (FrontendAssets.php:207).
- CORS only applies to `api/*` paths, which this app doesn't have.
- No uploads, outbound HTTP, `exec`, `unserialize` or `Storage` calls in app code.

**Database.**
- `GRANT ALL ON cursed_battle.*` is limited to the one database; it excludes the grant option and server-wide privileges such as FILE.
- Splitting into separate migrate and runtime users isn't realistic under `config:cache`, which would need a second connection in config. Revisit for public launch.
- The backup user has least privilege, `.backup.cnf` is 600, and the script uses `umask 077` and `pipefail`. Encrypting before copying off the box is correct (DEPLOY.md:256-290).

**APP_KEY rotation.** Cookie encryption and signed URLs accept `APP_PREVIOUS_KEYS` (EncryptionServiceProvider.php:35, RoutingServiceProvider.php:81). Livewire's snapshot signature uses only the current key (Checksum.php:23).

**Secrets.**
- No real keys, tokens, private keys or webhook URLs in tracked files or in history.
- `.env.example` has empty values.
- `.claude/plans/phases-0-2.md:59` only describes the dev box's empty local DB password.
- `.env` has never been committed.
- Not a security issue, but notable: Font Awesome Pro files are tracked (`public/webfonts/fa-duotone-900.*`). That is a licensing question if the repo is public; I didn't check its visibility.

**Windows helper.** `scripts/win-scheduler.vbs:15-20` uses fixed paths, takes no input, holds no credentials, and only runs `schedule:run`. README.md:68 and DEPLOY.md:12 and :369-371 both call it dev-only. The `git clone` (:64) does copy it onto the VPS, which is harmless: it's outside the web root and can't run on Linux.

## 5. Severity counts

| Critical | High | Medium | Low | Info |
|---|---|---|---|---|
| 0 | 0 | 3 (S-01, S-02, S-03) | 12 (S-04 to S-15) | 2 (S-16, S-17) |

## 6. Go / no-go

**Private, invite-only playtest: GO once these blockers are done:**
1. S-01: `SESSION_SECURE_COOKIE=true`, HSTS, and `certbot --redirect`.
2. S-04: `chmod 600 .env`.
3. A real invite gate (F-03 option A), or the owner's written acceptance that an unlisted URL is the only gate. This is also the exploit audit's own condition for F-01.

**Strongly recommended before the first tester (not blockers):**
- S-03: upgrade Livewire.
- The config half of S-02.
- S-08 and S-05: headers and catch-all server blocks.
- S-13: the backup log problem alone stops nightly backups.
- S-06: decide on mail and tell testers.

**Nice to have:** S-07, S-09 to S-12, S-14 to S-17.

**Open public registration: NO-GO** until all of these are done:
- the F-01/F-04 ADR;
- F-02 with SMTP (S-06) and S-07;
- F-03;
- the code-side cap from S-02;
- S-05;
- S-09 to S-12;
- the §3 upgrades;
- the CSP enforced (after fixing navigation.blade.php:88);
- S-14.

## 7. Lines to add to docs/DEPLOY.md (only what is missing)

**7.1 — Production `.env` (add to the block at :136-165).**

```env
SESSION_SECURE_COOKIE=true
SESSION_ENCRYPT=true           # replaces SESSION_ENCRYPT=false (line 155); set before launch, changing it later logs everyone out once
LOG_STACK=daily                # already advised at 524-529; keep it in this block so the two don't disagree
LOG_DAILY_DAYS=14
```

Choose one mail option and write down which:

```env
# (a) real mail — required before MustVerifyEmail (F-02) and for self-service password resets
MAIL_MAILER=smtp
MAIL_HOST=<smtp-host>
MAIL_PORT=587
MAIL_USERNAME=<smtp-user>
MAIL_PASSWORD=<smtp-password>
MAIL_FROM_ADDRESS="noreply@cursed-battle.example.com"
```

```text
(b) keep MAIL_MAILER=log: with LOG_LEVEL=info every email is DISCARDED (the log mailer writes at debug).
Resets are manual; do not enable MustVerifyEmail; never set LOG_LEVEL=debug to "see" mail (it writes live reset links to laravel.log).
Manual reset (start the line with a space to keep it out of shell history):
 php artisan tinker --execute 'App\Models\User::where("email", "<tester>")->firstOrFail()->forceFill(["password" => Illuminate\Support\Facades\Hash::make("<temporary>")])->save();'
```

**7.2 — Permissions (append after :228).**

```bash
chmod 600 /var/www/cursed-battle/.env          # APP_KEY + DB password; php-fpm runs as deploy, nginx never reads it
stat -c '%a %U %n' /var/www/cursed-battle/.env # expect: 600 deploy
```

**7.3a — New file `/etc/nginx/conf.d/cursed-battle-hardening.conf` (loaded in the http context).**

```nginx
server_tokens off;
map "$request_method:$request_uri" $cb_auth_key {
    "~^POST:/(login|register|forgot-password|reset-password|confirm-password)(\?|$)" $binary_remote_addr;
    default "";
}
map "$request_method:$request_uri" $cb_lw_key {
    "~^POST:/livewire/update(\?|$)" $binary_remote_addr;
    default "";
}
limit_req_zone $cb_auth_key zone=cb_auth:10m rate=10r/m;   # empty key = not counted
limit_req_zone $cb_lw_key   zone=cb_lw:10m   rate=5r/s;    # placeholders; tune on playtest data
limit_req_status 429;
```

**7.3b — Replace the server block at :95-120.** Certbot later adds its 443 lines to this same block.

```nginx
server {
    listen 80;
    listen [::]:80;
    server_name cursed-battle.example.com;
    root /var/www/cursed-battle/public;
    index index.php;
    charset utf-8;
    client_max_body_size 128k;   # no uploads; bounds one Livewire POST (S-02)

    # 'always' = also on 4xx/5xx. Never add_header inside a location below: it drops all of these there.
    add_header Strict-Transport-Security "max-age=31536000" always;
    add_header X-Frame-Options "SAMEORIGIN" always;
    add_header X-Content-Type-Options "nosniff" always;
    add_header Referrer-Policy "strict-origin-when-cross-origin" always;
    add_header Permissions-Policy "camera=(), microphone=(), geolocation=(), payment=(), usb=()" always;
    add_header Content-Security-Policy-Report-Only "default-src 'self'; script-src 'self' 'unsafe-eval'; style-src 'self' 'unsafe-inline' https://fonts.bunny.net; font-src 'self' https://fonts.bunny.net; img-src 'self' data:; connect-src 'self'; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'self'" always;

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }
    location = /favicon.ico { access_log off; log_not_found off; }
    location = /robots.txt  { access_log off; log_not_found off; }
    error_page 404 /index.php;

    # Only the front controller runs PHP (Laravel 12 documented block).
    location ~ ^/index\.php(/|$) {
        limit_req zone=cb_auth burst=5 nodelay;
        limit_req zone=cb_lw burst=20 nodelay;
        fastcgi_pass unix:/run/php/cursed-battle.sock;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        include fastcgi_params;
        fastcgi_hide_header X-Powered-By;
    }

    location ~ /\.(?!well-known).* {
        deny all;
    }
}
```

**7.3c — Catch-all server blocks.** Run `rm /etc/nginx/sites-enabled/default` and enable this as `00-catch-all`:

```nginx
server { listen 80 default_server;  listen [::]:80 default_server;  server_name _; return 444; }
server { listen 443 ssl default_server; listen [::]:443 ssl default_server; server_name _;
         ssl_reject_handshake on; return 444; }   # nginx >= 1.19.4
```

**7.3d — Verify.**

```bash
nginx -t && systemctl reload nginx
curl -sI https://cursed-battle.example.com/login | grep -iE '^(server|strict-transport|x-frame|x-content-type|referrer-policy|permissions-policy|content-security|set-cookie)'
# no nginx version in Server:; both cookies contain "secure"
curl -sk -o /dev/null -w '%{http_code}\n' -H 'Host: evil.example' https://cursed-battle.example.com/login   # 000
```

**7.4 — php-fpm pool (add to :74-88), then check the production ini.**

```ini
request_terminate_timeout = 30s   ; max_execution_time does not count time spent waiting on MySQL
```

```bash
php-fpm8.3 -i 2>/dev/null | grep -E '^(expose_php|display_errors|zend.exception_ignore_args) =>'
# expect Off / Off / On  (On keeps arguments such as passwords out of logged stack traces)
```

**7.5 — Host firewall and SSH (not in the file today). Confirm key login works before disabling passwords.**

```bash
ufw default deny incoming && ufw default allow outgoing
ufw allow OpenSSH && ufw allow 'Nginx Full' && ufw enable
printf 'PasswordAuthentication no\nPermitRootLogin prohibit-password\n' > /etc/ssh/sshd_config.d/10-hardening.conf && sshd -t && systemctl reload ssh
apt install -y unattended-upgrades
ss -ltnp | grep -E ':(3306|33060)\b'   # MySQL must listen on 127.0.0.1 only
```

**7.6 — TLS (replaces :425).**

```bash
certbot --nginx --redirect -d cursed-battle.example.com
```

**7.7 — Backup corrections.**

```bash
apt install -y age
chown root:deploy /usr/local/bin/cursed-battle-backup && chmod 0750 /usr/local/bin/cursed-battle-backup   # replaces "owned by deploy" at :265
install -o deploy -g deploy -m 0640 /dev/null /var/log/cursed-battle-backup.log   # before the cron line at :283; a failed redirect means the job never runs
install -o deploy -g deploy -m 0640 /dev/null /var/log/cursed-battle-cron.log     # before switching the regen cron at :509
```

Move the lines at :290-291 **inside** the script, after `gzip -t "$FILE"`:

```bash
age -r <your-age-public-key> -o "$FILE.age" "$FILE"
rsync -e ssh "$FILE.age" <storage-box-sub-account>@<host>:cursed-battle/
rm -f "$FILE.age"
```

- Use a Storage Box sub-account limited to that directory, and turn on Storage Box snapshots so a compromised server can't erase history.
- Take the pre-migration dump (:285) as `sudo -u deploy /usr/local/bin/cursed-battle-backup`.
- Replace :316 with:

```bash
# config:cache makes the app ignore DB_DATABASE=... on the command line; migrate:status would read the LIVE database.
cd /var/www/cursed-battle
diff <(sudo mysql -N cursed_battle_restore_test -e "SELECT migration FROM migrations" | LC_ALL=C sort) \
     <(ls database/migrations | sed 's/\.php$//' | LC_ALL=C sort) && echo "migrations match"
```

**7.8 — APP_KEY (add under :176-179).**

```text
Run key:generate once per environment, never as a release step. To rotate: set the new key in APP_KEY and the old one in
APP_PREVIOUS_KEYS (comma-separated). Sessions, remember-me cookies and signed links keep working; every open Livewire page
needs one reload (Livewire signs snapshots with the current key only). Keep the key in the password manager with the .env.
```

**7.9 — Release steps.**
- Build `public/build` in CI or locally and copy it to the server, instead of `npm ci && npm run build` on the VPS (:190-191, :440). Otherwise, `rm -rf node_modules` after building.
- Check `node --version` is 20.19+ or 22.12+.
- Replace `php artisan pail` (:547) with `tail -f storage/logs/laravel-$(date +%F).log`; pail is not installed with `--no-dev`.

**7.10 — Add to the pre-deployment checklist (:466-476).**
- [ ] `.env` is 600
- [ ] HSTS, nosniff and X-Frame-Options are present, and both cookies are `secure` (7.3d)
- [ ] An unknown Host gets 444 or 000
- [ ] The mail decision is recorded (SMTP, or manual resets)
- [ ] The backup log file exists and is owned by `deploy`, and one dump has been produced

## 8. Confidence and gaps

**High confidence.**
- S-01, S-04, S-06, S-07, S-09, S-13 and S-15 are each read directly from config, vendor code or DEPLOY.md.
- S-07's middleware set was computed from the real route table.

**Medium confidence.**
- **S-02:** the batching is proven, but the per-call cost and wall-clock time are reasoned, not load-tested.
- **S-03:** the advisory withholds the code path. Only the query-string half is ruled out.

**Not verified.**
- Ubuntu 24.04 details: the nodejs version, whether `fastcgi_params` passes `HTTPS` (check with `grep HTTPS /etc/nginx/fastcgi_params`), and the php.ini values (7.4 has the check).
- Whether `actions/checkout@v7` and `setup-node@v7` exist; I did no network lookups beyond advisories.
- The CSP in a real browser (proposed as Report-Only).
- The persistent-middleware behaviour end to end over HTTP (checked with route-table computation plus a vendor read).
- The first `composer audit` run failed with a network reset; the `--locked` retry succeeded.

**Deliberately not done.**
- I did not read `.env`, run the test suite, edit any file outside my memory, or change any lockfile.
- The report file was not written by the agent; the orchestrator saved it (see the note at the top).
