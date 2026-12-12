# TDC Office Tasks

*(Called the Maintenance Tracker until December 2026; the repo was TDC-Maintenance-Tracker.)*

Daily, weekly, monthly, quarterly and yearly recurring office tasks for Toledo Dental Care, plus a Downtime list for slow days, with a shared completion log. Staff sign in with one office password; tasks, the log and settings are stored in a MySQL database on Hostinger.

**Live at https://tasks.toledodentalcare.app.** That name is a DNS-only CNAME record in Cloudflare (toledodentalcare.app) pointing at the Hostinger site, where it's added as a parked domain with its own HTTPS certificate. The original address, https://lightseagreen-chinchilla-404358.hostingersite.com, still works.

## Files

| File | What it is |
|---|---|
| `index.html` | The tracker itself (the page staff open). |
| `api.php` | Checks every request from the page and handles the office password. |
| `store.php` | **All** reading and writing of the database, in one place. Creates its tables on first use. |
| `tiles.php` | The two Dental Dashboard tiles (see below). |
| `tdc-shared.css`, `tdc-shared.js`, `fonts/` | The shared TDC look, copied from TDC-Office-Plan. Not edited here. |
| `config.sample.php` | Template for `config.php`, which holds the office password and database login. `config.php` is never committed. |
| `.htaccess` | Forces HTTPS and keeps `config.php` and the `.git` folder private. |

Requirements: Hostinger web hosting with PHP 8.1 or newer and MySQL (Premium or Business plans include both).

## Set up on Hostinger

### 1. Choose where it lives and turn on SSL
In hPanel, pick the website or subdomain for the tracker (for example `tasks.yourdomain.com`; a subdomain is created under **Domains → Subdomains**). Under **Security → SSL**, make sure SSL is active. The tracker always redirects to `https://`.

### 2. Create the database
**Databases → Management → Create a new MySQL database.** Note the database name, username and password. Hostinger adds a prefix such as `u123456789_` to the name and username; you'll need the full versions.

### 3. Connect this GitHub repository
**Websites → Manage → Advanced → GIT.**

1. Because this repository is private, copy the **SSH key** Hostinger shows on that page. On GitHub, open this repository → **Settings → Deploy keys → Add deploy key**, paste it, and leave "Allow write access" unchecked.
2. Back in hPanel, under **Create a New Repository**:
   - Repository: `git@github.com:MULLET156/TDC-Office-Tasks.git`
   - Branch: `main`
   - Directory: leave empty to install at the root of the site, or enter a folder name (for example `tasks`). **The folder must be empty.**
3. Click **Create**, then **Deploy**.
4. Optional, for automatic updates: click **Auto Deployment**, copy the webhook URL, and add it on GitHub under **Settings → Webhooks → Add webhook** (Payload URL = that link, event = "Just the push event"). After that, every push to `main` updates the live site.

### 4. Create `config.php`
**Files → File Manager**, open the folder from step 3, copy `config.sample.php` to `config.php`, and edit it:

```php
define('OFFICE_PASSWORD', 'the password your team will use');
define('DB_HOST', 'localhost');
define('DB_NAME', 'u123456789_tracker');   // from step 2
define('DB_USER', 'u123456789_tracker');   // from step 2
define('DB_PASS', 'the database password');
```

Pick a strong office password (at least 12 characters). Changing it later signs every device out.

### 5. Sign in and bring over your data
Open the site, sign in with the office password, then go to **Setup → Import & export → Choose file…** and pick the backup file. The preview shows what will be added; tap **Import**.

To include anything logged since the last backup, open the old claude.ai tracker, export a fresh **Full backup (.json)** from Setup, and import that file instead. Log entries you already have are skipped, so importing twice is safe.

## Your logo

The repository ships with a neutral "Your logo here" placeholder. To use your own logo:

- **For everyone, from the app:** sign in, open **Setup → Logo** and upload it (with an optional separate logo for Dark mode). It's saved in the database and also shows on the sign-in screen.
- **On the server (also shows on the sign-in screen):** in **Files → File Manager**, create a `brand` folder next to `index.html` and put `logo.png` in it (and `logo-dark.png` for Dark mode, if you have one). The `brand` folder isn't in the repository, so deploys never touch it. A logo uploaded in Setup takes priority over these files.

## Updating

Edit the files and push to `main`. With auto deployment on, Hostinger picks the change up within a minute or two; otherwise click **Deploy** in hPanel → GIT. `config.php` and the database are never touched by a deploy.

## Dental Dashboard tiles

The Dental Dashboard can show two tiles from this tracker: **Overdue tasks** and **Due this week**. They show only task names, how often each is due, dates and counts. They are off until you turn them on:

1. In the tracker, open **Setup › Dashboard tiles** and tap **Turn on and copy code**.
2. Paste the code into the Dental Dashboard's settings, with the tile addresses `https://<this site>/tdc/tiles/overdue` and `https://<this site>/tdc/tiles/due-week`.

**Copy code** copies it again, **New code** replaces it (paste the new one into the Dashboard), and **Turn off** stops the tiles. Without the right code the tracker answers "not allowed" and shows nothing. (A `TILE_TOKEN` line in `config.php` also works and wins over the Setup one.)

The numbers are kept up to date by the tracker page itself, so they refresh whenever someone has the tracker open after logging or changing a task.

## What the tracker stores

Everything lives in the tracker's own MySQL database on Hostinger. **There is no patient information**: only tasks, who did them (staff initials) and office settings. Only `store.php` reads or writes these tables, and only `api.php` and `tiles.php` call it. In the page, the "hosted data store" block in `index.html` is the only code that talks to the server.

**The data you'd move (three collections in the `tdc_docs` table):**

| Collection | One entry per | What's in it |
|---|---|---|
| `tasks` | recurring task | name; how often (Daily, Weekly, Monthly, Quarterly, Yearly, Downtime, or Optional); its order in the list; on or switched off; schedule choices (which weekdays, the day of the week, a due-by date, which quarters); subtasks and which are ticked; when it was last done, by whose initials, with any note |
| `log` | time a task was logged done | which task or list, date, staff initials, optional note, and the exact time it was saved |
| `settings` | setting | `team` (staff initials for "Logging as"), `clinic` (open days), `rules` (how early "due soon" starts for each frequency), `resets` (when a list was last marked "not done"), `logo-light` / `logo-dark` (the uploaded logo images), `tiles` (the Dashboard tile list: each active task's name, frequency and the day it turns overdue) |

**Housekeeping tables (not moved; they rebuild themselves):**

| Table | What it holds |
|---|---|
| `tdc_meta` | One counter that goes up on every change, so open pages know to refresh |
| `tdc_tokens` | Signed-in devices: a scrambled copy (hash) of each sign-in cookie and when it expires. No passwords. |
| `tdc_fails` | Wrong-password attempts per internet address, kept 15 minutes to slow down guessing |
| `tdc_secrets` | The Dashboard tile code made in Setup. The page can never read it back through its normal data calls |
| `tdc_tilerate` | How many tile requests came in each minute, for the last few minutes |

`config.php` on the server holds the office password, the database login and, optionally, the tile code. It is never in GitHub.

**Moving later.** In a later stage the tracker becomes a TDC Office module (TDC-Office-Plan PLAN.md, phase 6). Then **Setup › Import & export › Full backup** gives one file with every task, log entry and setting (team, open days, due-soon rules, resets; the logo is simply uploaded again and the tile list rebuilds itself). The module imports that file once, and this site is retired. Nothing will connect to this database directly.

## Backups

Use **Setup → Import & export → Full backup** regularly (for example monthly) and keep the file somewhere safe. Hostinger's own backups (**Files → Backups**) also cover the database.

## Security notes

- Every request to `api.php` needs the sign-in cookie, except signing in itself. Ten wrong passwords from one network blocks sign-in for 15 minutes.
- Sign-ins last 90 days per device. **Setup → Sign out** ends it on that device; changing `OFFICE_PASSWORD` ends it everywhere.
- Keep patient names and other patient information out of task notes.

## License

Copyright © 2026 Ryan A. Millet. **All rights reserved.** The code is public so it can be read, but it may not be copied, changed, sold or used without written permission. See [LICENSE](LICENSE).
