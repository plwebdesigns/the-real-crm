# The Real CRM

[![CI](https://github.com/plwebdesigns/the-real-crm/actions/workflows/ci.yml/badge.svg)](https://github.com/plwebdesigns/the-real-crm/actions/workflows/ci.yml)
[![License: MIT](https://img.shields.io/badge/License-MIT-blue.svg)](LICENSE)

![PHP 8.4+](https://img.shields.io/badge/PHP-8.4%2B-777BB4?logo=php&logoColor=white)
![Laravel 13](https://img.shields.io/badge/Laravel-13-FF2D20?logo=laravel&logoColor=white)
![Filament 5](https://img.shields.io/badge/Filament-5-FDAE4B)
![Livewire 4](https://img.shields.io/badge/Livewire-4-FB70A9?logo=livewire&logoColor=white)
![Tailwind CSS 4](https://img.shields.io/badge/Tailwind_CSS-4-06B6D4?logo=tailwindcss&logoColor=white)

**Live demo:** [https://therealcrm.longoapps.com](https://therealcrm.longoapps.com) (redirects to `/login`). That site is the staging demo, not production. Click around and edit freely. The nightly 3:00 AM Eastern reset runs only when `APP_ENV=staging` and `DEMO_NIGHTLY_RESET=true`. Forge on the demo site must set `DEMO_NIGHTLY_RESET=true` or the reset stops after this deploys. Production prohibits `migrate:fresh`, `db:wipe`, and `migrate:rollback`. See [docs/deployment.md](docs/deployment.md).

A Laravel and Filament CRM for a multi-office realty team. Agents work leads and sales in their office, office managers run that office, a broker has the same firm-wide access as a super admin and also works their own deals, and a super admin edits the whole firm without taking leads.

The panel lives at `/`. Sign in at `/login`.

## Screenshots

Agent dashboard: year-to-date sales, commission, pipeline, and assigned leads. The sidebar is Dashboard, Leaderboard, Leads, Sales, and Tasks.

![Agent dashboard for demo@example.com](docs/screenshots/agent-dashboard.png)

Leads, with All / Working / Lost / Closed tabs.

![Leads list](docs/screenshots/leads.png)

Sale form. Price and commission percent calculate gross commission, then the brokerage fee, then each agent's net. Seeded sales are one agent at 100%. Splits have to total 100%.

![Sale form with commission split](docs/screenshots/sale-commission.png)

Super admin analytics for every office, with a period and a location filter.

![Firm analytics](docs/screenshots/analytics.png)

Downtown office manager's agent list. All six people are Downtown. Settings for this role is Agents, intake endpoints, and action plans, plus a read-only view of lead statuses, sale statuses, and lead sources. Brokers and super admins can edit those lookups and Locations.

![Downtown agents, scoped to one office](docs/screenshots/office-scope.png)

## Demo accounts

These accounts work on the [live demo](https://therealcrm.longoapps.com/login). All five use **`Password123`**.

| Role | Email | What you should see |
|---|---|---|
| Super admin (firm-wide) | `superadmin@example.com` | All offices. Lands on Analytics. Can manage every role, every office, and the lookup tables. |
| Broker (firm-wide, also works deals) | `broker@example.com` | Same edits as a super admin, in every office, including lookups, intake secrets, users, and emailing commission statements. Also has a personal dashboard. Lands on Dashboard. Three Downtown leads and one closed sale are assigned to this account. Not in the intake round-robin. |
| Downtown office manager | `downtownadmin@example.com` | Downtown only. Analytics, Agents, intake, action plans, and Office settings for that office. Can view firm-wide lead statuses, sale statuses, and lead sources, and cannot edit them. Deactivates agents instead of deleting them. Downtown is set so agents see only their own leads. |
| Westside office manager | `westsideadmin@example.com` | Same tools as Downtown, scoped to Westside. Westside leaves the shared pipeline on, so agents there see every Westside lead. |
| Agent | `demo@example.com` | Personal dashboard (your sales, commission, and assigned leads). Downtown limits agents to leads assigned to them, so this account does not see another Downtown agent's leads. Can create and edit those assigned leads and sales, and cannot delete them. The sidebar has no Analytics, Agents, or Settings. |

Seeded sample data: **550 leads** and **132 sales** across Downtown and Westside. Each of the 11 office users (the demo agent, both office managers, and 8 filler agents) receives 50 leads and 12 sales. The broker has no office, plus **3 Downtown leads** and **1 closed sale** assigned by hand. Intake adds 3 more leads on top of the 550.

## Extra seeded agents

`php artisan db:seed` also creates **8 filler agents** (4 Downtown, 4 Westside) with random names and emails. Their password is **`password`**. Emails change when you seed a fresh database.

## What the product does

**Dashboard (agents, office managers, and brokers)**
Year-to-date closed sales, volume, net commission, pending pipeline, lead counts (assigned / working / lost / closed %), and a "My leads" table. Stats link into the matching Leads or Sales tabs. A broker lands here. A super admin does not have this page and lands on Analytics.

**Leads**
Contact plus buyer, seller, rental, or other type, status, source, assigned agents, and property preferences. Tabs: All / Working / Lost / Closed. **Create related lead** copies the person and flips buyer and seller (rental and other stay the same) so one client can be two opportunities, one sale each. Leads keep an activity log and uploaded documents.

Office managers, brokers, and super admins can move a lead to the trash and restore it. Agents cannot delete a lead, and a trashed lead disappears from their lists, search, the board, and direct links. The sale, tasks, activities, documents, and action-plan enrollment stay on the row. While the lead is trashed they drop out of dashboards, analytics, the board, search, and task lists, and an open task cannot be completed. Restore puts that same record back. A broker or super admin can permanently delete a trashed lead that has no sale. A lead that still has a sale cannot be permanently deleted. A repeat intake of a trashed person does not create a second lead and does not restore the old one. It logs the inquiry and tells that office's managers.

**Sales**
One sale per lead. Price and commission percent calculate gross commission, then a **$250 fixed brokerage fee** (`BROKERAGE_FEE` and `BROKERAGE_FEE_TYPE`, fixed or percent), then agent splits that must total 100%. Closed sales require a close date. Sales can hold documents.

**Milestones and calendar**
A pending sale gets the office's default milestone template the first time a contract date is saved. Each step is a number of days before or after the contract date or the expected close. Open steps that still use that offset move when either date changes. A completed step, a skipped step, or a date someone typed by hand stays put. Closing the sale completes the Closing step. Cancelling it skips the steps that are still open. Every dated step is also a Deadline task, so `tasks:send-due-reminders` covers it. A closed or cancelled sale stops those reminders. Today lists milestones due on or before today, plus the viewer's showings from earlier today through the next seven days.

Calendar is in the sidebar for agents, office managers, brokers, and super admins. A super admin does not get Today, and does get Calendar. Agents see closings, milestone dates, and showings for the sales and leads they can already open. Office managers see their office. Brokers and super admins see the firm and can filter by office. Pipeline lists pending sales with the contract date, expected close, next open milestone, and how many steps are overdue.

Office managers edit the template for their office under Settings. Brokers and super admins edit every office. The seeded steps, which an office can change, are under contract (contract date +0), inspection (+10), appraisal (+14), financing contingency (+21), clear to close (expected close −3), and closing (0). Those offsets stay as entered. When a contract-anchored step would fall after clear to close, its due date is pulled back to the clear-to-close date. A template with no clear-to-close step is pulled back to the expected close instead. A date someone set by hand is left alone. Showings are logged on the lead. Neither a milestone change nor a sale status change starts an action plan.

**Leaderboard**
Top agents by closed volume for the selected period. A broker or super admin can include every office. Everyone else sees their own office.

**Tasks**
Call, email, and text follow-ups on a lead or sale. `tasks:send-due-reminders` is scheduled every 15 minutes. Reminders are queued (the default queue is `database`): an in-app notification for the assignee, and an email when they have opted in. The default mailer is `log`.

**Lead intake**
Office admins publish an intake endpoint for a lead source. New leads rotate through that office's routing pool. See [Lead intake](#lead-intake) for the queue worker and the curl examples.

**Action plans**
Office admins build an ordered list of call, email, and text steps. A plan can start when a lead is created, optionally only for one lead type or source, or when a lead moves to a status. Agents enroll a lead from the leads list, one row or a selection. The tasks show up in My Tasks and Today with a plan badge. See [Action plans](#action-plans).

**Analytics (office managers, brokers, and super admins)**
Office- or firm-scoped sales and lead totals, a closed-volume chart, per-agent performance, and lead-source revenue. Speed to lead is the average and median time from assignment to an agent's first activity, per agent and per source. Brokers and super admins also get an office comparison and a location filter. Agents do not open Analytics. A super admin lands there after sign-in. A broker can open it and lands on the personal dashboard instead.

**Settings**
- Super admin and broker: **Locations**, **Agents** (every role, including deactivate and reactivate), **Intake endpoints** (secrets included), **Action plans** (including firm-wide), and create/edit/delete for **Lead statuses**, **Sale statuses**, **Lead sources**, and sale-status checklists.
- Office manager: **Agents** in their office (create and edit agents, deactivate and reactivate them; no hard delete), **Office settings** for that office, **Intake endpoints** and **Action plans** for that office. They can open the firm-wide lookup tables and cannot change them.
- Broker and super admin also edit **Office settings** for any office, and the same switch is on the location form. It defaults off. When it is on, agents in that office see, edit, and log activity only on leads assigned to them. Tasks, activities, and lead documents follow the lead. Unassigned leads stay visible to office managers, brokers, and super admins. Sales stay assigned-only for agents either way. The leaderboard and speed-to-lead analytics still include teammates.
- Agent: no Settings group.

Office managers manage agents in their own office. They cannot assign the office manager, broker, or super admin roles.

**Roles in short**
Each user has one role on `users.role`: Agent, Office manager, Broker, or Super admin. Agents and office managers belong to one office. Brokers and super admins have no office and can edit every office. A broker can also be assigned to leads and sales and earn commission. A super admin does not take leads. Intake round-robin assigns agents only, so a broker gets leads by manual assignment. Deactivating a user blocks sign-in and leaves their leads and sales in place.

## Lead intake

An office manager opens **Settings → Intake endpoints**, picks a lead source such as Website, and chooses which agents are in the routing pool. The plain secret is shown once on the edit screen and in a notification. Rotating the secret turns the old one off immediately. Agents cannot open this screen. A broker or super admin sees every office and can see and rotate the secret. Brokers are not offered in the routing pool and are skipped if a membership row points at them.

The endpoint answers `202` and creates the lead on the queue. A new lead gets the endpoint's office and source, the New status, and a note that says `Inquiry received via <source>`. Active pool members take turns. Paused agents stay in the pool and are skipped. If nobody is available, the lead stays unassigned and the office managers are notified. Super admins and brokers are not notified. Paused agents, deactivated users, and anyone who is not an agent are skipped. The assignee gets an in-app notification, an email when they opted in to follow-up emails, and a "Call new lead" task due in five minutes. The same email or phone in that office does not create a second lead: the repeat is logged on the original lead and a follow-up task is opened.

The default queue is `database` and the default mailer is `log`. Nothing is delivered until a worker is running:

```bash
php artisan queue:work
```

Failed attempts are retried, then stored in `failed_jobs`.

These demo secrets are fixed sample values for the seeded endpoints, not production credentials.

| Office | URL | Secret |
|---|---|---|
| Downtown | `POST /api/intake/11111111-1111-4111-8111-111111111111` | `demo-downtown-intake-secret` |
| Westside | `POST /api/intake/22222222-2222-4222-8222-222222222222` | `demo-westside-intake-secret` |

Bearer token:

```bash
curl -X POST "http://127.0.0.1:8000/api/intake/11111111-1111-4111-8111-111111111111" \
  -H "Authorization: Bearer demo-downtown-intake-secret" \
  -H "Content-Type: application/json" \
  -H "Accept: application/json" \
  -d '{"first_name":"Ada","last_name":"Lovelace","email":"ada@example.com","message":"Looking for a 3 bedroom."}'
```

HMAC-SHA256 of the raw body, with no bearer token:

```bash
BODY='{"first_name":"Ada","last_name":"Lovelace","phone":"305-555-0100"}'
SIG=$(printf '%s' "$BODY" | openssl dgst -sha256 -hmac "demo-downtown-intake-secret" | awk '{print $2}')
curl -X POST "http://127.0.0.1:8000/api/intake/11111111-1111-4111-8111-111111111111" \
  -H "X-Intake-Signature: $SIG" \
  -H "Content-Type: application/json" \
  -H "Accept: application/json" \
  -d "$BODY"
```

Send `external_id` when the vendor already has an id. Posting that same id again returns the original lead and creates nothing new. Email or phone is required. An invalid payload is `422`. A missing or wrong secret is `401`.

## Import leads

An office manager opens **Leads → Import** and uploads a UTF-8 CSV, up to 10 MB and 10,000 rows. A broker or super admin picks the office first. Agents cannot import. The file is stored on the private disk. Column mapping can start from a saved preset or from **The Real CRM**, **Follow Up Boss (All Columns)**, or **BoldTrail / kvCORE**. Real exports sometimes use a slightly different header; unmapped columns are ignored, and the mapping can be saved for that office.

The preview counts rows that will be created, rows that fail validation, and duplicates, including soft-deleted leads. Nothing is written until the preview is confirmed. Duplicates are skipped unless the importer chooses update. A skipped trashed lead stays in the trash. Update restores a trashed match and then writes the mapped fields. Unknown statuses and sources fail that row. Blank cells use the default status (New) and the **CSV Import** source.

Assignment is either a column (agent email, or a unique name in the office) or round-robin through agents picked for the batch. Round-robin uses the same compare-and-swap cursor as intake, so two workers cannot take the same turn. Paused and deactivated agents are not in the round-robin list. A named column may still assign a paused agent. Deactivated, unknown, and ambiguous agents leave the lead unassigned and record a warning. The import does not create the intake "Call new lead" task. Agent notifications and action-plan enrollment are off unless the importer turns them on. Enrollment applies only to leads the batch creates.

The run is queued in chunks of 200. The importer gets an in-app notice when it finishes, and can download a CSV of the row results. **Import history** lists the batch. Undo soft-deletes leads that batch created, unless a sale was added later, restores mapped fields from a snapshot unless someone edited them again, and removes the activities and plan tasks that batch wrote.

Sample files are in [`docs/imports`](docs/imports). `the-real-crm-leads.csv` includes a repeated email, the address `trashed@example.com` (soft-delete a lead with that email before importing to see a trashed duplicate), a status the CRM does not have, and a row with no email or phone. The other two samples use the header names from the vendor articles: [Follow Up Boss export](https://help.followupboss.com/hc/en-us/articles/360015269133-Export-Contacts-to-a-Spreadsheet) and [BoldTrail import and export](https://help.insiderealestate.com/en/articles/3330181-boldtrail-importing-exporting-your-contacts). Follow Up Boss does not document how the latest 50 notes are packed into a cell. This import treats `Notes 1`, `Calls 1`, and `Texts 1` as separate activities, and splits one cell into several activities when blocks are separated by a blank line. BoldTrail status names such as "New Lead" fail until they match a status in the CRM or the cell is left blank so the default applies.

The server's upload limit has to allow a 10 MB request. The default queue is `database`, so a worker has to be running (`php artisan queue:work`) before a confirmed import finishes.

## Action plans

An office manager opens **Settings → Action plans** and adds ordered steps. A broker can change every plan, including firm-wide ones, and can enroll a lead. Each step is a call, email, or text, due a number of hours or days after the lead is enrolled. The note can include `{first_name}` and `{source}`. Those are filled in once, when the tasks are created. Editing a step later does not change tasks that already exist.

A plan starts on its own for a new lead, or when a lead moves to a chosen status. Lead type and source are optional filters. Agents can also enroll from the leads list, or remove a lead from a plan. A lead can be on a plan once until that enrollment ends. After it ends, the same plan can be started again.

Tasks go to the lead's first assigned agent. If the lead has no agent, they go to the person who enrolled them. If neither exists, the task stays unassigned, `needs_admin_assignment` is set, and it shows as **Needs assignment** on the tasks list. An office manager can assign it from there. Those tasks skip the reminder command until someone owns them.

The remaining open tasks are deleted when the lead is marked lost, a sale is created, an agent removes the lead, or the plan is turned off. Completed tasks stay.

The seeded Downtown plans are **New buyer 14-day** and **Contacted check-in**. The demo agent has open tasks from both, including ones due today.

## REST API

Version 1 lives at `/api/v1`. It uses a Sanctum bearer token, the same office and role rules as the panel, and it does not replace lead intake. `POST /api/intake/{endpoint}` is unchanged and still uses the endpoint secret or HMAC signature.

Open the schema at `/docs/api`. That page is public when `APP_ENV` is `local` or `staging`. In production it requires a signed-in panel user or a bearer token. The committed copy is [`docs/api/openapi.yaml`](docs/api/openapi.yaml). Import [`docs/api/The-Real-CRM-API-v1.postman_collection.json`](docs/api/The-Real-CRM-API-v1.postman_collection.json) and [`docs/api/The-Real-CRM-API-v1.postman_environment.json`](docs/api/The-Real-CRM-API-v1.postman_environment.json) into Postman, then paste a token into the `token` variable. Nothing in this repo publishes that collection to a Postman workspace.

Mint a token on your profile (every role) or, for Zapier and other integrations, under **Settings → Integration tokens** (office managers, brokers, and super admins). The plaintext is shown once. An integration token is owned by the person who created it. An optional office pin only removes offices; it cannot grant a role or an office the owner does not already have. Deactivating that person turns their tokens off. Tokens do not expire until they are revoked.

Abilities are `leads:read`, `leads:write`, `tasks:read`, `tasks:write`, `activities:read`, `activities:write`, `sales:read`, and `lookups:read`. Full access stores `*`. Both the ability and the policy have to allow the call. A missing ability is `403`. A lead, task, activity, or sale outside the caller's office or assignment is `404`.

The limit is **120 requests per minute per token** (`API_V1_PER_MINUTE`). A `429` response includes `Retry-After`. Intake keeps its own limit.

`POST` accepts an `Idempotency-Key` header (max 255 characters). The same user, path, body, and query string replay the stored response for 24 hours. A different body or query string is `409`.

Creating a lead runs the normal lead-created hook, so a matching action plan enrolls the new lead the same way the lead form does. Duplicates call `Lead::findDuplicateInOffice()` (email wins, the match is office-scoped, and trashed leads count). `on_duplicate` defaults to `reject`, which returns `409` and the existing lead when the caller can see it. `skip` returns `200` and writes nothing. `update` writes the submitted fields and, when the match is in the trash, restores it first. A duplicate the caller cannot see is `409` without the lead body, and nothing is written.

Sales are read-only. `POST`, `PUT`, `PATCH`, and `DELETE` return `405`. Logging an activity does not send email. Outbound webhooks are not in this version.

On the [live demo](https://therealcrm.longoapps.com/login), sign in as `demo@example.com` / `Password123`, create a token with lead read access, and list that agent's Downtown leads:

```bash
curl "https://therealcrm.longoapps.com/api/v1/leads" \
  -H "Authorization: Bearer YOUR_TOKEN" \
  -H "Accept: application/json"
```

The same call with a token for `downtownadmin@example.com` returns the Downtown office. A token for `demo@example.com` does not include another Downtown agent's leads, because that office limits agents to assigned leads. Locally, use `http://127.0.0.1:8000` in place of the demo host.

## Security

Sign-in can require a second factor, and the audit log records who changed or exported what.

**Multi-factor authentication.** The profile page offers an authenticator app (time-based codes and 8 recovery codes). Email codes are built, but they stay off until `MFA_EMAIL_CODES=true` and a real mailer replaces the default `log` mailer. Codes are sent immediately, not queued. Super admins, brokers, and office managers have to finish setup before they can use the panel. Agents do not, unless Office settings has **Require MFA for everyone in this office** turned on. Turning that off does not disable MFA someone already set up. Brokers and super admins with no office follow the role rule only.

`MFA_ENFORCEMENT=on` is the default. Production stays on. The public demo host sets `MFA_DEMO_MODE=true` (see `.env.example`). Demo mode forces enforcement off and blocks enrollment, remembered devices, and email codes for every account, with a message on the profile page, so a visitor cannot lock a shared demo login. While demo mode is on, audit rows store a null IP and user agent, and a failed login stores a masked email such as `j***@example.com`. When `APP_ENV` is `production` or `prod`, in any capitalization and with surrounding spaces ignored, `MFA_DEMO_MODE` is ignored and a warning is written to the log. The check reads the application environment, so it still applies after `config:cache`. The application still boots.

Authenticator codes are accepted only for the current 30-second step and the one on either side. Five wrong codes in a minute, ten in an hour, or twenty in a day lock verification until that window ends. The lock is written to the audit log, and the user plus their office managers, brokers, and super admins are notified immediately. The message says when the lock expires and to ask an office manager or broker to unlock it. That same message is shown on the sign-in challenge for an authenticator code and for a recovery code. An admin reset and `mfa:reset` clear the lock. Users with permission to reset MFA also get **Unlock MFA**, which clears the lock and writes `mfa_unlocked` without turning MFA off. A password prompt for someone without MFA allows five tries a minute, counted per user and IP. Ten password failures in an hour, or twenty in a day, lock password confirmation until that window ends, with a message that says when it expires and who can unlock it. That lock is written to the audit log. Password failures use their own counters, so they leave the authenticator-code limit unchanged. Unlock MFA, Reset MFA, and `mfa:reset` clear that person's password counters for every address they tried from.

Passing the challenge sets a session flag that lasts until logout or a password change, so the panel does not ask again every 15 minutes. The challenge page sends someone on only when that flag is set, so a fresh token step-up by itself cannot bounce them between the challenge and the dashboard. Finishing authenticator enrollment, and saving a new password on the profile page, sets the flag. A remembered device sets that same flag and nothing else. Creating an API token still asks for a fresh code, or the current password when MFA is off, unless this session already entered a code or password in the last 15 minutes. Laravel's separate "Remember me" checkbox still has to pass the MFA challenge on the next visit. Revoking a token does not ask again. API requests that already have a bearer token do not go through the login challenge.

When `MFA_EMAIL_CODES` is off, an email-code enrollment does not count as MFA. App and recovery codes still work. An account that only had email codes is not sent to a challenge it cannot finish. An admin reset is how that person enrolls an authenticator app again.

Office managers can reset MFA for agents in their office. Brokers and super admins can reset anyone except themselves. A reset also clears remembered devices and browser sessions. If the only super admin is locked out, the break-glass command below clears the account. That row is attributed to the console, with no user id and a note that it was the break-glass CLI:

```bash
php artisan mfa:reset superadmin@example.com
```

**Audit log.** Settings → Audit log is visible to office managers, brokers, and super admins. Agents do not get the page or the navigation item. An office manager sees that office only. A row from another office, or a firm-wide row with no office, is not found. Brokers and super admins see every office. The log records creates, edits, deletes, restores, and permanent deletes for leads, sales, commission splits, users, offices, action plans, milestone templates, saved lists, intake endpoints, and API tokens, plus sign-ins, MFA changes, exports, document downloads, bulk actions, and CSV import or undo. Passwords, tokens, and MFA secrets are stored as `[redacted]` / `[changed]`. Lead notes are marked changed and are not copied in full. Rows cannot be edited or deleted in the app. A daily prune removes rows older than 24 months. The lead activity timeline is unchanged.

CSV downloads prefix a cell with `'` when it starts with `=`, `+`, `-`, `@`, a tab, or a carriage return, so a spreadsheet does not treat the cell as a formula. Plain numbers, including negatives such as `-12.50`, are left as numbers. The audit log, commission statements, analytics exports, and the import error report share that helper.

The application refuses updates and deletes on audit rows. That does not stop a database login that can write SQL. On deploy, use a database user that cannot `UPDATE` or `DELETE` `audit_logs`, or add triggers that reject those statements. This repository does not ship those triggers.

## Tech stack

Versions below are the ones locked in `composer.lock` and `package-lock.json`.

| | |
|---|---|
| PHP | 8.4.1+ (`composer.json` requires `^8.4.1`, the same floor as this lockfile). |
| Laravel | 13.29 |
| Filament | 5.7 |
| Livewire | 4.4 |
| Tailwind CSS | 4.3, built with Vite 8.2 |
| Database | MySQL or MariaDB, as in `.env.example`. SQLite works locally. PHPUnit uses in-memory SQLite. |
| Tests and style | PHPUnit 12.5, Laravel Pint 1.30 |

## Engineering notes

**Action plans.** `ActionPlanEnroller` writes every step's task when a lead is enrolled (`due_at` is the enrollment time plus the step offset). New-lead plans wait until the lead's agents are known: intake saves the lead, round-robin attaches the agent, then the lead update starts the plan, so the task is assigned to that agent. A Filament create starts the plan after the form saves the agent list. A lead with no agent and no enroller gets `needs_admin_assignment`, and an admin assigns that task from the tasks list. Stopping a plan deletes only its open tasks. The existing `tasks:send-due-reminders` command is unchanged. `tests/Feature/ActionPlanEnrollmentTest.php`.

**Lead intake.** `POST /api/intake/{endpoint}` is queued (`ProcessIntakeLead`) and does not use the session. The bearer secret is stored as a SHA-256 hash. The same secret is also encrypted with the application key so an `X-Intake-Signature` HMAC of the raw body can be checked; a one-way hash cannot verify an HMAC. Round-robin locks the routing pool row and advances `assignment_cursor` with a compare-and-swap. `leads.assigned_at` is set when an agent is claimed.

**Office scoping.** `User::canAccessLocation()` is the check. A broker or super admin passes. Everyone else must share a non-null `location_id`. `Lead`, `Sale`, `Task`, and `User` expose a `visibleTo` scope, and Filament resources apply it in `app/Filament/Concerns/ScopesRecordsToLocation.php`, so an office manager's lists never include another office. Policies enforce the same boundary on a single record: `app/Policies/Concerns/AllowsLocationMembers.php` for leads and sales, `app/Policies/UserPolicy.php` for agents, and `app/Policies/LocationPolicy.php` for locations. `tests/Feature/Filament/LocationIsolationTest.php` covers cross-office access.

**Commission.** `Sale::grossCommissionFor()`, `brokerageFeeFor()`, and `remainingCommissionFor()` in `app/Models/Sale.php` turn price and percent into the pool left after the brokerage fee. `SaleUser::netCommissionFor()` in `app/Models/SaleUser.php` writes each agent's net when the pivot is saved. The sale form in `app/Filament/Resources/Sales/Schemas/SaleForm.php` recalculates as you type and rejects splits that do not total 100%. `tests/Feature/Models/SaleTest.php` and `tests/Feature/Filament/SaleResourceTest.php`.

**Analytics.** `app/Filament/Pages/Analytics.php` is limited to office managers, brokers, and super admins. Widgets for firm totals, closed volume, offices, lead type, agent performance, and lead source live under `app/Filament/Widgets/`. Speed to lead (`app/Support/SpeedToLead.php`) is the minutes from `assigned_at` to the first activity by an assigned agent. The "Inquiry received via ..." intake note is ignored. Average and median are shown on the leads header, the agent table, and the source table, scoped with `visibleTo()` and the period filter. Median is calculated in PHP so SQLite and MySQL agree. `tests/Feature/Filament/AnalyticsTest.php`.

## Architecture

Roles are one column on [`User`](app/Models/User.php): [`UserRole`](app/Enums/UserRole.php) (`agent`, `office_manager`, `broker`, `super_admin`). A broker or super admin has a null `location_id` and sees every office. An office manager or agent belongs to one office. `users.deactivated_at` blocks the panel without deleting the row. Lead status, sale status, and lead source are firm-wide `name` / `slug` rows. Seeded slugs are in [`LookupSeeder`](database/seeders/LookupSeeder.php). A lead is working when its status is `contacted` or `qualified`, and closed when its sale's status is `closed`. Writers of those lookups are super admins. Office managers and brokers can view them.

```mermaid
erDiagram
    Location ||--o{ Lead : office
    Location ||--o{ Sale : office
    Location |o--o{ User : office
    LeadStatus ||--o{ Lead : status
    LeadSource ||--o{ Lead : source
    Lead ||--o| Sale : "at most one"
    SaleStatus ||--o{ Sale : status
    User }o--o{ Lead : lead_user
    Sale ||--o{ SaleUser : split
    User ||--o{ SaleUser : agent
    User {
        string role
        datetime deactivated_at "nullable"
        int location_id "nullable"
    }
    Sale {
        decimal gross_commission
        decimal brokerage_fee
    }
    SaleUser {
        int commission_percent
        decimal net_commission
    }
```

**Office and roles.** List queries opt in. [`LeadResource`](app/Filament/Resources/Leads/LeadResource.php), [`SaleResource`](app/Filament/Resources/Sales/SaleResource.php), [`TaskResource`](app/Filament/Resources/Tasks/TaskResource.php), and [`UserResource`](app/Filament/Resources/Users/UserResource.php) use [`ScopesRecordsToLocation`](app/Filament/Concerns/ScopesRecordsToLocation.php), which calls `visibleTo()`. Analytics widgets call the same scope. [`User::canAccessLocation()`](app/Models/User.php) is the shared check: `seesAllOffices()` (broker or super admin) passes, and everyone else must share a non-null `location_id`. `canAdminister()` is an office manager, a broker, or a super admin. The panel is [`AppPanelProvider`](app/Providers/Filament/AppPanelProvider.php). [`Analytics::canAccess()`](app/Filament/Pages/Analytics.php) allows an office manager, a broker, or a super admin. [`LocationResource`](app/Filament/Resources/Locations/LocationResource.php) is broker and super admin, including edits. A broker signs in to the personal dashboard. A super admin signs in to Analytics.

```mermaid
flowchart TD
    req["Signed-in request"] --> mw["Authenticate and EnsurePasswordIsSet"]
    mw --> resources["Lead, sale, task, and user resources"]
    resources --> scope["ScopesRecordsToLocation calls visibleTo"]
    scope --> firm{"seesAllOffices"}
    firm -->|yes| allOffices["Every office. Broker and super admin can write"]
    firm -->|no| office["Same office. Tasks use the lead's office"]
    office --> saleCheck{"Sale query for an agent"}
    saleCheck -->|yes| assigned["Also assignedTo this agent"]
    saleCheck -->|no| officeRows["Rows in that office"]
    allOffices --> record["View or write the record"]
    assigned --> record
    officeRows --> record
    record --> policy["Laravel policy"]
    policy --> leadTask["Lead and task: canAccessLocation"]
    policy --> salePol["Sale: firm-wide, or same office and manager, or assigned"]
    policy --> userPol["User: broker or super admin, or office manager for agents in that office"]
    policy --> locPol["Location: broker or super admin"]
    policy --> lookupPol["Statuses and sources: managers view, broker or super admin writes"]
```

[`Lead::visibleTo()`](app/Models/Lead.php) returns the whole office, unless `locations.agents_see_own_leads_only` is on. Then an agent is limited to leads they are assigned to. [`Task::visibleTo()`](app/Models/Task.php) follows that lead query, so tasks, and the activity and lead-document checks, follow the lead. Office managers, brokers, and super admins are not limited by the switch. The dashboard stats and "My leads" table use the signed-in user's `leads()` and `sales()`. [`Sale::visibleTo()`](app/Models/Sale.php) shows an office manager every sale in the office, a broker or super admin every office, and an agent only sales with their `sale_user` row. [`SalePolicy`](app/Policies/SalePolicy.php) repeats that check on one record. [`LeadPolicy`](app/Policies/LeadPolicy.php) uses [`AllowsLocationMembers`](app/Policies/Concerns/AllowsLocationMembers.php). Agents still cannot delete leads or sales. [`TaskPolicy`](app/Policies/TaskPolicy.php) follows the lead's office. [`UserPolicy`](app/Policies/UserPolicy.php) lets a broker or super admin manage any user, and an office manager manage agents in their office. Deactivate and reactivate replace delete on the Agents screen. [`LocationPolicy`](app/Policies/LocationPolicy.php) lets a broker or super admin change locations. [`LeadStatusPolicy`](app/Policies/LeadStatusPolicy.php), [`SaleStatusPolicy`](app/Policies/SaleStatusPolicy.php), [`LeadSourcePolicy`](app/Policies/LeadSourcePolicy.php), and [`SaleDocumentChecklistItemPolicy`](app/Policies/SaleDocumentChecklistItemPolicy.php) let office managers view the rows and a broker or super admin change them. Downloads go through the same `view` ability: [`LeadDocumentController`](app/Http/Controllers/LeadDocumentController.php) and [`SaleDocumentController`](app/Http/Controllers/SaleDocumentController.php).

On save, [`CreateLead`](app/Filament/Resources/Leads/Pages/CreateLead.php) sets `location_id` from the signed-in agent or office manager, and [`EditLead`](app/Filament/Resources/Leads/Pages/EditLead.php) drops a submitted `location_id` so the office stays put. A broker or super admin may pick the office. Brokers appear in the agent list for every office. Super admins do not. A [`Sale`](app/Models/Sale.php) copies `location_id` and `sale_type` from its lead. [`ConstrainsUserLocationFields`](app/Filament/Resources/Users/Concerns/ConstrainsUserLocationFields.php) keeps an office manager inside their office and forces the new user to be an agent. Choosing Broker or Super admin clears `location_id`.

**Commission.** Saving a sale sets `gross_commission` to price times the commission percent, rounded to cents, then `brokerage_fee` from `config('app.brokerage_fee')`. [`config/app.php`](config/app.php) defaults that to 250 and `fixed`. [`BrokerageFeeType`](app/Enums/BrokerageFeeType.php) also allows `percent` of the gross. The fee is clamped to the range from 0 through the gross. [`SaleUser::netCommissionFor()`](app/Models/SaleUser.php) stores each agent's percent of gross minus fee, and a later change to price, percent, or fee re-saves those rows. [`SaleForm`](app/Filament/Resources/Sales/Schemas/SaleForm.php) requires at least one agent, integer splits from 1 to 100, and a total of 100. The agent list is `User::assignableForOffice()`: the viewer's office, or the lead's office for a broker or super admin, plus brokers and never super admins. The sale's own commission percent must be from 1.0 to 6.0.

**Lead to sale.** `sales.lead_id` is unique in [`create_sales_table`](database/migrations/2026_08_31_155725_create_sales_table.php), and [`Lead::sale()`](app/Models/Lead.php) is `hasOne`. The sale form only offers leads that have no sale yet. **Create related lead** inserts another lead: [`CreateLead`](app/Filament/Resources/Leads/Pages/CreateLead.php) copies name, email, phone, source, office, and agents from the `related` query parameter, and [`SaleType::relatedType()`](app/Enums/SaleType.php) swaps buyer and seller. Rental and other stay as they are. Each lead still has at most one sale.

**Tests.** Policies: [`SalePolicyTest`](tests/Feature/SalePolicyTest.php), [`LeadPolicyTest`](tests/Feature/LeadPolicyTest.php), [`UserPolicyTest`](tests/Feature/UserPolicyTest.php), [`LocationPolicyTest`](tests/Feature/LocationPolicyTest.php), and [`LeadStatusPolicyTest`](tests/Feature/LeadStatusPolicyTest.php). Cross-office panel access: [`LocationIsolationTest`](tests/Feature/Filament/LocationIsolationTest.php). [`SaleTest`](tests/Feature/Models/SaleTest.php) covers `visibleTo` for an agent, an office manager, and a super admin, plus gross commission, the $250 fee, 50/50 nets, a fee clamped to the gross, and a price edit that rewrites nets. [`SaleResourceTest`](tests/Feature/Filament/SaleResourceTest.php) rejects a second sale on a lead, and agent splits unless they sum to 100. Related leads: [`LeadResourceTest`](tests/Feature/Filament/LeadResourceTest.php) and [`LeadTest`](tests/Feature/Models/LeadTest.php).

## Local setup

You need PHP 8.4.1 or newer (`bcmath`, `ctype`, `curl`, `dom`, `fileinfo`, `intl`, `mbstring`, `openssl`, `pdo`, `tokenizer`, `xml`, `zip`, plus `pdo_sqlite` or `pdo_mysql`), Composer 2, and Node.js 20 or newer.

These steps were run on PHP 8.4: SQLite for the app in the screenshots, and MariaDB for `migrate --seed`.

```bash
git clone https://github.com/plwebdesigns/the-real-crm.git
cd the-real-crm
composer install
npm install
npm run build
cp .env.example .env
php artisan key:generate
```

### SQLite

```bash
touch database/database.sqlite
```

Set these in `.env`. SQLite reads `DB_DATABASE` and ignores `DB_HOST`. `COMPANY_NAME` is the name in the sidebar.

```dotenv
APP_NAME="The Real CRM"
COMPANY_NAME="The Real CRM"
DB_CONNECTION=sqlite
DB_DATABASE=database/database.sqlite
```

```bash
php artisan migrate --seed
php artisan serve
```

Open [http://127.0.0.1:8000/login](http://127.0.0.1:8000/login).

### MySQL or MariaDB

`.env.example` expects a database named `the_real_crm`. On Laravel Herd, user `root` with an empty password is enough, so you can leave the example `DB_*` values and run `php artisan migrate --seed`.

Ubuntu's MariaDB authenticates `root` through the system socket, so that empty password is rejected. Create a user and set `DB_USERNAME` and `DB_PASSWORD` to match:

```sql
CREATE DATABASE the_real_crm CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'crm'@'127.0.0.1' IDENTIFIED BY 'a-password';
GRANT ALL PRIVILEGES ON the_real_crm.* TO 'crm'@'127.0.0.1';
```

```dotenv
APP_NAME="The Real CRM"
COMPANY_NAME="The Real CRM"
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=the_real_crm
DB_USERNAME=crm
DB_PASSWORD=a-password
```

```bash
php artisan migrate --seed
php artisan serve
```

### Herd

Herd is optional. Park the project, set `APP_URL` to the `*.test` host Herd assigns, and open that host instead of `php artisan serve`.

### Reset demo data

`.env.example` ships `DEMO_NIGHTLY_RESET=false`, so a local `migrate:fresh` is refused until you opt in. In `.env`:

```dotenv
DEMO_NIGHTLY_RESET=true
```

Then `php artisan config:clear` if config is cached, and:

```bash
php artisan migrate:fresh --seed
```

Leave the flag false on any database you do not want wiped. The live demo at `therealcrm.longoapps.com` is `APP_ENV=staging` and needs `DEMO_NIGHTLY_RESET=true` in Forge, or the 3:00 AM reset stops. Production refuses the command even when the flag is true. See [docs/deployment.md](docs/deployment.md).

## Tests

```bash
php artisan test
```

`phpunit.xml` points PHPUnit at an in-memory SQLite database, so the suite does not use the database from `.env`. Format PHP with `vendor/bin/pint`.

## Email setup

Production mail, the queue worker, the scheduler, and what to do when they break are in [docs/deployment.md](docs/deployment.md).

Agents email a lead from the leads list, the lead edit page, or My leads. The message is queued and shows on the activity timeline immediately as an outgoing email. Outbound delivery uses whatever `MAIL_MAILER` the environment already has. Inbound reply logging is optional and can be added later.

The shipped `config/mail.php` default is still `log`. A deployed environment that sets `MAIL_MAILER=mailgun` delivers. This section does not change that default.

### Local testing

When `APP_ENV=local`, lead emails always use the `log` mailer, even if `MAIL_MAILER` is `mailgun`. Nothing is delivered. The message is still queued and still written on the lead timeline, with `meta.status` of `logged`. The success notice says **Email logged. Nothing was delivered.** The log mailer writes the message to the application log when the queue worker runs it.

`APP_ENV=testing` (PHPUnit) and every other environment follow `MAIL_MAILER`.

### Outbound

Outbound works without any inbound settings. Production that already sends through Mailgun only needs the sending variables and a queue worker:

```dotenv
MAIL_MAILER=mailgun
MAIL_FROM_ADDRESS="hello@mg.example.com"
MAIL_FROM_NAME="${APP_NAME}"

MAILGUN_DOMAIN=mg.example.com
MAILGUN_SECRET=key-your-sending-api-key
MAILGUN_ENDPOINT=api.mailgun.net

QUEUE_CONNECTION=database
```

Use `MAILGUN_ENDPOINT=api.eu.mailgun.net` for an EU domain. `MAIL_FROM_ADDRESS` must be an authorized sender on `MAILGUN_DOMAIN`. The From name on a lead email is the agent who clicked Send. The From address stays `MAIL_FROM_ADDRESS`, because Mailgun will only send from the verified domain.

If `MAILGUN_INBOUND_DOMAIN` is empty, Send still works. The dialog warns: **Inbound email isn't configured, so replies won't be logged.** Reply-To is the sending user's email, so a reply reaches that person. It is not logged on the lead.

### Inbound (optional)

Set these only when replies should be logged on the lead. `MAILGUN_WEBHOOK_SIGNING_KEY` is the HTTP webhook signing key from Mailgun (Sending → Webhooks, or Account settings → API keys). It is not `MAILGUN_SECRET`.

```dotenv
MAILGUN_WEBHOOK_SIGNING_KEY=your-http-webhook-signing-key
MAILGUN_INBOUND_DOMAIN=inbound.example.com
```

Reply-To is then `lead-{token}@MAILGUN_INBOUND_DOMAIN`. Each lead gets that token the first time someone emails them.

### DNS

Sending-domain SPF and DKIM are what let Mailgun deliver outbound mail. Skip them if that domain already sends. The names below are the usual ones. Copy the exact host and value from the domain page in Mailgun if they differ. The MX records are only for inbound replies.

| Record | Host | Value |
|---|---|---|
| TXT (SPF) | `mg.example.com` | `v=spf1 include:mailgun.org ~all` |
| TXT (DKIM) | `smtp._domainkey.mg.example.com` | The public key Mailgun shows for that domain |
| CNAME (tracking, optional) | `email.mg.example.com` | `mailgun.org` |

For optional inbound logging, add Mailgun's receiving MX records on `inbound.example.com`:

| Record | Host | Priority | Value |
|---|---|---|---|
| MX | `inbound.example.com` | 10 | `mxa.mailgun.org` |
| MX | `inbound.example.com` | 10 | `mxb.mailgun.org` |

Also add the SPF TXT Mailgun shows on that inbound host if the domain page lists one. DKIM is for mail you send. The MX records are what let Mailgun accept replies.

### Inbound route

In Mailgun, open Sending → Receiving → Create route (or Receiving → Routes).

- Expression: `match_recipient("lead-.*@inbound.example.com")`
- Action: `forward("https://therealcrm.longoapps.com/webhooks/mailgun/inbound")` using this app's public `APP_URL`
- Do not also store the message if you only want the CRM to have it. Forward is enough.

Mailgun signs that POST with `timestamp`, `token`, and `signature`. The app checks HMAC-SHA256 of `timestamp` concatenated with `token`, using `MAILGUN_WEBHOOK_SIGNING_KEY`. A timestamp more than 15 minutes off, or a signature token that was already used, is rejected with `406`. An unknown `lead-` token is ignored with `200`, so Mailgun stops retrying. The same Message-ID is stored once. Posting it again returns `200` and does not add a second activity.

The route is `POST /webhooks/mailgun/inbound`. It does not use the session CSRF token. A lead who clicks Unsubscribe hits `GET /email/unsubscribe/{lead}` with a signature that does not expire. That sets `leads.email_opt_out_at`. Send then refuses that lead and says they unsubscribed.

### Queue worker

The default queue is `database`. Outbound lead mail implements `ShouldQueue`, so it sits in the `jobs` table until a worker is running:

```bash
php artisan queue:work
```

Keep that process up (systemd, Supervisor, or the host's process manager). `queue:work` exits when the deploy replaces the code, so the process manager should restart it. Failed jobs land in `failed_jobs` after the queue's retries. `php artisan queue:failed` lists them and `php artisan queue:retry all` runs them again. The Forge worker command, the scheduler entry, and the deploy-script lines are in [docs/deployment.md](docs/deployment.md). Brokers and super admins can also open Settings → System status.

Outbound does not wait on the inbound route. Lead mail is queued either way. On `APP_ENV=local` the queued mailer is `log`, so the worker writes the message to the log and does not deliver it.

### What the CRM stores

Office managers, brokers, and super admins manage templates under Settings → Email templates. Templates belong to one office. Subject and message each have a button for every merge field (`{first_name}`, `{agent_name}`, and `{property_location}`). The button inserts that token at the cursor, or at the end of the field when it is not focused. The mailing address is `locations.address`, edited on Office settings (any office manager for their office, or a broker or super admin for any office) and on the Locations form. Every outbound footer includes that address when it is set, plus the unsubscribe link.

An outbound email is an activity with `direction` `out`. A reply is `direction` `in`. `meta` holds `subject`, `message_id`, and `status` (`queued`, `logged` when `APP_ENV` is local, or `received`). Older activities leave both columns empty. Mailgun delivered and bounced events are not applied to `meta.status` in this version.

Send does not complete an action-plan email task by itself. The dialog lists open email tasks that a plan created for that lead, and the agent checks the ones this message finishes. That marks the task complete and does not add a second "follow-up completed" activity. A reply does not complete those tasks. It notifies the assignee that the lead replied, including when the lead is in the trash. Inbound mail for a trashed lead is logged on that lead and the lead stays trashed. Trashed leads cannot be emailed.
