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
