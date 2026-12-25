# Production Deployment Runbook (Hetzner VPS)

**⚠️ WARNING: NOT YET EXECUTED**

This document is a **reference for future deployment only**. None of these steps have been run. They are written for the day you deploy to production; don't execute them blindly — verify your VPS setup, adjust paths/IPs/domains, and test in staging first.

> ### Four things that fail silently — check them before anyone plays
> 1. **The scheduler cron.** Energy and health never regenerate without it, wounded bots are never healed, the game just quietly stops paying out, and nothing errors. Install it and *prove* it ticks: [The regen scheduler](#the-regen-scheduler-load-bearing--do-not-skip).
> 2. **`APP_DEBUG=false` and `APP_ENV=production`** in the server `.env` (`.env.example` ships `true` and `local`). `APP_DEBUG=true` renders stack traces and configuration values to every player who triggers an error. `APP_ENV=local` makes `db:seed --force` create a login with a known password ([step 3b](#3b-seed-reference-data-and-the-bot-opponents)).
> 3. **`REGISTRATION_INVITE_CODE`.** Unset, empty, `false`, `null` and `empty` all mean *open registration*, with no error and no warning: [Registration gate](#registration-gate-private-playtest).
> 4. **A backup you have restored at least once.** An untested dump is a hope, not a backup: [Backups and restore](#backups-and-restore).
>
> `scripts/win-scheduler.vbs` in the repo is a **dev-only Windows helper** (see the scheduler section). It is not part of any deployment.

---

## What changed since the 2026-09-30 version of this document

Updated 2026-12-13 (previous version: commit `6b13759`). Still nothing here has been executed.

- **Seeding is part of every release** (`php artisan db:seed --force`, [step 3b](#3b-seed-reference-data-and-the-bot-opponents)): what it writes, why a repeat run is safe, and why `database/seeders/data/bots.php` must hold the final table *before the first production seed* (it is the owner-confirmed "evasive" table, 2026-12-13).
- **Every env key has a row** in [Environment variable reference](#environment-variable-reference), with the config file it is read from. New keys: `REQUIRE_VERIFIED_EMAIL`, `REGISTRATION_INVITE_CODE`, `GAME_FACTION_HEADCOUNT`, `GAME_LANDING_STATS`; `BCRYPT_ROUNDS`, `APP_MAINTENANCE_DRIVER` and the `MAIL_*` placeholders are now in the production block.
- **Email verification is an env toggle** (`REQUIRE_VERIFIED_EMAIL`, off). Turning it on locks out every account with a NULL `email_verified_at`; the backfill SQL is below. The Mail section no longer says "do not enable `MustVerifyEmail`".
- **Registration is gated in code** (`REGISTRATION_INVITE_CODE`); the nginx gates are now an optional second layer. How the value is parsed, and the traps in it, are in [Registration gate](#registration-gate-private-playtest).
- **Scheduler:** a second job, `game:restore-bots` (every 5 min, `withoutOverlapping(10)`), heals every hurt bot to full HP *even while hospitalized*. What stops when cron stops, and that scheduled tasks do not run in maintenance mode, are now spelled out. The old remark that no schedule entry has `withoutOverlapping()` is corrected.
- **Item images** section (new): 76 committed files, Linux case rules, permissions, the silent-fallback failure mode, and the `http://` image-URL trap behind a TLS-terminating proxy. **`ASSET_URL` is not read by this app** (there is no `asset_url` key in `config/app.php`) and `bootstrap/app.php` does not configure `trustProxies`.
- **Release order** with maintenance mode and `--secret`, rollback notes for the `is_bot` migration, an extended **pre-deploy checklist** and a new **post-deploy smoke checklist**.
- **Corrections:** with `MAIL_MAILER=log`, mail is discarded at `LOG_LEVEL=info` but written to the log, reset URLs included, at `LOG_LEVEL=debug`; "no jobs are queued" re-verified; the cron log also gets one line on idle minutes.
- `.github/workflows/deploy.yml.example`: an inactive manual SSH-deploy example. It is not a pipeline you have approved, and nothing in it has been run.

---

## Server Prerequisites

### OS & packages
- **Ubuntu 24.04 LTS** on Hetzner (recommended): its default repositories carry PHP 8.3 and MySQL 8.0, which is what the rest of this document and CI (`.github/workflows/ci.yml`, MySQL 8.0 + PHP 8.3) assume.
  - Debian 12 ships PHP 8.2 and MariaDB, not MySQL, so `apt install mysql-server` and `php8.3-*` below would fail there without external repositories.
  - Ubuntu 22.04 ships PHP 8.1, so `php8.3-*` needs the `ondrej/php` PPA.
- `apt update && apt upgrade`

### PHP 8.3 + required extensions
```bash
apt install -y php8.3-fpm php8.3-cli php8.3-mysql php8.3-curl php8.3-dom php8.3-mbstring php8.3-xml php8.3-bcmath php8.3-opcache
```

### MySQL 8.0+ (InnoDB engine)
```bash
apt install -y mysql-server
```
Confirm InnoDB is the default engine:
```sql
SELECT @@default_storage_engine;  -- should return InnoDB
```

### nginx & php-fpm
```bash
apt install -y nginx php8.3-fpm
systemctl start nginx php8.3-fpm
systemctl enable nginx php8.3-fpm
```

### Composer, Node.js, git
```bash
apt install -y composer nodejs npm git
```

---

## Application Directory

Create a deploy user and application directory:
```bash
useradd -m -s /bin/bash deploy
mkdir -p /var/www/cursed-battle
chown -R deploy:deploy /var/www/cursed-battle
```

Clone the repository (or deploy via git/rsync — adjust to your workflow):
```bash
cd /var/www/cursed-battle
git clone <your-repo-url> .
```

---

## nginx + php-fpm configuration

### php-fpm pool
File: `/etc/php/8.3/fpm/pool.d/cursed-battle.conf`

```ini
[cursed-battle]
user = deploy
group = deploy
listen = /run/php/cursed-battle.sock
listen.owner = www-data
listen.group = www-data
listen.mode = 0660
pm = dynamic
pm.max_children = 20
pm.start_servers = 4
pm.min_spare_servers = 2
pm.max_spare_servers = 8
pm.max_requests = 500
request_terminate_timeout = 30s   ; max_execution_time does not count time spent waiting on MySQL, so a slow request would otherwise hold a worker indefinitely
```

Reload: `systemctl reload php8.3-fpm`

### nginx server block
File: `/etc/nginx/sites-available/cursed-battle`. This is Laravel's documented server block plus security headers, per-route request limits and a small body cap. Certbot (see *TLS/HTTPS*) later adds the `listen 443 ssl` lines to this same block.

```nginx
server {
    listen 80;
    listen [::]:80;
    server_name cursed-battle.example.com;  # replace with your domain
    root /var/www/cursed-battle/public;
    index index.php;
    charset utf-8;
    client_max_body_size 128k;   # the game has no uploads; this also bounds one Livewire POST (security review S-02)

    # `always` = also on 4xx/5xx. Never add_header inside a location below: it silently drops all of these there.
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

    # Only the front controller runs PHP (Laravel 12's documented block); nothing else under public/ is executed.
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

Notes on the headers:
- **HSTS** tells browsers never to use plain HTTP for this host. It only takes effect once the site is served over HTTPS, so switch it on together with TLS. Without it (and without the `Secure` cookie flag in `.env`), the first plain-HTTP request from a tester on shared Wi-Fi carries their session cookie in the clear.
- **CSP is Report-Only on purpose.** Livewire's bundled Alpine evaluates expressions with `new AsyncFunction`, so `script-src` needs `'unsafe-eval'`, and Livewire injects an inline `<style>`, so `style-src` needs `'unsafe-inline'`; `frame-ancestors` must be `'self'` (not `'none'`) because Livewire renders error pages into a same-origin iframe. It still blocks framing, `<object>`, `<base>` hijacking, off-site form posts and off-site exfiltration. There is one inline handler to replace before enforcing it (the Log Out `onclick` in `resources/views/layouts/navigation.blade.php`); see the security review, S-08.

The two `limit_req` zones live in the `http` context. Create `/etc/nginx/conf.d/cursed-battle-hardening.conf`:

```nginx
server_tokens off;

# An empty key is not counted, so each zone only ever sees the requests its map selects.
map "$request_method:$request_uri" $cb_auth_key {
    "~^POST:/(login|register|forgot-password|reset-password|confirm-password)(\?|$)" $binary_remote_addr;
    default "";
}
map "$request_method:$request_uri" $cb_lw_key {
    "~^POST:/livewire/update(\?|$)" $binary_remote_addr;
    default "";
}
limit_req_zone $cb_auth_key zone=cb_auth:10m rate=10r/m;
limit_req_zone $cb_lw_key   zone=cb_lw:10m   rate=5r/s;    # placeholder rates; tune on playtest data
limit_req_status 429;
```

Reject requests for any host name that is not yours. Ubuntu's default site would otherwise answer them, and Laravel builds password-reset and verification links from the request's `Host` header (security review S-05). `/etc/nginx/sites-available/00-catch-all`:

```nginx
server { listen 80 default_server;  listen [::]:80 default_server;  server_name _; return 444; }
server { listen 443 ssl default_server; listen [::]:443 ssl default_server; server_name _;
         ssl_reject_handshake on; return 444; }   # nginx >= 1.19.4 (Ubuntu 24.04 ships 1.24)
```

Enable and test:
```bash
rm -f /etc/nginx/sites-enabled/default
ln -s /etc/nginx/sites-available/00-catch-all /etc/nginx/sites-enabled/
ln -s /etc/nginx/sites-available/cursed-battle /etc/nginx/sites-enabled/
nginx -t
systemctl reload nginx
```

After TLS is in place, verify the headers, the cookie flags and the catch-all:
```bash
curl -sI https://cursed-battle.example.com/login | grep -iE '^(server|strict-transport|x-frame|x-content-type|referrer-policy|permissions-policy|content-security|set-cookie)'
# no nginx version in Server:; both cookies contain "secure"
curl -sk -o /dev/null -w '%{http_code}\n' -H 'Host: evil.example' https://cursed-battle.example.com/login    # 000 (connection closed)
```

Check the production PHP settings once (the FPM binary reads the production ini, not the CLI one):
```bash
php-fpm8.3 -i 2>/dev/null | grep -E '^(expose_php|display_errors|zend.exception_ignore_args) =>'
# expect Off / Off / On  (On keeps call arguments, e.g. passwords, out of logged stack traces)
```

### Host firewall and SSH
```bash
ufw default deny incoming && ufw default allow outgoing
ufw allow OpenSSH && ufw allow 'Nginx Full' && ufw enable
# Confirm key-based login works in a SECOND session before disabling passwords, or you lock yourself out:
printf 'PasswordAuthentication no\nPermitRootLogin prohibit-password\n' > /etc/ssh/sshd_config.d/10-hardening.conf && sshd -t && systemctl reload ssh
apt install -y unattended-upgrades
ss -ltnp | grep -E ':(3306|33060)\b'    # MySQL must listen on 127.0.0.1 only
```
---

## Production environment

### `.env` file
Create `/var/www/cursed-battle/.env` with the block below (every key is explained in [Environment variable reference](#environment-variable-reference)). All values are placeholders: nothing real belongs in this file or in git.

```env
APP_NAME="Cursed Battle"
APP_ENV=production
APP_DEBUG=false
APP_URL=https://cursed-battle.example.com

APP_KEY=<generate-a-fresh-key>
APP_LOCALE=en
APP_FALLBACK_LOCALE=en
APP_MAINTENANCE_DRIVER=file

BCRYPT_ROUNDS=12

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=cursed_battle
DB_USERNAME=cursed_battle_user
DB_PASSWORD=<strong-password>

SESSION_DRIVER=database
SESSION_LIFETIME=120
SESSION_ENCRYPT=true
SESSION_SECURE_COOKIE=true

QUEUE_CONNECTION=database
CACHE_STORE=database
BROADCAST_CONNECTION=log

LOG_CHANNEL=stack
LOG_STACK=daily
LOG_DAILY_DAYS=14
LOG_LEVEL=info

# Mail is dropped for the first closed test (see "Mail" below). Placeholders only.
MAIL_MAILER=log
MAIL_FROM_ADDRESS="noreply@example.com"
MAIL_FROM_NAME="${APP_NAME}"

# Game switches (config/game.php).
REQUIRE_VERIFIED_EMAIL=false
REGISTRATION_INVITE_CODE=<output-of-openssl-rand-hex-16>
GAME_FACTION_HEADCOUNT=true
GAME_LANDING_STATS=true
```

**Key differences from `.env.example`:**
- `APP_ENV=production` (not `local`)
- `APP_DEBUG=false` (never `true` in production)
- Fresh `APP_KEY` generated during deployment
- Real DB credentials
- `QUEUE_CONNECTION=database` (no jobs queued today; a worker is optional; see Queue section below)
- `CACHE_STORE=database`, `SESSION_DRIVER=database` (no Redis/Memcached setup required for MVP)
- `LOG_LEVEL=info` (suppress debug noise)
- `SESSION_SECURE_COOKIE=true`: without it the session and remember-me cookies are also sent over plain HTTP. Pair it with HSTS (nginx section) and `certbot --redirect`.
- `SESSION_ENCRYPT=true`: session payloads are PHP-serialized text in the `sessions` table, and every nightly dump carries them. Encrypting them costs nothing; changing it later logs everyone out once, so set it before launch.
- `LOG_STACK=daily` + `LOG_DAILY_DAYS=14`: one log file per day, two weeks kept (see *Log retention*).
- `REGISTRATION_INVITE_CODE` set to a long random value, `REQUIRE_VERIFIED_EMAIL=false`, and the two `GAME_*` switches: see the reference below.
- **MySQL must run InnoDB.** The migrations create foreign keys and the game relies on row locks (`lockForUpdate`) in fights, work and the market; check `SELECT @@default_storage_engine;` (Server Prerequisites) and, after migrating, that this returns no rows: `SELECT table_name, engine FROM information_schema.tables WHERE table_schema = 'cursed_battle' AND engine <> 'InnoDB';`

### Environment variable reference

Every key below was checked against the config file named in the last column (`config/` unless a path is given). Nothing outside `config/` calls `env()` (searched `app/`, `routes/`, `resources/`, `bootstrap/`, `database/`), so `config:cache` is safe. Values are placeholders.

| Key | Server value | What it does | Read in |
|---|---|---|---|
| `APP_NAME` | `"Cursed Battle"` | Display name. It also seeds the default session-cookie name and the cache key prefix, so renaming it later logs everyone out. | `app.php:16`, `session.php:130-132`, `cache.php:115` |
| `APP_ENV` | `production` | `local` makes `db:seed` create a verified login `test@example.com` / `password` (`database/seeders/DatabaseSeeder.php:47`). | `app.php:29` |
| `APP_DEBUG` | `false` | `true` shows stack traces and config values to players. | `app.php:42` |
| `APP_URL` | `https://cursed-battle.example.com` | Used where there is no request (artisan, the scheduler). Web requests build links from the request's own `Host`, which is why the nginx catch-all block matters. | `app.php:55` |
| `APP_KEY` | from `php artisan key:generate`, once | Encrypts sessions, signs Livewire snapshots and links. Never regenerate it as a release step. | `app.php:100` |
| `APP_PREVIOUS_KEYS` | unset | Comma-separated old keys, only during a deliberate rotation. | `app.php:104` |
| `APP_LOCALE`, `APP_FALLBACK_LOCALE` | `en` | | `app.php:81`, `app.php:83` |
| `APP_MAINTENANCE_DRIVER` | `file` | `php artisan down` writes `storage/framework/down`. (`APP_MAINTENANCE_STORE` only applies to the `cache` driver.) | `app.php:122-123` |
| `BCRYPT_ROUNDS` | `12` | Password hash cost. Also what makes the first `db:seed` take several seconds (36 hashes). | `vendor/laravel/framework/config/hashing.php:32` (the app has no `config/hashing.php`) |
| `DB_CONNECTION` | `mysql` | The code default is `sqlite`; it must be set. | `database.php:20` |
| `DB_HOST`, `DB_PORT` | `127.0.0.1`, `3306` | | `database.php:50-51` |
| `DB_DATABASE`, `DB_USERNAME` | `cursed_battle`, `cursed_battle_user` | | `database.php:52-53` |
| `DB_PASSWORD` | `<strong-password>` | | `database.php:54` |
| `SESSION_DRIVER` | `database` | Needs the `sessions` table (created by the first migration). | `session.php:21` |
| `SESSION_LIFETIME` | `120` | Minutes. | `session.php:35` |
| `SESSION_ENCRYPT` | `true` | Encrypts the stored payloads; flipping it later logs everyone out once. | `session.php:50` |
| `SESSION_SECURE_COOKIE` | `true` | Cookies only over HTTPS. Pair with HSTS and `certbot --redirect`. | `session.php:172` |
| `QUEUE_CONNECTION` | `database` | No worker is needed today (see *Queue worker*). | `queue.php:16` |
| `CACHE_STORE` | `database` | Also holds the `withoutOverlapping` lock of `game:restore-bots` (`cache_locks` table), the rate-limiter counters and the `queue:restart` signal. Needs the cache migration. | `cache.php:18` |
| `BROADCAST_CONNECTION` | `log` | Inert: nothing broadcasts. | `vendor/laravel/framework/config/broadcasting.php` (the app has no `config/broadcasting.php`) |
| `LOG_CHANNEL`, `LOG_STACK` | `stack`, `daily` | | `logging.php:21`, `logging.php:57` |
| `LOG_DAILY_DAYS` | `14` | Retention of the `daily` channel. | `logging.php:72` |
| `LOG_LEVEL` | `info` | Threshold of `single` and `daily`. The `slack` channel reads the same variable, so with `LOG_STACK=daily,slack` it also sends `info`, not only `critical` (`logging.php:81`). | `logging.php:64`, `:71`, `:81` |
| `MAIL_MAILER` | `log` | First closed test: mail is dropped. See *Mail*. | `mail.php:17` |
| `MAIL_SCHEME`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD` | unset (`log` mailer); with SMTP: `<smtp-host>`, `587`, `<smtp-user>`, `<smtp-password>` | Only used when `MAIL_MAILER=smtp`. | `mail.php:42`, `:44-47` |
| `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME` | `"noreply@example.com"`, `"${APP_NAME}"` | | `mail.php:114-115` |
| `REQUIRE_VERIFIED_EMAIL` | `false` | `true`/`1`/`yes`/`on` turn it on; anything else, including unset, is off. See the section below, **it locks out existing accounts**. | `game.php:43` |
| `REGISTRATION_INVITE_CODE` | `<output-of-openssl-rand-hex-16>` | Non-empty: the register form asks for it and rejects any other value. Empty: open registration. See *Registration gate*. | `game.php:55` |
| `GAME_FACTION_HEADCOUNT` | `true` | Home shows how many characters share your faction. Use the literal `true` or `false`: `env()` only turns those words into booleans, so `off` or `no` would stay truthy. | `game.php:17` |
| `GAME_LANDING_STATS` | `true` | The public landing page's players / characters / battles strip. Same literal-boolean rule. | `game.php:30` |
| `ASSET_URL` | **do not set; it does nothing** | Laravel reads it only via `config('app.asset_url')` (`vendor/laravel/framework/src/Illuminate/Routing/RoutingServiceProvider.php:66`), and `config/app.php` has no such key. See *Item images*. | not read |

Keys in `.env.example` that the server `.env` can omit, because the drivers are `database`: `FILESYSTEM_DISK`, `MEMCACHED_HOST`, `REDIS_*`, `AWS_*`, `VITE_APP_NAME`, `APP_FAKER_LOCALE`, `SESSION_PATH`, `SESSION_DOMAIN`, `LOG_DEPRECATIONS_CHANNEL`, `PHP_CLI_SERVER_WORKERS`. `.env.example` does not list `GAME_FACTION_HEADCOUNT` or `GAME_LANDING_STATS` (both default to `true` in code), so they are safe to omit too.

After **any** change to `.env`, run `php artisan config:clear` and then `php artisan config:cache`. A cached config ignores `.env` completely, so an edit without this does nothing, and reloading php-fpm (`systemctl reload php8.3-fpm`) is only needed if you have turned OPcache timestamp validation off. Quote any value that contains a space, `#` or `$`.

### Mail — decide before the playtest
The owner's decision for the first closed test is **mail dropped**: `MAIL_MAILER=log`, `REQUIRE_VERIFIED_EMAIL=false`. Consequences, so nobody is surprised on the day:

- **Password reset does not work.** The forgot-password form still tells the user "we have emailed your reset link", and nothing arrives.
- With `LOG_LEVEL=info` (the value in the block above) **every email is silently discarded**: Laravel's log mail transport writes at `debug` level (`vendor/laravel/framework/src/Illuminate/Mail/Transport/LogTransport.php:54`), below the `info` threshold of the log channels.
- With `LOG_LEVEL=debug` (the `.env.example` default) the whole message, **password-reset URL included**, is written to `storage/logs/laravel-<date>.log`: anyone who can read that log can take over the account. Never leave `LOG_LEVEL=debug` on the server.
- Registration sends no mail at all while verification is off (`app/Models/User.php:56-61`), so signing up never touches a mailer.

Pick one for resets and write it down:

- **(a) Real mail.** Set `MAIL_MAILER=smtp`, `MAIL_HOST`, `MAIL_PORT=587`, `MAIL_USERNAME`, `MAIL_PASSWORD` and `MAIL_FROM_ADDRESS`. This is required before `REQUIRE_VERIFIED_EMAIL` can be switched on, and for self-service password resets.
- **(b) Keep the log mailer, and reset passwords by hand.** Leave `REQUIRE_VERIFIED_EMAIL=false` (turning it on would lock out every account whose `email_verified_at` is NULL, which is all of them: see the next section). Never set `LOG_LEVEL=debug` to "see" the mail: live reset links would be written to the log. Manual reset (start the line with a space so it stays out of shell history):
  ```bash
   php artisan tinker --execute 'App\Models\User::where("email", "<tester>")->firstOrFail()->forceFill(["password" => Illuminate\Support\Facades\Hash::make("<temporary>")])->save();'
  ```

See `docs/audits/security-review-2026-09-29.md` (S-06, S-07) for the background on verification and mail.

### `REQUIRE_VERIFIED_EMAIL` — what turning it on does

Default `false` (`config/game.php:43`; parsed with `FILTER_VALIDATE_BOOLEAN`, so only `true`, `1`, `yes` or `on` enable it).

- **Off:** the `EnsureEmailVerifiedWhenRequired` middleware (`routes/web.php:26,29`, and Livewire's `/livewire/update` through `AppServiceProvider.php:49`) is a pass-through, and registration sends no mail.
- **On:** every game page (`/faction` and everything behind it) and every Livewire action redirect an unverified user to `/verify-email`; registration sends the verification mail, so `MAIL_*` must be a working SMTP first (the mails are sent synchronously: a dead SMTP server turns the sign-up POST into a 500 after the account row already exists). `/profile` and log out stay reachable (`routes/web.php:41` is `auth` only).
- **WARNING: it locks out every existing account whose `email_verified_at` is NULL.** Registration never sets that column, so that is every account created while the flag was off, including all your testers. Backfill *before* flipping the flag. This is a deliberate step for the owner, **not part of any deploy**; take a backup first and run it by hand:
  ```sql
  -- how many accounts it would touch
  SELECT COUNT(*) FROM users WHERE email_verified_at IS NULL AND email NOT LIKE '%@bots.invalid';
  UPDATE users SET email_verified_at = NOW()
   WHERE email_verified_at IS NULL AND email NOT LIKE '%@bots.invalid';
  ```
  This marks addresses as verified without proof; that is acceptable only because every account was admitted with an invite code. Bots are excluded for tidiness (they cannot log in at all). Then set `REQUIRE_VERIFIED_EMAIL=true` and run `php artisan config:clear && php artisan config:cache`.
- **Undo:** set it back to `false` and re-cache config; it takes effect on the next request.

### Generate application key
```bash
php artisan key:generate
```
Run this **once per environment**, never as a release step: a new key invalidates every session, remember-me cookie and signed link. To rotate deliberately, put the new key in `APP_KEY` and the old one in `APP_PREVIOUS_KEYS` (comma-separated): sessions, remember-me cookies and signed links keep working, and every open Livewire page needs one reload (Livewire signs its snapshots with the current key only). Keep the key with the `.env` in your password manager.

---

## Release steps

### Order of operations (every release after the first)

Walk the [pre-deployment checklist](#pre-deployment-checklist) first. Then, on the server as `deploy`, in `/var/www/cursed-battle`:

```bash
git rev-parse HEAD                                    # write it down: the rollback target
sudo -u deploy /usr/local/bin/cursed-battle-backup    # dump BEFORE anything changes (see Backups)
php artisan down --retry=60 --secret="<random-bypass-token>"
git pull --ff-only
composer install --no-dev --optimize-autoloader      # step 1
# step 1 also: public/build, built in CI or locally and copied up, or npm ci && npm run build here
php artisan config:clear                              # migrate and seed must read the current .env, not last release's cached config
php artisan migrate --force                           # step 3
php artisan db:seed --force                           # step 3b
php artisan config:cache && php artisan route:cache && php artisan view:cache && php artisan event:cache   # step 4
php artisan queue:restart                             # no worker today, so a no-op; keep the habit (Queue worker)
# Test the new release while everyone else still sees the maintenance page: open
# https://cursed-battle.example.com/<random-bypass-token> in a browser (it sets a bypass cookie), then run the smoke checklist.
php artisan up
```

- **The first-ever deploy differs:** there are no players and nothing to back up, so skip `down`, the backup and `git pull` (you cloned). Run `key:generate` once, `migrate --force`, `db:seed --force`, the caches, **and only then open the site to anyone**: seed before any registration is reachable, so no human can register one of the `*@bots.invalid` roster emails first and make `BotSeeder` skip that bot (ADR-006, audit finding B-04). Take the first backup straight after, and do the restore test.
- **A failed step leaves the site in maintenance mode, on purpose.** Do not `php artisan up` over a half-applied release; go to *Rollback*.
- **Scheduled tasks do not run while the site is down** (`vendor/laravel/framework/src/Illuminate/Console/Scheduling/Event.php:274`): no regen tick, no bot healing. Keep the window short, and do not leave the site down overnight.
- `--secret` is optional: leave it out for a deploy you trust, and `up` straight away.

Individual steps:

### 1. Prepare dependencies
```bash
composer install --no-dev --optimize-autoloader
npm ci
npm run build
```
The server only needs Node for this build. The tidier route is to build `public/build` in CI or locally and copy it up (`rsync -a public/build/ deploy@host:/var/www/cursed-battle/public/build/`), or to `rm -rf node_modules` afterwards, so no dev tooling stays on the VPS. Vite 7 needs Node 20.19+ or 22.12+ and Ubuntu 24.04's `nodejs` package may be older: check `node --version` before relying on it.

### 2. Publish storage symlink
```bash
php artisan storage:link
```

### 3. Run migrations
```bash
php artisan migrate --force
```

**Caution:** `--force` suppresses the production confirmation prompt. Always review your migration files before running in production.

On the first deploy this runs all 15 migrations. The only migration newer than the 2026-09-30 version of this document is `2026_12_13_100000_add_is_bot_to_characters_table`: it adds one `boolean NOT NULL DEFAULT 0` column, so it is additive and backward compatible (code that does not know `is_bot` keeps working). On MySQL 8.0 that is an in-place/instant change on a table with one row per player. This is reasoned, not measured on your server, and the `database-expert` agent has not reviewed it. The invite gate and `REQUIRE_VERIFIED_EMAIL` need **no** migration.

### 3b. Seed reference data and the bot opponents
```bash
php artisan env              # must print "production": APP_ENV=local would also create test@example.com / password
php artisan db:seed --force
```
`DatabaseSeeder` runs exactly these three seeders, in this order, and nothing else outside `APP_ENV=local`:

| Seeder | What it writes |
|---|---|
| `OccupationSeeder` | The 25 V1 jobs (`updateOrCreate` on name). It also deletes the four retired placeholder jobs (Grave Digger, Cursed Courier, Bone Merchant, Soul Broker) by name; that is safe because `activity_occupation_id` is `nullOnDelete` and a running shift pays from its own snapshot. |
| `ItemSeeder` | 91 items: the 11 frozen starters plus the 80-item launch catalogue (`updateOrCreate` on name). Items are never deleted (`character_items.item_id` cascades). |
| `BotSeeder` | 36 passive bot opponents, 3 per level for levels 1-12: one `users` row (random 64-character password, `*@bots.invalid` email, so it cannot log in) plus one `characters` row with `is_bot = 1`. **Create-only:** a bot whose email already exists is skipped whole, never rewritten, never deleted. The first run bcrypt-hashes 36 passwords, so it takes several seconds at `BCRYPT_ROUNDS=12` (not measured on a VPS); later runs find every email and finish at once. |

- **Safe on every deploy.** The second run writes nothing, timestamps included, and never touches `users`, `characters`, `character_items` or `combat_logs` of real players. `tests/Feature/ProductionSeedingTest.php` pins this. It creates **no** test user outside `APP_ENV=local`.
- **The bot stat table must be final before the first production seed.** `BotSeeder` never rewrites an existing bot, so whatever `database/seeders/data/bots.php` holds on the day of the first seed is what production keeps. It must be the owner-confirmed *evasive* table (confirmed 2026-12-13; level 1 is `35/0/6/150` strength/defense/speed/dexterity with 6 max HP, level 12 is `51/0/10/150` with 41). A database seeded earlier with other numbers is reset with `php artisan migrate:fresh --seed` **on dev or staging only, never in production**: it drops every table, and deleting bots cascades `combat_logs`. If a production bot ever has to change, that is a reviewed, hand-written `UPDATE characters ... WHERE is_bot = 1 AND level = N` that the owner runs after a backup.
- **Seed before any registration opens** (B-04): see the first-deploy note above.
- Check what it wrote (read-only; the counts are for a first deploy):
  ```sql
  SELECT COUNT(*) FROM items;                                      -- 91
  SELECT COUNT(*) FROM items WHERE image IS NOT NULL;              -- 76 (the other 15: 11 starters + 4 weapons without art)
  SELECT COUNT(*) FROM occupations;                                -- 25
  SELECT COUNT(*) FROM characters WHERE is_bot = 1;                -- 36
  SELECT COUNT(*) FROM users WHERE email LIKE '%@bots.invalid';    -- 36 (fewer bots than users here means someone squatted a roster email)
  SELECT COUNT(*) FROM users WHERE email = 'test@example.com';     -- 0
  SELECT level, strength, defense, speed, dexterity, max_health, COUNT(*) AS bots
    FROM characters WHERE is_bot = 1 GROUP BY level, strength, defense, speed, dexterity, max_health ORDER BY level;   -- 12 rows, 3 bots each, matching bots.php
  ```

### 4. Cache configuration & routes
```bash
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan event:cache
```

These commands precompile Laravel's configuration, routes, views, and event listeners into single files for fast loading. No re-execution at request time. `config:cache` freezes `.env`: re-run it after every `.env` change. `routes/web.php` has closure routes; Laravel serialises those, but `route:cache` has not been run for this project, so run it once in a scratch checkout before the first deploy (pre-deploy checklist).

### 5. Optimize autoloader
```bash
php artisan optimize
```

(Already done by `composer install --optimize-autoloader`, but safe to repeat.)

### 6. Fix file permissions
```bash
chown -R deploy:deploy /var/www/cursed-battle
chmod -R 755 /var/www/cursed-battle
chmod -R 775 /var/www/cursed-battle/storage
chmod -R 775 /var/www/cursed-battle/bootstrap/cache
chmod 600 /var/www/cursed-battle/.env                 # the recursive 755 above would leave the APP_KEY and DB password readable by every local account
stat -c '%a %U %n' /var/www/cursed-battle/.env       # expect: 600 deploy
```

---

## Database setup

Create the application database and user:
```sql
CREATE DATABASE cursed_battle CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'cursed_battle_user'@'localhost' IDENTIFIED BY '<strong-password>';
GRANT ALL PRIVILEGES ON cursed_battle.* TO 'cursed_battle_user'@'localhost';
FLUSH PRIVILEGES;
```

---

## Backups and restore

The database is the whole game: characters, gold, gear, combat history. Nothing else on the server is irreplaceable (code is in git, `.env` is in your password manager).

### What a dump contains — treat it as a secret
Password hashes, email addresses, and the `sessions` table (live session payloads). Keep dumps `0600`, encrypt them before they leave the box, and never commit them.

### Nightly dump

A dedicated least-privilege MySQL user, so the backup job never holds the application's credentials:
```sql
CREATE USER 'cursed_battle_backup'@'localhost' IDENTIFIED BY '<another-strong-password>';
GRANT SELECT, SHOW VIEW, TRIGGER, LOCK TABLES ON cursed_battle.* TO 'cursed_battle_backup'@'localhost';
```
`/home/deploy/.backup.cnf` (`chmod 600`, owned by `deploy`):
```ini
[client]
user = cursed_battle_backup
password = <another-strong-password>
```
`/usr/local/bin/cursed-battle-backup`. Owned by **root**, executable by `deploy` (php-fpm also runs as `deploy`, so a script `deploy` could rewrite would be code the web process can change and you run by hand before every migration):
```bash
apt install -y age
mkdir -p /var/backups/cursed-battle && chown deploy:deploy /var/backups/cursed-battle
# after creating the script below:
chown root:deploy /usr/local/bin/cursed-battle-backup && chmod 0750 /usr/local/bin/cursed-battle-backup
```
```bash
#!/usr/bin/env bash
set -euo pipefail          # pipefail: a failed mysqldump must fail the script, not leave an empty .gz
umask 077

DEST=/var/backups/cursed-battle
FILE="$DEST/cursed_battle-$(date -u +%Y%m%dT%H%M%SZ).sql.gz"

# --single-transaction: a consistent snapshot of the InnoDB tables without locking players out.
# --no-tablespaces: the backup user has no PROCESS privilege (MySQL 8.0.21+ would otherwise error).
mysqldump --defaults-extra-file=/home/deploy/.backup.cnf \
  --single-transaction --no-tablespaces --default-character-set=utf8mb4 \
  cursed_battle | gzip -9 > "$FILE"

gzip -t "$FILE"                                                        # the archive is readable end to end

# Off-box copy (below): encrypt, copy, then drop the encrypted temp file.
age -r <your-age-public-key> -o "$FILE.age" "$FILE"
rsync -e ssh "$FILE.age" <storage-box-sub-account>@<host>:cursed-battle/
rm -f "$FILE.age"

find "$DEST" -name 'cursed_battle-*.sql.gz' -mtime +14 -delete         # keep 14 days locally
```
Create the log file **before** the cron line exists. The `deploy` user cannot create files in `/var/log`, and when a shell redirection fails the command is never run, so a missing log file means the nightly backup silently never happens:
```bash
install -o deploy -g deploy -m 0640 /dev/null /var/log/cursed-battle-backup.log
```
Schedule it in the `deploy` crontab, off the regen minute marks: `17 3 * * * /usr/local/bin/cursed-battle-backup >> /var/log/cursed-battle-backup.log 2>&1`.

**Also take one by hand immediately before every `php artisan migrate --force`** — it is the rollback for a migration that goes wrong: `sudo -u deploy /usr/local/bin/cursed-battle-backup`.

### Off-box copy
A dump on the same disk dies with the disk. The script above encrypts each dump with `age` and copies it to a second location, for example a Hetzner Storage Box. Two things make the off-box copy worth having:
- Use a Storage Box **sub-account restricted to that one directory**, and turn on the Storage Box snapshots, so that whoever compromises this server cannot also delete the history. The `age` private key must NOT live on this server (keep it with the `.env` in your password manager).
- Keep the last 14 dailies on the box and at least 8 weeklies off it.

### Restore test — run monthly, and after any schema change
Restore into a **throwaway database**, never the live one:
```bash
LATEST=$(ls -1t /var/backups/cursed-battle/cursed_battle-*.sql.gz | head -n1)
gzip -t "$LATEST"

sudo mysql -e "DROP DATABASE IF EXISTS cursed_battle_restore_test;
               CREATE DATABASE cursed_battle_restore_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
gunzip -c "$LATEST" | sudo mysql cursed_battle_restore_test

# It must look like the live database, minus whatever happened since the dump:
sudo mysql cursed_battle_restore_test -e "
  SELECT COUNT(*) AS users FROM users;
  SELECT COUNT(*) AS characters FROM characters;
  SELECT COUNT(*) AS combat_logs FROM combat_logs;
  SELECT COUNT(*) AS migrations_ran FROM migrations;
  SELECT MAX(created_at) AS newest_fight FROM combat_logs;
  SELECT table_name, engine FROM information_schema.tables
    WHERE table_schema = 'cursed_battle_restore_test' AND engine <> 'InnoDB';   -- must return no rows"

# Optional, stronger: the restored `migrations` table must list exactly the migrations in the codebase.
# (Do NOT use `DB_DATABASE=... php artisan migrate:status` here: once `config:cache` has run, the app
# ignores that variable and would report on the LIVE database, so the check would always "pass".)
cd /var/www/cursed-battle
diff <(sudo mysql -N cursed_battle_restore_test -e "SELECT migration FROM migrations" | LC_ALL=C sort) \
     <(ls database/migrations | sed 's/\.php$//' | LC_ALL=C sort) && echo "migrations match"

sudo mysql -e "DROP DATABASE cursed_battle_restore_test;"
```
Write down the date of the last passing restore test. A backup that has never been restored is unverified.

### Real restore (disaster)
1. `php artisan down` — stop players writing while you restore.
2. `gunzip -c <dump>.sql.gz | sudo mysql cursed_battle` — the dump drops and recreates each table (`--add-drop-table` is the mysqldump default).
3. `php artisan migrate --force` — applies any migration newer than the dump.
4. `php artisan up`, then check `/up` and log in.

Everyone loses progress since the dump (up to 24 hours on a nightly schedule) — tell testers if this ever happens.

---

## The regen scheduler (LOAD-BEARING — DO NOT SKIP)

Two scheduled commands run every 5 minutes (`routes/console.php`). **Without this cron, neither runs: energy and health stop regenerating and wounded bots are never healed.**

| Command | Schedule | What it does |
|---|---|---|
| `game:regen-tick` | every 5 min | +1 energy and +10 health for every character below its max, capped at the max. Hospitalized characters regen too (`RegenService::tick`). |
| `game:restore-bots` | every 5 min, `withoutOverlapping(10)` | Sets `health = max_health` for every bot that is hurt, **even while it is hospitalized** (owner decision, 2026-12-13; `RegenService::restoreBots`). It never touches `hospitalized_until`, so a hospitalized bot still cannot be revealed or fought, but it leaves hospital at full HP. One `UPDATE`, no loop. The overlap lock lives in the cache store (`cache_locks`) and expires after 10 minutes, so a killed run cannot stop bot healing for a day. |

Add to the `deploy` user's crontab (`crontab -e`):
```
* * * * * cd /var/www/cursed-battle && php artisan schedule:run >> /dev/null 2>&1
```

This cron runs the Laravel scheduler every minute; the scheduler itself decides which commands to execute based on their configured frequency (both jobs every 5 min). The same single line drives both jobs: do not add a second one.

Verify:
```bash
cd /var/www/cursed-battle
php artisan schedule:list
# should show both:  */5 * * * *  php artisan game:regen-tick
#                    */5 * * * *  php artisan game:restore-bots
```

### Regen cron verification (do this once after install, and again after any server rebuild)

`schedule:list` only proves the task is *registered*. Prove cron actually *runs* it:

1. The cron daemon is up and the line is installed for the right user:
   ```bash
   systemctl is-active cron            # active
   crontab -l -u deploy | grep schedule:run
   ```
2. Log the cron output instead of discarding it (the `>> /var/log/cursed-battle-cron.log` variant in *Monitoring & logs* below), wait six minutes, then:
   ```bash
   grep -c 'game:regen-tick' /var/log/cursed-battle-cron.log     # 1 or more; grows by 1 every 5 minutes
   grep -c 'game:restore-bots' /var/log/cursed-battle-cron.log   # same, for the bot healing job
   tail -n 3 /var/log/cursed-battle-cron.log
   ```
   The commands themselves write nothing to `laravel.log`; the evidence is this cron log plus the data change below.
3. Confirm the effect, not just the log: note a character below max energy, wait for the next 5-minute mark, and check it rose by 1 energy / 10 health (capped at max). `schedule:run` must run as the `deploy` user, not root, or `storage/logs` ends up root-owned and php-fpm can no longer write to it.
4. Confirm the bot healing, not just the log: right after a fight that left a bot hurt, this lists it; after the next 5-minute mark it returns no rows (hospitalized bots are healed too):
   ```sql
   SELECT u.name, c.health, c.max_health, c.hospitalized_until
     FROM characters c JOIN users u ON u.id = c.user_id
    WHERE c.is_bot = 1 AND c.health < c.max_health;
   ```
5. Install **one** cron line only. Two entries double-tick regen: `game:regen-tick` has no `withoutOverlapping()` or `onOneServer()`. (`game:restore-bots` does have `withoutOverlapping(10)`, and its `UPDATE` is idempotent anyway.)

If the count in step 2 stays at 0, the scheduler is dead: check `systemctl status cron`, the crontab user, and the `cd` path before anything else.

### If cron stops

Stated plainly, so nobody discovers it from player reports:

- **Regen stops for everyone.** Energy and health stay where they were; nothing else errors.
- **Bots are no longer healed.** Nothing else recovers them: a bot a player beat sits at 0 HP, leaves hospital after its 30 minutes still at 0 HP, and starts every later fight at 0 HP, so the first hit that lands beats it (it still dodges most swings, so not literally free). The bot pool degrades into easy wins until the scheduler runs again.
- **Maintenance mode does the same thing.** Scheduled tasks are skipped while the site is `down` (`vendor/laravel/framework/src/Illuminate/Console/Scheduling/Event.php:274`), so never leave it down overnight.
- **Cheapest alarm:** with the cron log redirect below, `schedule:run` writes a line every minute (`No scheduled commands are ready to run.` on idle minutes), so `find /var/log/cursed-battle-cron.log -mmin -3` returning nothing means cron is not firing. An external dead-man's-switch (see *Health check*) is the better alarm.

### `scripts/win-scheduler.vbs` (dev only)

The repo ships `scripts/win-scheduler.vbs`, a Windows-only helper for the WAMP development box: registered as a per-minute Windows Scheduled Task, it runs `php artisan schedule:run` with no console window, standing in for the crontab line above. It hard-codes this developer machine's project and PHP paths. It has no role on the VPS, must not be copied there, and nothing on Linux needs it.

---

## Queue worker (optional now, load-bearing later)

Currently **no jobs are queued** — regen and bot healing are scheduled commands, not jobs, and **no queue worker is needed for the launch**. Re-checked 2026-12-13: nothing under `app/` implements `ShouldQueue` or dispatches a job (the only `dispatch()` calls are Livewire browser events), and Laravel's own verification and password-reset notifications are not queued (no `ShouldQueue` under `vendor/laravel/framework/src/Illuminate/Auth`). The queue driver is set to `database` for simplicity on this small VPS.

If jobs are added in the future (e.g., email, analytics), run a worker under Supervisor:

### Install Supervisor
```bash
apt install -y supervisor
```

### Configure Supervisor
File: `/etc/supervisor/conf.d/cursed-battle-queue.conf`

```ini
[program:cursed-battle-queue]
process_name=%(program_name)s_%(process_num)02d
command=php /var/www/cursed-battle/artisan queue:work database --sleep=3 --tries=3 --max-time=3600
autostart=true
autorestart=true
numprocs=1
redirect_stderr=true
stdout_logfile=/var/log/cursed-battle-queue.log
user=deploy
```

Enable:
```bash
supervisorctl reread
supervisorctl update
supervisorctl start cursed-battle-queue:*
```

**For MVP, skip this.** Add only if you add background jobs.

### After every deployment: restart long-running workers

A queue worker keeps the old code in memory until it is told to stop. If a worker is ever running, end each release with:
```bash
php artisan queue:restart     # workers finish their current job, exit, and Supervisor starts them on the new code
```
Laravel 12 also ships `php artisan reload` (present in the installed 12.64), which restarts every reloadable long-running service in one go; either is fine. With no worker running today, this is a no-op, but keep it in the release checklist so it is not forgotten the day a job is added. Neither command touches the scheduler: `schedule:run` starts a fresh PHP process every minute and always sees the new code.

---

## Registration gate (private playtest)

Anyone who finds the URL can register, and one person can register any number of accounts (`docs/audits/exploit-audit-2026-09-29.md`, F-01 to F-03). Email verification is off (*Mail — decide before the playtest*). The first line of defence is the **invite code**, enforced in the application; nginx can add a second layer.

### Layer 1: `REGISTRATION_INVITE_CODE` (code, `config/game.php:55`)

Behaviour, read from `app/Http/Controllers/Auth/RegisteredUserController.php:36-46` and `resources/views/auth/register.blade.php:14`:

- **Non-empty:** the register form shows an "Invite Code" field, and `POST /register` first validates it on its own, before any other field, so a wrong code reveals nothing else (for example which emails are taken). The comparison is `hash_equals`, constant-time and case-sensitive; a missing code gets "required", a wrong one gets "That invite code is not valid."
- **Empty or unset:** no field, **open registration, no warning anywhere.**
- The code is only checked when registering. Existing accounts are unaffected by changing or rotating it.

**The value must be a random string of at least 16 characters, and never the words `true`, `false`, `null` or `empty`.** The code enforces no minimum length, and the line is `(string) env('REGISTRATION_INVITE_CODE', '')`, where Laravel's `env()` turns those four words (and `(true)`, `(false)`, `(null)`, `(empty)`, any case) into PHP values *before* the cast:

| `.env` says | `env()` returns | after `(string)` | Result |
|---|---|---|---|
| (unset) or `REGISTRATION_INVITE_CODE=` | `''` | `''` | open registration |
| `false` / `(false)` | `false` | `''` | **open registration** |
| `null` / `(null)` | `null` | `''` | **open registration** |
| `empty` / `(empty)` | `''` | `''` | **open registration** |
| `true` / `(true)` | `true` | `'1'` | the code is the one character `1` |
| `abc` | `'abc'` | `'abc'` | gated (and 3 characters is far too short) |

(`vendor/laravel/framework/src/Illuminate/Support/Env.php:252-277`.) Use hex or base62 only: a `#` starts a comment, `$` interpolates, a space needs quotes, and request input is trimmed, so a code with leading or trailing spaces could never match.

Generate and set it (the leading space keeps it out of shell history; paste the output into `.env`, then apply):
```bash
 openssl rand -hex 16                                  # 32 hex characters
php artisan config:clear && php artisan config:cache   # an edit to .env does nothing until config is re-cached
```

**Rotate** by putting a new random value in `.env` and re-caching config. The old code stops working on the next request; accounts already created are untouched. Hand the new code to the next testers. One code is shared by all testers, so it can only be revoked for everyone at once.

**Brute force:** `POST /register` carries `throttle:6,1` (`routes/auth.php:18-19`: 6 requests a minute per IP, counted whether or not the code was right) and, behind nginx, the `cb_auth` limit of 10 a minute. That is the only brake on guessing the code, which is why it has to be long and random. (If a proxy ever sits in front of nginx without `trustProxies`, every visitor shares one IP and the throttle locks everybody out together: see *Item images*.)

**What it does not do:** one person can still register several accounts with the same code (F-01 to F-03), and the bot farm (ADR-006 audit finding B-01: one strong account can take all 36 bots) was accepted by the owner **for the invite-only closed test only**. Do not open registration beyond invited testers without revisiting both.

**Watch for rings during the playtest.** Since ADR-005, a paid win is a `combat_logs` row with `xp_change > 0`, and no pair should show more than 6 of them in 24 hours. Pairs that sit at the cap day after day are the ones to look at:

```sql
SELECT attacker_id, defender_id, DATE(created_at) AS day,
       SUM(xp_change > 0) AS paid_wins, COUNT(*) AS fights
FROM combat_logs
GROUP BY attacker_id, defender_id, day
HAVING paid_wins >= 6
ORDER BY fights DESC;
```

### Layer 2 (optional): close the door at nginx too. No code change is needed

**Option 1: a shared secret on the registration URL** (testers register once, using the password you give them):
```bash
apt install -y apache2-utils
htpasswd -c /etc/nginx/cursed-battle.htpasswd invite        # prompts for the shared password
chmod 640 /etc/nginx/cursed-battle.htpasswd && chown root:www-data /etc/nginx/cursed-battle.htpasswd
```
Add to the `server { }` block, above `location /`:
```nginx
location = /register {
    auth_basic "Cursed Battle invite";
    auth_basic_user_file /etc/nginx/cursed-battle.htpasswd;
    try_files $uri /index.php?$query_string;
}
```
**Option 2: close registration** once every tester has an account: `location = /register { return 404; }`.

Either way, hand out one invite per tester and say in the invite that one account is the rule: an open door lets one person register several. A code-side allowlist (one account per invited address) is the owner's call; the options are in the security review under F-03.

---

## Item images

Item art is plain static files, committed to git and served by nginx: `public/images/items/{body,head,shield,weapon}/*.webp` (76 files, about 3 MB, 512x512 transparent WebP). `items.image` holds the path relative to `public/` (for example `images/items/weapon/ancientspire.webp`); how the art was made and which items have none is in `docs/ITEM-IMAGES.md`.

- **They ship with the code.** `.gitignore` ignores only `/public/build`, `/public/hot` and `/public/storage`, so nothing hides `public/images/items/`. If a deploy ever copies files with `rsync` instead of `git pull`, it must not exclude `public/images/`: an inherited `--exclude` list from another project would strip the art without any error.
- **Linux is case-sensitive.** Every path is lowercase and hyphenated, with no spaces. Checked 2026-12-13: the 76 `image` values in `database/seeders/data/items.php` equal the 76 tracked files exactly (a byte-for-byte comparison against `git ls-files`, because the dev machine's Windows filesystem would hide a case mismatch). On the server: `git ls-files public/images/items | grep -E '[A-Z ]'` prints nothing and `find public/images/items -type f | wc -l` prints 76.
- **Permissions.** php-fpm (as `deploy`) checks the file exists; nginx (as `www-data`) has to read it. The recursive `chmod 755` in step 6 covers it, but prove it: `sudo -u www-data test -r /var/www/cursed-battle/public/images/items/weapon/ancientspire.webp && echo readable`. A file PHP can see but nginx cannot read gives a **broken image**, not the fallback icon.
- **Items deliberately without art** show the slot icon: the four weapons Ashenblade, Thunderclaw, Emberwing and Serpentine (`image` is NULL; the script rejected their cutouts), and the 11 starter items. That is not a bug.
- **The failure mode is silent.** `Item::imageUrl()` (`app/Models/Item.php:39-44`) returns a URL only when `public/<image>` is an existing file; otherwise it returns null and the page shows the slot icon. A wrong deploy path, a stripped directory or a case typo therefore looks like a working Market full of icons, with nothing in any log. **The smoke test must confirm that an image actually loads** in the browser's network tab, or with `curl`:
  ```bash
  curl -sI https://cursed-battle.example.com/images/items/weapon/ancientspire.webp | grep -iE '^(HTTP|content-type|content-length)'
  # HTTP/2 200 and content-type: image/webp  (nosniff is set, so a wrong type would be blocked)
  ```

### The `http://` trap behind a proxy (pre-deploy check)

`asset()` builds item-image URLs (and Vite's `/build/...` URLs) from the **request's scheme**. In this runbook's layout nginx terminates TLS on the same box and passes `HTTPS=on` to php-fpm through `fastcgi_params`, so the URLs come out `https://`. Check that your nginx really passes it: `grep -n HTTPS /etc/nginx/fastcgi_params` (not verified here; the file is part of the Ubuntu package).

If anything terminates TLS **in front of** nginx (Cloudflare, a Hetzner load balancer, another reverse proxy), php-fpm sees plain HTTP and every asset URL becomes `http://`, which an HTTPS page blocks or downgrades as mixed content. `bootstrap/app.php` does not call `trustProxies`, so `X-Forwarded-Proto` is ignored, and **`ASSET_URL` is not a way out**: Laravel reads it only through `config('app.asset_url')` (`vendor/laravel/framework/src/Illuminate/Routing/RoutingServiceProvider.php:66`) and this app's `config/app.php` has no `asset_url` key, so the variable does nothing. The same missing `trustProxies` makes every visitor share the proxy's IP, which trips the per-IP limits (`throttle:6,1` on `POST /register`, `throttle:game`).

If you add a proxy, this is a **code change for the owner to make**, not an `.env` change, and it is not made here: `$middleware->trustProxies(at: '<proxy-ip-or-cidr>')` in `bootstrap/app.php` (never `'*'` while clients can reach nginx directly), or `'asset_url' => env('ASSET_URL')` in `config/app.php` plus the variable. With the documented layout and no proxy, nothing is needed. Either way, the smoke test checks that the image URL starts with `https://`.

---

## TLS/HTTPS (strongly recommended)

Use Let's Encrypt (free) via Certbot:
```bash
apt install -y certbot python3-certbot-nginx
certbot --nginx --redirect -d cursed-battle.example.com
```

Certbot adds the `listen 443 ssl` lines and certificate paths to your nginx server block, and `--redirect` makes it add the http→https redirect (otherwise it asks interactively). Certificates renew automatically. HSTS, the `Secure` cookie flag and the `Host` catch-all in the nginx section all assume this step is done.

---

## Rollback

If a release breaks production: put the site in maintenance mode first (`php artisan down --retry=60`, if it is not already), and only `php artisan up` after the checks at the end pass. The rollback target is the commit you wrote down at the start of the release (`git rev-parse HEAD`), and the rollback for the *data* is the dump taken just before the migration (*Backups and restore*, "Real restore").

1. **Redeploy the previous release:**
   ```bash
   git checkout <previous-commit>
   composer install --no-dev --optimize-autoloader
   npm ci && npm run build
   php artisan optimize:clear
   php artisan config:cache
   php artisan route:cache
   php artisan view:cache
   php artisan event:cache
   ```

2. **If the migration direction changed:**
   ```bash
   php artisan migrate:rollback --step=1
   ```
   (Adjust `--step` to undo multiple migrations. Test rollback logic in staging first.)

   **Do not roll back the `is_bot` migration in production.** Its `down()` drops the column but leaves the 36 bot rows behind as unflagged, human-looking characters, and `BotSeeder` will not re-flag them (it skips every bot whose email already exists). Older code simply ignores the extra column, so after a *code* rollback the schema can stay as it is: the bots then behave as ordinary players (no "Mercenary" tag), and with the old code there is no `game:restore-bots`, so hurt bots stay hurt. Roll that migration back on a **dev** database only, followed by `migrate:fresh --seed`. In production the way back from a bad migration is the pre-deploy dump.

   **The seeders never delete items or bots.** They only add and update rows, plus the four retired placeholder jobs, deleted by name. A code rollback therefore leaves the 91 items, 25 occupations and 36 bots in the database; older code should not mind (not tested), and a re-deploy is a no-op for them.

3. **Clear application cache:**
   ```bash
   php artisan cache:clear
   php artisan view:clear
   ```

---

## Pre-deployment checklist

**DO NOT run any of these yet. This is a reference list to review before you deploy.**

**The release commit**
- [ ] The commit you are shipping is committed and pushed (`git status` clean on the machine you release from, so nothing you tested is missing from `git pull`), and CI is green on exactly that commit: Pint, and Pest on **MySQL 8.0** (`.github/workflows/ci.yml`).
- [ ] The full suite is green **on MySQL**, not only the default run. `phpunit.xml` pins in-memory SQLite, which cannot see MySQL-only errors, for example "BIGINT UNSIGNED value is out of range" (error 1690), which the opponent level window needed `CAST(level AS SIGNED)` to avoid (`app/Services/OpponentService.php:166`). CI's `tests` job covers it. To run it yourself, set `DB_CONNECTION=mysql DB_HOST DB_PORT DB_DATABASE DB_USERNAME DB_PASSWORD` in the shell, **pointing at a scratch database only**: the suite uses `RefreshDatabase` and wipes whatever it is aimed at. Never the live database.
- [ ] `npm ci && npm run build` succeeds and produces `public/build/manifest.json` (it is gitignored, so `git pull` never delivers it: build it in CI or locally and copy it up, or build on the server). Vite 7 needs Node 20.19+ or 22.12+.
- [ ] `composer install --no-dev --optimize-autoloader` succeeds, `composer audit --locked` and `npm audit --omit=dev` have been read.
- [ ] `php artisan route:cache` succeeds in a scratch checkout (closure routes are serialised; not yet run for this project), and `php artisan migrate --force` has run cleanly against a copy of the previous schema or a fresh scratch database.

**Data and gates**
- [ ] `database/seeders/data/bots.php` holds the **final, owner-confirmed evasive table** (header says "CONFIRMED BY THE OWNER (2026-12-13)") *before the first production seed*; `BotSeeder` never rewrites an existing bot ([step 3b](#3b-seed-reference-data-and-the-bot-opponents)).
- [ ] The first deploy seeds **before** registration is reachable (B-04), and `php artisan env` prints `production` before `db:seed`.
- [ ] `REGISTRATION_INVITE_CODE` is set to 32 random hex characters, and `REQUIRE_VERIFIED_EMAIL=false` unless the backfill SQL has been run on purpose.
- [ ] Item images: 76 tracked files, lowercase, readable by `www-data`; no deploy `rsync` excludes `public/images/` (*Item images*).
- [ ] Nothing terminates TLS in front of nginx, or `trustProxies` has been added (*Item images*, "The `http://` trap"); `ASSET_URL` is not a substitute.

**The server**
- [ ] `.env` is configured with real DB credentials, `APP_ENV=production`, `APP_DEBUG=false`, and a fresh `APP_KEY`; every key in the reference table is set or deliberately omitted
- [ ] Database is created and user has full privileges; MySQL runs InnoDB (`SELECT @@default_storage_engine;`)
- [ ] Migrations are reviewed; rollback paths are clear (the `is_bot` migration is never rolled back in production)
- [ ] A queue worker is **not** required (verified: nothing queues a job); `php artisan queue:restart` stays in the release routine anyway
- [ ] The scheduler cron is installed in the deploy user's crontab, and `php artisan schedule:list` shows both `game:regen-tick` and `game:restore-bots`
- [ ] Storage permissions are correct (`bootstrap/cache`, `storage` writable by php-fpm)
- [ ] nginx config syntax is valid (`nginx -t`)
- [ ] TLS/HTTPS is configured (Certbot or manual cert)
- [ ] `.env` is mode 600 and owned by `deploy` (`stat -c '%a %U' .env`)
- [ ] HSTS, `nosniff` and `X-Frame-Options` are present, and both cookies are `secure` (the `curl` check in the nginx section)
- [ ] An unknown `Host` gets no answer (`curl -H 'Host: evil.example'` returns `000`)
- [ ] The mail decision is recorded: SMTP, or manual password resets with `MustVerifyEmail` left off
- [ ] Registration is gated (*Registration gate*), one invite per tester
- [ ] Database backups are in place: the backup log file exists and is owned by `deploy`, and one dump has been produced *and restored* (pre-deployment safety net)
- [ ] Monitoring/alerting is set up (optional; nice to have)
- [ ] A rollback plan exists (previous release commit, migration rollback steps)

---

## Post-deploy smoke checklist

**DO NOT run any of this yet; nothing in this document has been executed.** Run it against the real server after a release, in this order, ideally through the maintenance `--secret` bypass before `php artisan up`. You need **two accounts**: a faction pick is permanent, so one account cannot show both factions. The invite code is the real one (never written in this repo).

0. **Preconditions.** `curl -fsS -o /dev/null -w '%{http_code}\n' https://cursed-battle.example.com/up` and `/login` both print `200`; the seed counts in [step 3b](#3b-seed-reference-data-and-the-bot-opponents) are right; `schedule:list` shows both jobs.
1. **Register with an invite code.** Account A at `/register`, with the right code. You land on the faction page with no character yet.
2. **Create the character / pick each faction.** A picks **Cinder Dominion**, then register account B (a different email) and pick **Tidebound Reach**. A new character starts with 100 gold, 100 health, 10 energy. The pick is permanent.
3. **Market shows each faction's own wares.** A sees the universal items plus the Cinder Dominion ones (for example Ashen Scimitar) with a "Cinder Dominion only" tag, and none of Tidebound's; B sees the reverse (for example Tidebound Axe). Check the four slot tabs.
4. **Work.** Start a shift on A (about 5 minutes at level 1; the character is busy meanwhile and cannot trade or fight). There is no collect button: the session resolves lazily when you next load a game page after it ends, and the gold and XP arrive then.
5. **Train.** Start a session (5 energy, about 5 minutes at level 1) and confirm the stat rose.
6. **Market buy and equip, and an image loads.** Buy something affordable with the starting gold (for example Rusty Dagger, 50) and equip it. The 11 starters show the slot icon on purpose. Then open any catalogue card (level 3 and up, cards are listed above your level; for example Ancientspire on the Weapon tab) and confirm in the browser's **Network tab** that `/images/items/weapon/ancientspire.webp` returns `200`, type `image/webp`, over `https://` with no mixed-content warning. The four weapons without art (Ashenblade, Thunderclaw, Emberwing, Serpentine) show the icon: expected. A page full of icons and no image requests means the art did not deploy (*Item images*).
7. **Battle a bot.** `/battle` reveals an opponent with a small **Mercenary** tag (the first search is free; the level window is plus or minus 2). Re-roll once and read the price: 10 gold, then 20, 40, 80 (`OpponentService::REROLL_BASE`, doubling). Fight one. A fresh level-1 character wins about 30% of fights against a level-1 evasive bot (ADR-006).
8. **Lose once, see the Hospital.** Keep fighting until you lose. The status bar then shows a red hospital badge with the time left as relative text (for example "in 30 minutes"; it is not a ticking clock), and `/hospital` explains the lockout. Attacking is blocked for 30 minutes; Work, Train and Market still open.
9. **Confirm the regen tick and `game:restore-bots` both ran.** After the next 5-minute mark: `grep -c 'game:regen-tick'` and `grep -c 'game:restore-bots'` on `/var/log/cursed-battle-cron.log` are both at least 1; the health and energy values on the status bar rose (+10 health, +1 energy, capped); and the hurt-bot query from *Regen cron verification* returns no rows. Nothing is written to `laravel.log` by these jobs.
10. **The invite gate rejects a wrong code.** Log out, open `/register`, submit a wrong code, then an empty one: "That invite code is not valid." and "required", and `SELECT COUNT(*) FROM users` is unchanged. This is also the check that the gate is not accidentally open (*Registration gate*).
11. **`/login` returns 200** (`curl` above), then `php artisan up` if you were testing behind the bypass.

Afterwards: the two smoke accounts are real rows, they count in the landing and Home headcounts, and the bot fights are in `combat_logs`. Leave them as testers or remove them deliberately from `/profile`; deleting an account cascades its combat logs.

---

## Monitoring & logs

### Application log
With `LOG_STACK=daily` the file is dated:
```bash
tail -f /var/www/cursed-battle/storage/logs/laravel-$(date +%F).log
```

### nginx access/error
```bash
tail -f /var/log/nginx/access.log
tail -f /var/log/nginx/error.log
```

### php-fpm error log
```bash
tail -f /var/log/php8.3-fpm.log
```

### MySQL slow queries (optional)
In `/etc/mysql/mysql.conf.d/mysqld.cnf`:
```ini
slow_query_log = 1
slow_query_log_file = /var/log/mysql/slow-query.log
long_query_time = 2
```

### Cron execution log (recommended; the regen verification step reads it)
Add `>> /var/log/cursed-battle-cron.log 2>&1` to the cron instead of `/dev/null`:
```
* * * * * cd /var/www/cursed-battle && php artisan schedule:run >> /var/log/cursed-battle-cron.log 2>&1
```
Create the file **before** switching the cron line over. `deploy` cannot create files in `/var/log`, and a failed redirection means the command is never run, so a missing log file would stop regen silently, the exact failure this document's opening callout warns about:
```bash
install -o deploy -g deploy -m 0640 /dev/null /var/log/cursed-battle-cron.log
```

### Health check

`GET /up` is Laravel's built-in health route (`bootstrap/app.php`, `health: '/up'`): it answers 200 once the application has booted and 500 otherwise. Point an external uptime monitor at `https://<your-domain>/up` every 1–5 minutes, and make it part of the release routine:
```bash
curl -fsS -o /dev/null -w '%{http_code}\n' https://cursed-battle.example.com/up       # 200
curl -fsS -o /dev/null -w '%{http_code}\n' https://cursed-battle.example.com/login    # 200
```
What `/up` does **not** tell you: whether the database is reachable, or whether the regen cron is running. Both fail without changing the response. The cheap answer for the database is a listener on Laravel's `DiagnosingHealth` event that runs `DB::select('select 1')` and throws on failure; for regen, `Schedule::command('game:regen-tick')->everyFiveMinutes()->pingOnSuccess($heartbeatUrl)` reports to a dead-man's-switch service that alerts when the pings stop. Both are small code changes to make deliberately, not part of this document's scope.

### Log retention

- **Application log:** the default `LOG_STACK=single` appends to one `storage/logs/laravel.log` forever. In production use one file per day and keep two weeks (`config/logging.php` already defines the `daily` channel and reads `LOG_DAILY_DAYS`):
  ```env
  LOG_CHANNEL=stack
  LOG_STACK=daily
  LOG_DAILY_DAYS=14
  LOG_LEVEL=info
  ```
- **nginx, php-fpm, MySQL:** the Ubuntu packages install their own `logrotate` rules; check they exist (`ls /etc/logrotate.d`) rather than assuming.
- **The two logs this document adds** (`cursed-battle-cron.log`, `cursed-battle-backup.log`) need a rule of their own, `/etc/logrotate.d/cursed-battle`:
  ```
  /var/log/cursed-battle-cron.log /var/log/cursed-battle-backup.log {
      weekly
      rotate 8
      compress
      missingok
      notifempty
  }
  ```
  The cron log gains one line per task per run, plus `No scheduled commands are ready to run.` on the idle minutes (`ScheduleRunCommand.php:146`): a few tens of KB a day, so weekly rotation keeps it small.
- Do not log request bodies or credentials; nothing in the application does today, so keep it that way when adding logging.

### Error tracking (options — none is installed)

1. **Nothing extra** — the daily log plus `tail -f` (`php artisan pail` is a dev dependency and is not installed by `composer install --no-dev`). Enough for a handful of invited testers if someone reads the log every day.
2. **A push on critical errors, no new dependency:** `config/logging.php` already defines a `slack` channel at `critical` level. `LOG_STACK=daily,slack` plus `LOG_SLACK_WEBHOOK_URL=<incoming-webhook>` sends the worst errors to a channel you already read.
3. **A hosted tracker** (Sentry, Flare, Laravel Nightwatch): grouping, release tracking, alert rules — but a new Composer dependency, and stack traces (which can carry user emails) leave the server. That is a dependency and privacy decision for the owner; it is deliberately not added by the hardening pass.

Whichever you choose, do it before the playtest opens: the first bug report you want is the one a tester never had to write.

---

## Notes

- This runbook assumes a fresh Hetzner VPS. Adjust paths, usernames, and domains to your setup.
- Session, cache, and queue all use the `database` driver — suitable for MVP. If scaling later, move to Redis.
- The scheduler cron (`schedule:run`) is the single most important line — without it, regen and bot healing break silently.
- Nothing here is an approved pipeline: `.github/workflows/deploy.yml.example` is an inactive, unrun draft of a manual (`workflow_dispatch`) SSH deploy. Copy it to `deploy.yml` only when you approve a deploy.
- Confirm staging deployment works before running in production.
- Security review with the exact findings behind the hardening above: `docs/audits/security-review-2026-09-29.md`. Run `composer audit --locked` and `npm audit --omit=dev` before each release and read the result.
- Keep backups of your database before and after each release.
