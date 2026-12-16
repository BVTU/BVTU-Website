# Campaign Copy Studio

Administrator entry: `/members/campaign-studio.php`, linked under Content & resources on the dashboard. Existing portal login and `execIsAdmin` authorization protect the page and every API call. Regular members receive 403. No new passwords or credentials are created. The existing server-only `MC_API_KEY` is used; it is never returned to JavaScript.

The PHP adapter supports the publisher's campaign JSON schema and keeps content in MySQL (`campaign_studio`). Prior versions and remote backups are retained in `campaign_studio_history`. Revision checks reject stale saves. A MySQL advisory lock serializes hosted imports/saves/draft writes. Mailchimp has no conditional content-write API: avoid simultaneous edits in Mailchimp or the local CLI while saving remotely.

Nine initial campaigns are inserted once, only on an administrator's first Studio visit. Subsequent deploys never overwrite database copy. `studio-seeds.php` is an executable PHP data file which emits nothing if fetched directly; no public JSON copy or publisher credentials are deployed. The logo uses the original publisher's already hosted asset. Future images must be uploaded through the existing publisher; this adapter verifies Mailchimp-hosted image signatures before draft writes.

Generate a new campaign with the existing local publisher, then import its canonical JSON using **Import campaign**. Imports refuse an existing key. For a revision, download the latest copy first and use that as the canonical input for the local publisher/agent. Avoid updating a campaign separately from an older local JSON file: the site database is authoritative after an online edit. **Download copy** includes the current onscreen copy, even if unsaved.

The site's PHP renderer adapts both publisher layouts (including books and opportunity sections); it retains the copy, live text, links, original logo and mandatory footer, but HTML serialization and some spacing differ from the Node renderer. It does not guarantee pixel-identical rendering across email clients. The local suite checks plaintext parity across existing campaigns; review the actual hosted preview and Mailchimp draft before sending.

Draft writes recover campaigns via the publisher's stable title marker, preserve the existing audience segment, refuse sent/scheduled campaigns, recheck content/settings against the review snapshot, store a remote backup, and read back saved HTML/plaintext/settings. Uncertain creation remains pending and is recovered by marker lookup; it is never automatically POSTed again. If no matching campaign is found after an uncertain creation, inspect Mailchimp before repairing only that database row's pending flag. Never reset all Studio data to recover one draft.

On staging (`SITE_ENV=test`), Mailchimp writes are disabled. Import, editing, local database saves and previews work. Use staging to verify authorization and persistence with a real administrator login. Production deployment is through the existing Hostinger Git integration watching `main`; staging watches `test`.

Verification:

```
python3 tools/php-check.py members/studio-core.php members/studio-render.php members/studio-seeds.php members/campaign-studio-api.php members/campaign-studio.php members/dashboard.php tools/studio-test.php
php -d pcre.jit=0 tools/studio-test.php
node --check members/campaign-studio-client.js
```

## OpenAI generation and images

The **Create with OpenAI** panel creates new campaigns directly in shared Studio storage. Choose an explicit delivery profile from existing saved campaigns, choose announcement/newsletter, and provide a brief plus optional source notes/PDF/TXT/MD/CSV files. New campaigns get a server-generated unique key; generated copy cannot change delivery settings or campaign identity. **The open campaign** mode revises the current onscreen copy; revisions remain unsaved, can be undone, and must pass the existing revision check when saved. Questions from generation appear under Questions to resolve and are retained as non-email editor metadata.

The server-side BVTU instructions are in `members/studio-ai-instructions.php`. The model has no browsing tools and does not claim to verify links or facts. Reference file contents are sent to OpenAI with the brief. Files are processed in memory for that request and not retained as uploaded files on the site. Responses use `store:false`; this does not override OpenAI account-level data handling policies. Requests use a strict JSON schema and the existing campaign validator. No generation request sends or changes a Mailchimp campaign.

**Campaign image** generates new artwork or adapts a supplied PNG/JPEG only on an explicit button click. Results and their prompt/source-kind provenance are stored privately in the database. Applying a selected image hosts it in Mailchimp File Manager, using a hash-based name and pending/recovery guard, then adds a hero image to the unsaved onscreen campaign. The user supplies alt text. The original BVTU logo remains untouched. Staging permits OpenAI requests if configured, but refuses Mailchimp image hosting and draft writes.

### Connect OpenAI

Administrator page: `/members/studio-openai-settings.php`. Create an OpenAI project API key, enable API billing, then enter the key privately on that page. A read-only Models request checks credentials. The key is encrypted using AES-256-GCM with a key derived from the site's `DB_PASS` and `SESSION_SECRET` before database storage. It is not echoed, logged, or returned to the browser. Rotating those server secrets requires reconnecting OpenAI. Back up server config and database together. `OPENAI_API_KEY` in the server-only config is an alternative and takes precedence.

Defaults verified against current OpenAI documentation: `gpt-6.3-astra` for copy and `gpt-image-2.5-sunburst` for image generation/editing. Optional server constants `STUDIO_OPENAI_TEXT_MODEL` and `STUDIO_OPENAI_IMAGE_MODEL` override them. Project access and image organization verification remain account-dependent. Claude integration and all its existing callers are unchanged.

Rate limits: at most 20 billed AI attempts per administrator/hour, including at most five image attempts. Attempts are recorded before calling OpenAI; text token usage is recorded after a response. A per-admin database lock blocks overlapping generation requests, while ordinary copy editing remains available in other tabs. Requests are never automatically retried, including uncertain/billed timeouts. Prompt/file contents and API keys are not written to the usage table.

Additional checks: `php -d pcre.jit=0 tools/studio-ai-test.php`; `node --check members/studio-ai-client.js`; `node --check members/studio-openai-settings.js`.
