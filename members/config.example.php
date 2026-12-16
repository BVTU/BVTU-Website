<?php
// ============================================================
//  BVTU Members Portal — Database Configuration
//
//  INSTRUCTIONS:
//  1. Copy this file and rename it to config.php
//  2. Fill in your Hostinger database credentials
//     (found in Hostinger hPanel → Databases → MySQL Databases)
//  3. config.php is gitignored — it will NEVER be uploaded to GitHub
// ============================================================

// ── Site URL (no trailing slash) ──────────────────────────────────────────────
// Used in email notifications and internal links. Update when switching domains.
define('SITE_URL', 'https://bvtu.ca');

// Put PHP errors back on screen while working on something. Leave it off or
// absent on the live site: a printed notice publishes the server's absolute
// path. Errors are written to the host's PHP error log either way.
// define('BVTU_DEBUG', true);

define('DB_HOST', 'localhost');
define('DB_NAME', 'your_database_name');   // e.g. u123456789_bvtu
define('DB_USER', 'your_database_user');   // e.g. u123456789_bvtu
define('DB_PASS', 'your_database_password');

// Security key — change this to any long random string
define('SESSION_SECRET', 'change-this-to-a-long-random-string-xyz');

// ── Claude API (for ask.php, ca-ask.php, Pro-D receipt scanning) ─────────────
// define('CLAUDE_API_KEY', 'sk-ant-...');
// Who is emailed when a Claude model retires or the site switches to a stand-in
// (see members/claude.php). Falls back to TOKEN_ALERT_EMAIL, then the admin emails.
// define('CLAUDE_ALERT_EMAIL', 'lp54@bctf.ca');

// ── Pro-D Portal ──────────────────────────────────────────────────────────────
// Email that gets admin access to the Pro-D review queue (approve/reject claims).
// Set to the president's or treasurer's email.
// define('PROD_ADMIN_EMAIL', 'your-email@bctf.ca');

// ── Mailchimp (Newsletter Archive) ───────────────────────────────────────────
// API key from Mailchimp → Account → Extras → API Keys
// define('MC_API_KEY', 'xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx-us9');

// ── CA Assistant token monitoring (ca-ask.php) ───────────────────────────────
// Monthly token budget before an alert email is sent to the union president.
// Default: 500,000 tokens/month (~$0.50 at Haiku pricing).
// Set lower for stricter monitoring, e.g. 200000 for ~$0.20/month.
// define('TOKEN_ALERT_THRESHOLD', 500000);
// define('TOKEN_ALERT_EMAIL',     'lp54@bctf.ca');

// ── Expense Reimbursement Portal ──────────────────────────────────────────────
// Email that always has admin + Local President access to the expense portal.
// Falls back to PROD_ADMIN_EMAIL if this is not set.
// define('EXPENSE_ADMIN_EMAIL', 'your-email@bctf.ca');

// ── SMTP Email (required for all site emails) ─────────────────────────────────
// Create a mailbox in Hostinger hPanel → Emails → Email Accounts, then fill in:
// define('SMTP_HOST',      'smtp.hostinger.com');
// define('SMTP_PORT',      587);                   // 587 = STARTTLS, 465 = SSL
// define('SMTP_USER',      'noreply@bvtu.ca');      // the mailbox you created
// define('SMTP_PASS',      'your-mailbox-password');
// define('SMTP_FROM_NAME', 'BVTU Member Portal');

// ── OneDrive Doc Upload (optional) ────────────────────────────────────────────
// From an Azure app registration — see the setup steps on members/onedrive.php.
// Redirect URI must be exactly: https://<your-host>/members/onedrive-connect.php
// define('MS_CLIENT_ID',     'xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx');
// define('MS_CLIENT_SECRET', 'the Value from Certificates & secrets, not the ID');
// define('MS_TENANT',        'consumers'); // personal Microsoft account

// ── Contacts / Mailchimp (optional) ───────────────────────────────────────────
// API key: Mailchimp → Account → Extras → API keys. The data centre is the
// suffix of the key itself (…-us21), so no separate setting is needed.
// Audience ID: Audience → Settings → Audience name and defaults.
// Webhook secret: any long random string you choose; it goes in the webhook URL
// and is what authenticates incoming calls, so treat it like a password.
// NOTE: the newsletter tool already uses MC_API_KEY. If it is defined above,
// do NOT add it again — PHP keeps the first definition and warns about the rest.
// Contacts shares the same key; only MC_LIST_ID and MC_WEBHOOK_SECRET are new.
// define('MC_API_KEY',        'xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx-us21');
// define('MC_LIST_ID',        'xxxxxxxxxx');
// define('MC_WEBHOOK_SECRET', 'a-long-random-string');

// ── Turnstile — the contact form's spam check (optional) ──────────────────────
// Cloudflare's alternative to a CAPTCHA. Most people never see a puzzle: it
// scores the browser in the background and passes them straight through.
//
// Setup, about two minutes:
//   1. dash.cloudflare.com → Turnstile → Add site (a free account is enough).
//   2. Domain: bvtu.ca. Widget mode: Managed.
//   3. Copy the two keys it gives you into the lines below.
//
// With these left commented out the contact form works exactly as it did, on
// the honeypot and keyword filter alone — so the form is never down waiting for
// a Cloudflare account. See inc/turnstile.php.
// define('TURNSTILE_SITE_KEY',   '0x4AAAAAAA...');  // public, appears in the page
// define('TURNSTILE_SECRET_KEY', '0x4AAAAAAA...');  // secret, never leaves the server

// ── Campaign Copy Studio / OpenAI ────────────────────────────────────────────
// Prefer the administrator-only Studio connection page to store the API key
// encrypted in the database. Alternatively define OPENAI_API_KEY here.
// API billing is separate from a ChatGPT subscription.
// define('OPENAI_API_KEY', 'your-openai-project-key');
// Optional model overrides; confirm the project has access before changing.
// define('STUDIO_OPENAI_TEXT_MODEL', 'gpt-6.3-astra');
// define('STUDIO_OPENAI_IMAGE_MODEL', 'gpt-image-2.5-sunburst');
