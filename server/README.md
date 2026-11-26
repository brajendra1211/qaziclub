# QAZI CLUB — server side (CRM + inquiry API)

The website is a Next.js static export (`output: 'export'`). Everything in `public/` is copied into the export, so these files ship with every build:

| Path in repo | Live path | Purpose |
|---|---|---|
| `public/api/inquiry.php` | `/api/inquiry.php` | Public form endpoint (booking, contact, footer). Scores each lead for spam and applies a per-IP rate limit. The old PIN admin actions now return `410`. |
| `public/crm/index.php` | `/crm/` | Entry point for the admin panel. It only `require`s the private panel. |
| `public/crm/assets/*` | `/crm/assets/*` | Panel CSS and JS. The panel uses a strict CSP, so it has no inline styles or scripts. |
| `public/crm/.htaccess` | `/crm/.htaccess` | Forces HTTPS and redirects the retired Next.js CRM page and `admin.php` to the new panel. |
| `public/.htaccess` | `/.htaccess` | Blocks `.git`, `src/`, `out/`, `public/` and dev files, and sets the security headers. |
| `public/images/.htaccess` | `/images/.htaccess` | Stops scripts from running in the upload folder. |
| `server/crm_private/` | `/home/qaziclub/crm_private/` | Panel code, spam rules and cron jobs. This folder lives **outside** `public_html`. |

`src/app/crm/page.js` is the old PIN-based CRM. The build still outputs it, but `/crm/index.php` takes priority, so the old page can't be reached and its API calls are retired.

## Deploying

1. Build the site and upload the export as usual. The `public/` files above are included automatically.
2. Copy `server/crm_private/{app,lib,bin}` to `/home/qaziclub/crm_private/` on the server. Then run:
   ```sh
   chown -R qaziclub:qaziclub /home/qaziclub/crm_private
   chmod 750 /home/qaziclub/crm_private
   ```
3. Do **not** copy or commit anything from `crm_private/data/` (the SQLite DB holds client phone numbers and emails, plus backups) or from `crm_private/sessions/`. Both folders are in `.gitignore`.

> ⚠ Don't deploy an older checkout. An old `public/api/inquiry.php` writes leads to a different database, so they would stop appearing in the CRM. It also brings back the insecure PIN API.

## First-time setup on a new server

```sh
mkdir -p /home/qaziclub/crm_private/data/backups /home/qaziclub/crm_private/sessions
echo 'NEW-STRONG-PASSWORD' | php /home/qaziclub/crm_private/bin/setup.php   # creates user "qaziadmin"
chown -R qaziclub:qaziclub /home/qaziclub/crm_private
# daily backup + spam/trash retention (crontab of user qaziclub)
15 3 * * * /usr/local/bin/php /home/qaziclub/crm_private/bin/daily.php >> /home/qaziclub/crm_private/data/daily.log 2>&1
```

To re-check every lead with the current spam rules, run `php bin/rescore.php`.

If you run `php` or `sqlite3` as root against the database, run the `chown` again afterwards. Otherwise PHP can't write the WAL files and the panel stops saving.

## Spam scoring (lib/spam.php)

A lead that scores at or above the threshold (default 60, set in the panel under Settings) goes to the Spam folder and does not trigger an email. A score from 30 up to the threshold only adds a "suspicious" badge. The score comes from:

- the honeypot fields (`website`, `hp`, `company_url`, `fax`)
- the blocklist
- non-browser clients
- a missing or foreign Origin/Referer header
- invalid or disposable emails, and email domains with no mail server
- fake phone numbers
- junk words or names, links, spam keywords
- a past or unrealistic event date
- a duplicate of a recent lead
- many submissions from the same IP

Tip: add a hidden `website` input to the forms in `src/` and send it in the JSON body. Bots that fill it in are caught automatically.

## AI website assistant (v3)

| Path | Purpose |
|---|---|
| `public/chat/widget.js`, `widget.css` | The chat widget (Shadow DOM). It loads on every page through `src/app/layout.js` and stays hidden until the assistant is switched on. |
| `public/api/chat.php` | Public chat endpoint. It only accepts requests whose Origin is qaziclub.com, rate-limits each IP, enforces a daily cost cap, and supports human takeover. |
| `server/crm_private/lib/ai.php` | Calls the Claude Messages API through the official PHP SDK, with tools (`save_lead`, `check_availability`, `handoff_to_human`, `flag_conversation`). |
| `server/crm_private/app/ai_admin.php` | CRM pages: AI settings, knowledge/training, the test chat, and the Live chats inbox. |

Setup on the server:

```sh
cd /home/qaziclub/crm_private
composer install
chown -R qaziclub:qaziclub .
```

Then open CRM → AI assistant, paste the Claude API key, tick "Show the assistant on the website", and click Test API.

Each chat freezes its system prompt (website text plus team knowledge) when it starts. Its history is append-only, and thinking blocks are not stored between requests. Knowledge changes apply to new chats only.
