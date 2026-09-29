# Production Deployment Runbook (Hetzner VPS)

**⚠️ WARNING: NOT YET EXECUTED**

This document is a **reference for future deployment only**. None of these steps have been run. They are written for the day you deploy to production; don't execute them blindly — verify your VPS setup, adjust paths/IPs/domains, and test in staging first.

> ### Three things that fail silently — check them before anyone plays
> 1. **The regen cron.** Energy and health never regenerate without it, the game just quietly stops paying out, and nothing errors. Install it and *prove* it ticks: [The regen scheduler](#the-regen-scheduler-load-bearing--do-not-skip).
> 2. **`APP_DEBUG=false`** in the production `.env`. `true` renders stack traces and configuration values to every player who triggers an error.
> 3. **A backup you have restored at least once.** An untested dump is a hope, not a backup: [Backups and restore](#backups-and-restore).
>
> `scripts/win-scheduler.vbs` in the repo is a **dev-only Windows helper** (see the scheduler section). It is not part of any deployment.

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
Create `/var/www/cursed-battle/.env` with:

```env
APP_NAME="Cursed Battle"
APP_ENV=production
APP_DEBUG=false
APP_URL=https://cursed-battle.example.com

APP_KEY=<generate-a-fresh-key>
APP_LOCALE=en
APP_FALLBACK_LOCALE=en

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

MAIL_MAILER=log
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

### Mail — decide before the playtest
With `MAIL_MAILER=log` and `LOG_LEVEL=info`, **every email is silently discarded**: Laravel's log mail transport writes at `debug` level, below the `info` threshold of the log channels. The forgot-password form still tells the user "we have emailed your reset link". Pick one and write it down:

- **(a) Real mail.** Set `MAIL_MAILER=smtp`, `MAIL_HOST`, `MAIL_PORT=587`, `MAIL_USERNAME`, `MAIL_PASSWORD` and `MAIL_FROM_ADDRESS`. This is required before email verification (`MustVerifyEmail`) can ever be switched on, and for self-service password resets.
- **(b) Keep the log mailer, and reset passwords by hand.** Do not enable `MustVerifyEmail` (it would lock every existing account out, since none has a verified address). Never set `LOG_LEVEL=debug` to "see" the mail: live reset links would be written to `laravel.log`. Manual reset (start the line with a space so it stays out of shell history):
  ```bash
   php artisan tinker --execute 'App\Models\User::where("email", "<tester>")->firstOrFail()->forceFill(["password" => Illuminate\Support\Facades\Hash::make("<temporary>")])->save();'
  ```

See `docs/audits/security-review-2026-09-29.md` (S-06, S-07) for why verification cannot simply be turned on.
### Generate application key
```bash
php artisan key:generate
```
Run this **once per environment**, never as a release step: a new key invalidates every session, remember-me cookie and signed link. To rotate deliberately, put the new key in `APP_KEY` and the old one in `APP_PREVIOUS_KEYS` (comma-separated): sessions, remember-me cookies and signed links keep working, and every open Livewire page needs one reload (Livewire signs its snapshots with the current key only). Keep the key with the `.env` in your password manager.

---

## Release steps

Run these once per deployment:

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

### 4. Cache configuration & routes
```bash
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan event:cache
```

These commands precompile Laravel's configuration, routes, views, and event listeners into single files for fast loading. No re-execution at request time.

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

Energy and health regeneration runs via Laravel's scheduled command `game:regen-tick` every 5 minutes. **Without this cron, the regen system does not work.**

Add to the `deploy` user's crontab (`crontab -e`):
```
* * * * * cd /var/www/cursed-battle && php artisan schedule:run >> /dev/null 2>&1
```

This cron runs the Laravel scheduler every minute; the scheduler itself decides which commands to execute based on their configured frequency (regen ticks every 5 min).

Verify:
```bash
cd /var/www/cursed-battle
php artisan schedule:list
# should show:  */5 * * * * php artisan game:regen-tick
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
   grep -c 'game:regen-tick' /var/log/cursed-battle-cron.log   # 1 or more; grows by 1 every 5 minutes
   tail -n 3 /var/log/cursed-battle-cron.log
   ```
3. Confirm the effect, not just the log: note a character below max energy, wait for the next 5-minute mark, and check it rose by 1 energy / 10 health (capped at max). `schedule:run` must run as the `deploy` user, not root, or `storage/logs` ends up root-owned and php-fpm can no longer write to it.
4. Install **one** cron line only. Two entries double-tick regen (there is no `withoutOverlapping()`/`onOneServer()` on the schedule entry today).

If the count in step 2 stays at 0, regen is dead: check `systemctl status cron`, the crontab user, and the `cd` path before anything else.

### `scripts/win-scheduler.vbs` (dev only)

The repo ships `scripts/win-scheduler.vbs`, a Windows-only helper for the WAMP development box: registered as a per-minute Windows Scheduled Task, it runs `php artisan schedule:run` with no console window, standing in for the crontab line above. It hard-codes this developer machine's project and PHP paths. It has no role on the VPS, must not be copied there, and nothing on Linux needs it.

---

## Queue worker (optional now, load-bearing later)

Currently **no jobs are queued** — regen is a scheduled command, not a job. The queue driver is set to `database` for simplicity on this small VPS.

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

Anyone who finds the URL can register, and one person can register any number of accounts (`docs/audits/exploit-audit-2026-09-29.md`, F-01 to F-03). Email verification is off and cannot simply be switched on (*Mail — decide before the playtest*; security review S-06/S-07). For an invite-only playtest, close the door at nginx. No code change is needed:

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

## TLS/HTTPS (strongly recommended)

Use Let's Encrypt (free) via Certbot:
```bash
apt install -y certbot python3-certbot-nginx
certbot --nginx --redirect -d cursed-battle.example.com
```

Certbot adds the `listen 443 ssl` lines and certificate paths to your nginx server block, and `--redirect` makes it add the http→https redirect (otherwise it asks interactively). Certificates renew automatically. HSTS, the `Secure` cookie flag and the `Host` catch-all in the nginx section all assume this step is done.

---

## Rollback

If a release breaks production:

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

3. **Clear application cache:**
   ```bash
   php artisan cache:clear
   php artisan view:clear
   ```

---

## Pre-deployment checklist

**DO NOT run any of these yet. This is a reference list to review before you deploy.**

- [ ] `.env` is configured with real DB credentials, `APP_DEBUG=false`, and a fresh `APP_KEY`
- [ ] Database is created and user has full privileges
- [ ] Migrations are reviewed; rollback paths are clear
- [ ] `composer install`, `npm install`, and `npm run build` succeed locally
- [ ] The scheduler cron is installed in the deploy user's crontab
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
  The cron log gains one line per task per run, so it stays small.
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
- The scheduler cron (`schedule:run`) is the single most important line — without it, regen breaks silently.
- Confirm staging deployment works before running in production.
- Security review with the exact findings behind the hardening above: `docs/audits/security-review-2026-09-29.md`. Run `composer audit --locked` and `npm audit --omit=dev` before each release and read the result.
- Keep backups of your database before and after each release.
