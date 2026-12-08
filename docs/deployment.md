# Deployment

How the live CRM is hosted, and what to check when mail, the queue, or the scheduler stops. This is the runbook for the Forge site and Mailgun. It does not contain secret values.

The app is Laravel. The panel is at `/`. Health for humans is **Settings → System status** (brokers and super admins). Health for a shell is `php artisan app:health`.

## 1. Environments

`https://therealcrm.longoapps.com` is the staging **demo**, not production. It is the seeded site people click around in. It is not where real offices live.

| Site | Role | `APP_ENV` | `DEMO_NIGHTLY_RESET` |
|---|---|---|---|
| `https://therealcrm.longoapps.com` | Staging demo. Seeded data, nightly reset. | `staging` | **`true` in Forge** |
| A future production site | Real offices. No nightly reset. | `production` | unset or `false` |

Set `DEMO_NIGHTLY_RESET=true` on the demo site in Forge before or with this deploy. If it stays unset, the 3:00 AM reset stops. That is the safe direction, and it is not what the demo is for. A production site must not set the flag.

`APP_DEBUG` is `false` on the demo. `APP_URL` is `https://therealcrm.longoapps.com`.

After any env change, redeploy or run `php artisan config:cache`. Forge caches config, so the app reads `config('demo.nightly_reset')` and `config('ops.*')`, not `env()` at runtime.

## 2. Environment variables

Names and purpose only. Set the values in Forge → Site → Environment. Do not commit them.

| Variable | Purpose |
|---|---|
| `APP_ENV` | `staging` on `therealcrm.longoapps.com` (the demo). `production` only on a real-office site. |
| `APP_DEBUG` | `false` outside local development. |
| `APP_URL` | Public URL used in links inside emails. |
| `APP_KEY` | Encryption key. Already set on the site. Do not rotate it casually. |
| `DEMO_NIGHTLY_RESET` | **`true` on the demo Forge site**, or the nightly reset stops. `false` or unset on production and on any local database you do not want wiped. |
| `OPS_ALERT_EMAIL` | Optional. Where failed-job alert emails go. Sent directly, not through the queue. |
| `FORGE_HEARTBEAT_URL` | Optional. Forge heartbeat URL pinged after `app:heartbeat`. |
| `MAIL_MAILER` | `mailgun` on production. The code default is `log`, which does not deliver. |
| `MAIL_FROM_ADDRESS` | An address on the Mailgun sending domain. |
| `MAIL_FROM_NAME` | `The Real CRM`, or the company name. |
| `MAILGUN_DOMAIN` | Verified sending domain. |
| `MAILGUN_SECRET` | Mailgun sending API key. |
| `MAILGUN_ENDPOINT` | `api.mailgun.net`, or `api.eu.mailgun.net` for an EU domain. |
| `MAILGUN_WEBHOOK_SIGNING_KEY` | Mailgun HTTP webhook signing key. Not the sending key. Inbound only. |
| `MAILGUN_INBOUND_DOMAIN` | Receiving subdomain, for example `reply.longoapps.com`. Empty means replies go to the agent and are not logged. |
| `QUEUE_CONNECTION` | `database`. |
| `DB_QUEUE_RETRY_AFTER` | `180`. The default of 90 is shorter than a slow import chunk. |
| `CACHE_STORE` | `database`. Needed for `withoutOverlapping`, locks, and `queue:restart`. |
| `LOG_STACK` | `daily`, so the log rotates. |
| `LOG_LEVEL` | `warning` or `info` on production. |

Database, `APP_KEY`, and the Mailgun secrets stay in Forge. They are not listed with values here.

## 3. Forge queue worker, scheduler, and deploy script

### Queue worker

Forge → Site → Processes → Queues → New Worker, if one is not already running.

| Setting | Value |
|---|---|
| Connection | `database` |
| Queue | `default` |
| Processes | 1 |
| PHP | 8.4 |

Command:

```bash
php8.4 artisan queue:work database --queue=default --sleep=3 --tries=3 --timeout=120 --max-time=3600
```

`--timeout=120` matches the import lock. `DB_QUEUE_RETRY_AFTER=180` is longer than that timeout, so a slow chunk is not picked up twice. `--max-time=3600` recycles the worker hourly. Supervisor starts it again.

The worker writes a heartbeat even when the queue is empty. System status → Worker last seen should stay under a couple of minutes.

### Scheduler

Forge → Site → Laravel Scheduler, or Processes → Scheduler. Every minute, user `forge`:

```bash
php8.4 /home/forge/therealcrm.longoapps.com/artisan schedule:run
```

Zero-downtime deploys use `current/artisan` instead of the site-root `artisan`.

`schedule:run` runs `app:heartbeat` every minute, `tasks:send-due-reminders` every 15 minutes, and `model:prune` for idempotency keys daily. On production it does **not** run `migrate:fresh`.

Optional: turn on a Forge heartbeat for that scheduler job and set `FORGE_HEARTBEAT_URL`. The `app:heartbeat` task pings it after each run. The in-app heartbeat still works without this.

### Deploy script

After `migrate --force`, the deploy script needs:

```bash
$FORGE_PHP artisan config:cache
$FORGE_PHP artisan queue:restart
```

`queue:restart` tells the worker to exit so Supervisor loads the new code. `config:cache` is what makes env changes stick.

The deploy script must not run `migrate:fresh`, `db:wipe`, or `db:seed` on production. The guard refuses the destructive ones. Do not remove the guard to get a seed to run.

Uploaded documents and CSV files live on the local disk (`storage/app/private`). With zero-downtime deploys, `storage` has to be shared across releases. Forge does this when the storage directory is linked. Confirm it before a second release, or uploads disappear when the symlink moves.

## 4. Mailgun

Sending and inbound DNS are also in the README [Email setup](../README.md#email-setup) section. Copy the exact host and value from the domain page in Mailgun if they differ from the examples below.

### Sending DNS

Example sending domain `mg.longoapps.com`:

| Record | Host | Value |
|---|---|---|
| TXT (SPF) | `mg.longoapps.com` | `v=spf1 include:mailgun.org ~all` |
| TXT (DKIM) | `smtp._domainkey.mg.longoapps.com` | The public key Mailgun shows |
| CNAME (tracking, optional) | `email.mg.longoapps.com` | `mailgun.org` |
| TXT (DMARC, recommended) | `_dmarc.longoapps.com` | `v=DMARC1; p=none;` |

Verify the domain in Mailgun, then create a sending API key for `MAILGUN_SECRET`. `MAIL_FROM_ADDRESS` has to be an authorized sender on that domain.

### Inbound MX

Use a separate receiving subdomain, for example `reply.longoapps.com`:

| Record | Host | Priority | Value |
|---|---|---|---|
| MX | `reply.longoapps.com` | 10 | `mxa.mailgun.org` |
| MX | `reply.longoapps.com` | 10 | `mxb.mailgun.org` |

Set `MAILGUN_INBOUND_DOMAIN=reply.longoapps.com`. Inbound is optional. Outbound mail works without it. Without it, Reply-To is the agent's own address and replies are not logged on the lead.

### Inbound route

Mailgun → Sending → Receiving → Create route (or Receiving → Routes):

- Expression: `match_recipient("lead-.*@reply.longoapps.com")`
- Action: `forward("https://therealcrm.longoapps.com/webhooks/mailgun/inbound")`
- Do not also store the message

Copy the **HTTP webhook signing key** (not the sending key) into `MAILGUN_WEBHOOK_SIGNING_KEY`.

The app checks HMAC-SHA256 of `timestamp` + `token`. A timestamp more than 15 minutes off, or a reused token, returns `406`.

## 5. Health

Two views of the same checks:

```bash
php artisan app:health
php artisan app:health --json
```

Exit code `0` means nothing failed. Exit code `1` means at least one check is Fail. Warn does not fail the command. The output says `set` or `missing` for secrets. It does not print API keys, signing keys, or the Forge heartbeat URL.

| Check | OK | Warn | Fail |
|---|---|---|---|
| Environment | `production`, debug off | | Debug on in production |
| Config cached | cached | not cached | |
| Mailer | Mailgun with domain, secret, and from address set | `log` or `array` outside production | `log` or `array` in production, or Mailgun missing domain or secret |
| From address | not the placeholder | `hello@example.com` or missing | |
| Inbound | signing key and inbound domain set | either missing | |
| Scheduler | heartbeat under 3 minutes | 3–10 minutes | over 10 minutes, or never |
| Queue worker | seen under 3 minutes | 3–10 minutes | over 10 minutes, never, or the oldest pending job is over 10 minutes |
| Queue backlog | 100 or fewer | over 100 | |
| Failed jobs | 0 | 1 or more | |
| Nightly reset | off | armed outside production | armed in production |
| Database | reachable | | unreachable |

Settings → System status shows the same checks with green, amber, and red badges. Times are Eastern. The failed-jobs table lists the class, queue, failed time, and the first line of the exception.

`https://therealcrm.longoapps.com/up` only proves the app boots. Use `app:health` for mail, the queue, and the scheduler.

## 6. Common problems

**Emails stuck on "queued".** The queue worker is down or `MAIL_MAILER` is still `log`. Worker last seen on System status is old, and Forge shows the worker stopped. Start the worker. Queued mail, intake leads, and imports all wait on it.

**Reminders missing.** The scheduler is down. Scheduler last run is old or "never". Turn the Laravel scheduler back on. `tasks:send-due-reminders` runs every 15 minutes, and only emails users who opted in.

**Inbound `406`.** The signing key is wrong, or the server clock is skewed by more than 15 minutes. The signing key is the HTTP webhook key, not `MAILGUN_SECRET`.

**Import stuck on Pending.** The worker is down, or a chunk is still inside the 120 second lock. Fix the worker before retrying.

**New user never gets a verification email.** Filament's verification and password-reset emails are queued. A stopped worker or a `log` mailer blocks both. Same fix as stuck queued mail.

**Test email never arrives.** System status → Send test email queues a message to the signed-in user only. It still needs a running worker and Mailgun. Check spam, and check that From is on the Mailgun domain.

## 7. Failed jobs

A failed job is one that used its retries and landed in `failed_jobs`.

Brokers and super admins get one in-app notification per job class per 30 minutes. It names the job (for example `LeadMessage`), the queue, and the time, and links to System status. It does not include the job payload. Later failures of that class inside the 30 minutes are counted. The next alert says "and N more".

If `OPS_ALERT_EMAIL` is set, the same summary is emailed with `Mail::send`. That send is not queued, because the queue may be what failed. If Mailgun is down, the in-app notification still lands.

On System status:

- **Retry failed job** puts that job back on the queue.
- **Retry all** runs `queue:retry all`.

There is no delete action. `php artisan queue:failed` still lists them from the shell.

Shell equivalents:

```bash
php artisan queue:failed
php artisan queue:retry all
php artisan queue:retry <uuid>
```

## 8. Nightly reset guard

`routes/console.php` schedules `migrate:fresh --seed` at 3:00 AM Eastern only when both of these are true:

- `APP_ENV=staging`
- `DEMO_NIGHTLY_RESET=true` (`config('demo.nightly_reset')`)

`schedule:list --environment=production` does not list `migrate:fresh`. A plain `schedule:list` can still print the staging line. It does not run unless the environment and the flag both pass.

Separately, `migrate:fresh`, `migrate:refresh`, `migrate:reset`, `migrate:rollback`, and `db:wipe` are prohibited whenever the flag is off **or** any of these is production: `config('app.env')`, the process `APP_ENV` (`getenv` / `$_SERVER`), or `app()->environment()`. They exit with "This command is prohibited from running in this environment." and change nothing. `php artisan migrate:fresh --env=staging` does not lift that. `--env` only changes the app environment for that process. A production config value or a production server variable still blocks the command. An emergency rollback needs a deliberate code change, not an env flip.

Locally, `.env.example` leaves `DEMO_NIGHTLY_RESET=false`, so `migrate:fresh --seed` is refused until you set `DEMO_NIGHTLY_RESET=true` in `.env` and clear the config cache. Do that only on a database you are willing to wipe.

The string `false` in Forge is off. The config file does not use a plain `(bool)` cast, which would treat that string as true.

On the demo site, set `DEMO_NIGHTLY_RESET=true` in Forge or the 3:00 AM reset stops as soon as this code is deployed.

The PHPUnit suite sets `DEMO_NIGHTLY_RESET=true` with `APP_ENV=testing` so it can migrate. The CI MySQL step does the same for `migrate:rollback`. That does not weaken production.

Confirm `php artisan migrate:fresh` is refused on the server before you trust the guard. Do not "test" it by hoping the guard is deployed.

## 9. Backups

Turn on Forge database backups before real offices use the site. Confirm a backup exists and that you know how to restore it. This repo cannot see the Forge backup toggle. That check is Paul's.

The nightly reset must stay off on any database that holds real offices. Demo data and real offices should not share one database.

## 10. Smoke test

Run this on the live site after a deploy, signed in as a broker or super admin unless a step says otherwise.

1. `php artisan app:health`: every row OK or an expected Warn, exit code 0. Or open System status.
2. `php artisan schedule:list --environment=production`: reminders, prune, and heartbeat. No `migrate:fresh`.
3. Scheduler last run is under 2 minutes and keeps moving.
4. Worker last seen is under 2 minutes. Forge shows the worker Running.
5. System status → Send test email. It arrives, it is not in spam, and From is on the Mailgun domain.
6. As an agent, email a test lead at a real external address. The email arrives. Reply-To is `lead-…@reply…` when inbound is configured. This version does not add a Sent/Failed badge on the timeline. The activity still shows queued or logged.
7. Reply from that external address. Within a minute the reply is on the lead timeline, and the assignee gets an in-app "replied" notification.
8. Request a password reset for a test user. The email arrives.
9. POST a test lead to a test intake endpoint. It returns 202, and the lead appears within a minute.
10. Import a 3-row test CSV. It finishes. It does not stay on Pending.
11. Create a task due now for a user who opted in to email. Within 15 minutes there is an in-app reminder and, if they opted in, an email.
12. Email a commission statement. It arrives with the CSV attached.
13. On staging or local only: force a failed job. Brokers and super admins get one in-app alert. A repeat of that job class inside 30 minutes does not send a second alert.
14. On the server, `php artisan migrate:fresh` is refused with the prohibited message. Do not run this until the guard is deployed.
