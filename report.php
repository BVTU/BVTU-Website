<?php
/*
 * report.php — the phone walkthrough after violence, a threat, an injury or a
 * near miss at work. One question per screen, reached from a QR code in the
 * staff room (/report). It can fill in the member's WorkSafeBC Form 6A.
 *
 * How the 6A is filled
 *   forms/worksafebc-form-6a.pdf is WorkSafeBC's own form, unchanged (R26/07).
 *   It is encrypted, and its permissions allow filling the form fields (bits
 *   6 and 9) but not changing the document — the same thing a person does
 *   typing into it in a PDF reader. pdf.js does exactly that in the browser:
 *   sets field values and saves, keeping WorkSafeBC's encryption. Nothing
 *   about the form itself is altered. When WorkSafeBC revises the form, the
 *   field names in FIELDS below must be checked against the new one.
 *
 * Privacy
 *   Answers never leave the device unless the member asks: for the emailed
 *   form (report-email.php, which sends and keeps nothing), or for a link to
 *   finish later (report-draft.php, which keeps only a copy encrypted on the
 *   device, under a key that lives in the emailed link: see
 *   inc/report-drafts.php). On the device they live in localStorage for
 *   KEEP_DAYS, so closing the tab does not lose them; reopening offers to pick
 *   up or start over. Finishing or starting over clears them, here and on the
 *   server. pdf.js is served from this site, not a CDN, for the same reason.
 *
 * Deliberately not on the site's usual chrome: no nav bar, no search, a close
 * button back to the full guide. It is built for a phone held in one hand.
 */
require_once __DIR__ . '/inc/env.php';
reportItOr404();
require_once __DIR__ . '/inc/sd54-schools.php';
require_once __DIR__ . '/inc/turnstile.php';

$schools = sd54Schools();

/* The directory this script lives in, as the browser sees it. /report/ (the
 * QR address with a trailing slash) would otherwise resolve every relative
 * URL below — the form, pdf.js, the email endpoint — under /report/. Taken
 * from SCRIPT_NAME so the staging copy under /test/ works the same way. */
$base = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/report.php'))), '/') . '/';
$h = function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };
$jsonFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE;
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
  <meta name="theme-color" content="#0e3d24">
  <title>Report It — Bulkley Valley Teachers' Union</title>
  <meta name="description" content="Step by step, on a phone or computer, after violence, a threat, an injury or a near miss at work — and help filling in your WorkSafeBC Form 6A.">
  <meta name="robots" content="noindex">
  <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Assistant:wght@400;600;700;800&display=swap">
  <base href="<?= $h($base) ?>">
  <link rel="icon" href="favicon.ico">
  <style>
    :root {
      --g: #1b6b42; --gd: #0e3d24; --gl: #e3f5eb; --ink: #0d1e14; --mute: #5a7060;
      --line: #aed4be; --bg: #f6faf7; --warn-bg: #fff6e0; --warn: #6b4a00;
    }
    * { box-sizing: border-box; }
    [hidden] { display: none !important; }
    html, body { margin: 0; height: 100%; }
    body { font-family: 'Assistant', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
           color: var(--ink); background: var(--bg); -webkit-text-size-adjust: 100%; }
    .rw { display: flex; flex-direction: column; min-height: 100vh; min-height: 100dvh; max-width: 520px; margin: 0 auto; background: #fff; }
    @media (min-width: 560px) { body { padding: 1.5rem 0; } .rw { min-height: calc(100dvh - 3rem); border-radius: 18px; box-shadow: 0 8px 28px rgba(0,0,0,.12); overflow: hidden; } }

    .rw-top { display: flex; align-items: center; gap: .5rem; padding: .7rem .75rem .6rem; background: var(--gd); color: #fff; padding-top: max(.7rem, env(safe-area-inset-top)); }
    .rw-top button, .rw-top a { appearance: none; border: 0; background: transparent; color: #fff; width: 44px; height: 44px; border-radius: 50%;
                                display: flex; align-items: center; justify-content: center; font-size: 1.5rem; text-decoration: none; cursor: pointer; flex-shrink: 0; }
    .rw-top button:disabled { visibility: hidden; }
    .rw-top .rw-later-open { width: auto; border-radius: 22px; padding: 0 .85rem; font-size: .92rem; font-weight: 700; border: 1.5px solid rgba(255,255,255,.45); height: 36px; }
    .rw-later { position: fixed; inset: 0; z-index: 50; background: rgba(0,0,0,.45); display: flex; align-items: flex-end; justify-content: center; }
    .rw-later-box { background: #fff; width: 100%; max-width: 520px; border-radius: 18px 18px 0 0; padding: 1.4rem 1.25rem max(1.25rem, env(safe-area-inset-bottom)); max-height: 100dvh; overflow-y: auto; }
    @media (min-width: 560px) { .rw-later { align-items: center; } .rw-later-box { border-radius: 18px; } }
    .rw-later-box h2 { margin: 0 0 .4rem; }
    .rw-bar { flex: 1; height: 6px; background: rgba(255,255,255,.2); border-radius: 3px; overflow: hidden; }
    .rw-bar i { display: block; height: 100%; width: 0; background: #8fe0b0; transition: width .25s; }

    .rw-stage { flex: 1; padding: 1.75rem 1.25rem 1rem; overflow-y: auto; }
    .rw-step { display: none; animation: rwIn .22s ease-out; }
    .rw-step.on { display: block; }
    @keyframes rwIn { from { opacity: 0; transform: translateX(16px); } to { opacity: 1; transform: none; } }
    .rw-back-anim { animation-name: rwInBack; }
    @keyframes rwInBack { from { opacity: 0; transform: translateX(-16px); } to { opacity: 1; transform: none; } }

    .rw-kicker { font-size: .78rem; font-weight: 800; letter-spacing: .08em; text-transform: uppercase; color: var(--g); margin: 0 0 .5rem; }
    .rw-step h1 { font-size: 1.65rem; line-height: 1.2; font-weight: 800; margin: 0 0 .6rem; color: var(--gd); }
    .rw-step p { font-size: 1.08rem; line-height: 1.5; margin: 0 0 1rem; }
    .rw-sub { color: var(--mute); }

    .rw-choices { display: grid; gap: .65rem; margin-top: 1.25rem; }
    .rw-choice { appearance: none; text-align: left; font: inherit; font-size: 1.12rem; font-weight: 700; color: var(--gd);
                 background: #fff; border: 2px solid var(--line); border-radius: 14px; padding: 1rem 1.1rem; min-height: 58px; cursor: pointer; width: 100%; }
    .rw-choice small { display: block; font-weight: 400; font-size: .9rem; color: var(--mute); margin-top: .15rem; }
    .rw-choice.sel { border-color: var(--g); background: var(--gl); }
    .rw-choice:active { transform: scale(.98); }
    .rw-choices.two { grid-template-columns: 1fr 1fr; }
    .rw-choices.two .rw-choice { text-align: center; }

    .rw-field { margin: 1rem 0 0; }
    .rw-field label { display: block; font-weight: 700; font-size: .95rem; margin: 0 0 .35rem; color: var(--gd); }
    .rw-field input, .rw-field textarea, .rw-field select {
      width: 100%; font: inherit; font-size: 1.1rem; padding: .8rem .9rem; border: 2px solid var(--line); border-radius: 12px; background: #fff; color: var(--ink); }
    .rw-field textarea { min-height: 9rem; resize: vertical; line-height: 1.45; }
    .rw-pad { display: block; width: 100%; aspect-ratio: 3 / 1; background: #fff; border: 1.5px solid var(--line); border-radius: 12px;
              touch-action: none; cursor: crosshair; margin: 1rem 0 .5rem;
              background-image: linear-gradient(transparent calc(75% - 1px), #c9d3cd calc(75% - 1px), #c9d3cd 75%, transparent 75%); }
    .rw-pad-clear { appearance: none; border: 0; background: none; color: var(--g); font: inherit; font-weight: 700; cursor: pointer; padding: .3rem 0; }
    .rw-field input:focus, .rw-field textarea:focus { outline: none; border-color: var(--g); box-shadow: 0 0 0 3px rgba(27,107,66,.15); }
    .rw-row { display: grid; grid-template-columns: 1fr 1fr; gap: .65rem; }
    .rw-row-3 { grid-template-columns: 1fr 1fr 4.5rem; }
    .rw-chips { display: flex; flex-wrap: wrap; gap: .45rem; margin: .6rem 0 0; }
    .rw-chip { appearance: none; font: inherit; font-size: .95rem; font-weight: 600; border: 1.5px solid var(--line); background: #fff; color: var(--gd);
               border-radius: 999px; padding: .45rem .9rem; cursor: pointer; }
    .rw-chip.sel { background: var(--g); border-color: var(--g); color: #fff; }
    .rw-check { display: flex; gap: .7rem; align-items: flex-start; font-size: 1.05rem; padding: .8rem .9rem; border: 2px solid var(--line); border-radius: 12px; margin-top: .6rem; }
    .rw-check input { width: 1.4rem; height: 1.4rem; margin: .1rem 0 0; accent-color: var(--g); flex-shrink: 0; }
    .rw-to-more { margin: 0 0 .4rem 1rem; padding-left: .9rem; border-left: 2px solid var(--line); }
    .rw-to-more > .rw-field:first-child { margin-top: .6rem; }

    .rw-list { list-style: none; padding: 0; margin: 1rem 0; }
    .rw-list li { display: flex; gap: .8rem; align-items: center; font-size: 1.1rem; padding: .85rem 0; border-top: 1px solid #e2e8e4; }
    .rw-list li:first-child { border-top: 0; }
    .rw-num { flex-shrink: 0; width: 2.1rem; height: 2.1rem; border-radius: 50%; background: var(--g); color: #fff; font-weight: 800; display: flex; align-items: center; justify-content: center; }

    .rw-big { display: flex; align-items: center; justify-content: center; gap: .5rem; width: 100%; font: inherit; font-size: 1.12rem; font-weight: 800;
              border-radius: 14px; padding: 1rem; min-height: 56px; text-decoration: none; cursor: pointer; border: 2px solid var(--g); margin-top: .7rem; }
    .rw-big.solid { background: var(--g); color: #fff; }
    .rw-big.line { background: #fff; color: var(--g); }
    .rw-big:disabled { opacity: .5; }
    .rw-phone { font-size: 1.9rem; font-weight: 800; color: var(--gd); text-decoration: none; display: block; margin: .25rem 0 .1rem; }
    .rw-note { background: var(--warn-bg); color: var(--warn); border-radius: 12px; padding: .8rem .95rem; font-weight: 700; font-size: 1rem; margin: 1rem 0; }

    .rw-review { list-style: none; padding: 0; margin: 1rem 0 0; }
    .rw-review li { border-top: 1px solid #e2e8e4; padding: .7rem 0; display: flex; gap: .75rem; align-items: flex-start; }
    .rw-review .k { font-size: .8rem; font-weight: 800; letter-spacing: .04em; text-transform: uppercase; color: var(--mute); }
    .rw-review .v { font-size: 1rem; white-space: pre-wrap; word-break: break-word; }
    .rw-review .t { flex: 1; min-width: 0; }
    .rw-review button { appearance: none; border: 0; background: none; color: var(--g); font: inherit; font-weight: 700; cursor: pointer; padding: .2rem; }
    .rw-err { color: #9b1c1c; font-weight: 700; margin-top: .75rem; }
    .rw-ok { color: var(--g); font-weight: 800; margin-top: .75rem; }

    .rw-foot { padding: .75rem 1.25rem; padding-bottom: max(.9rem, env(safe-area-inset-bottom)); border-top: 1px solid #e2e8e4; background: #fff; position: sticky; bottom: 0; }
    .rw-foot .rw-big { margin: 0; }
    .rw-foot[hidden] { display: none; }
    .cf-turnstile { margin-top: .8rem; }
  </style>
</head>
<body>
<div class="rw">
  <header class="rw-top">
    <button type="button" id="rw-back" aria-label="Back" disabled>&#8592;</button>
    <div class="rw-bar" aria-hidden="true"><i id="rw-bar"></i></div>
    <button type="button" class="rw-later-open" id="rw-later-open" hidden>Finish later</button>
    <a href="health-safety-report.php" aria-label="Close" id="rw-close">&#215;</a>
  </header>

  <main class="rw-stage" id="rw-stage">
    <noscript>
      <p>This walkthrough needs JavaScript. <a href="health-safety-report.php">Read the full guide instead.</a></p>
    </noscript>

    <!-- ── Start ─────────────────────────────────────────────────────── -->
    <section class="rw-step" data-id="start">
      <p class="rw-kicker">BVTU &middot; Report it</p>
      <h1>Something happened at work?</h1>
      <p>Violence, a threat, an injury or a near miss. We'll go one step at a time.</p>
      <p class="rw-sub">Your answers stay on this device.</p>
      <p class="rw-err" id="rw-link-err" hidden></p>
      <button type="button" class="rw-big solid" id="rw-resume" hidden>Pick up where you left off</button>
    </section>

    <section class="rw-step" data-id="what" data-auto>
      <h1>What happened?</h1>
      <div class="rw-choices">
        <button type="button" class="rw-choice" data-set="what=violence">Violence or a threat</button>
        <button type="button" class="rw-choice" data-set="what=injury">An injury</button>
        <button type="button" class="rw-choice" data-set="what=nearmiss">A near miss</button>
        <button type="button" class="rw-choice" data-set="what=witness">I saw it happen, and it affected me</button>
      </div>
    </section>

    <section class="rw-step" data-id="hurt" data-auto>
      <h1>Are you hurt, or having symptoms?</h1>
      <p class="rw-sub">Physical or psychological. Now, or since.</p>
      <div class="rw-choices">
        <button type="button" class="rw-choice" data-set="hurt=yes">Yes</button>
        <button type="button" class="rw-choice" data-set="hurt=unsure">Not sure</button>
        <button type="button" class="rw-choice" data-set="hurt=no">No</button>
      </div>
    </section>

    <section class="rw-step" data-id="report6a">
      <p class="rw-kicker">Step 1</p>
      <h1>Report it on a Form 6A</h1>
      <p>It goes to your employer. No visible injury needed.</p>
      <div class="rw-note">A 6A records what happened. It does not start a claim.</div>
    </section>

    <section class="rw-step" data-id="offer" data-auto>
      <h1>Want help filling it in now?</h1>
      <p class="rw-sub">About five minutes. We'll fill in your school's details.</p>
      <div class="rw-choices">
        <button type="button" class="rw-choice" data-set="fill=yes">Yes, help me fill it in</button>
        <button type="button" class="rw-choice" data-set="fill=no">No, I'll do it later</button>
      </div>
    </section>

    <section class="rw-step" data-id="blank" data-if="fill=no">
      <h1>Get the form</h1>
      <p>Fill it in, sign it here, and give it to your principal.</p>
      <a class="rw-big line" href="forms/worksafebc-form-6a.pdf" target="_blank" rel="noopener">Open Form 6A</a>
    </section>

    <!-- ── Form 6A ───────────────────────────────────────────────────── -->
    <section class="rw-step" data-id="school" data-if="fill=yes" data-form>
      <h1>Where do you work?</h1>
      <div class="rw-choices" id="rw-schools">
        <?php foreach ($schools as $i => $s): ?>
        <button type="button" class="rw-choice" data-school="<?= $i ?>"><?= $h($s['name']) ?><small><?= $h($s['town']) ?></small></button>
        <?php endforeach; ?>
        <button type="button" class="rw-choice" data-school="other">Somewhere else</button>
      </div>
      <div id="rw-school-more" hidden>
        <div class="rw-field"><label for="f-location">Work address</label>
          <input id="f-location" name="location" autocomplete="off"></div>
        <div class="rw-field"><label for="f-econtact">Principal or supervisor</label>
          <input id="f-econtact" name="econtact" autocomplete="off"></div>
        <div class="rw-field"><label for="f-ephone">School phone</label>
          <input id="f-ephone" name="ephone" type="tel" autocomplete="off"></div>
      </div>
    </section>

    <section class="rw-step" data-id="name" data-if="fill=yes" data-form>
      <h1>Your name</h1>
      <div class="rw-field"><label for="f-first">Legal first name</label>
        <input id="f-first" name="first" autocomplete="given-name" data-req></div>
      <div class="rw-row">
        <div class="rw-field"><label for="f-last">Last name</label>
          <input id="f-last" name="last" autocomplete="family-name" data-req></div>
        <div class="rw-field"><label for="f-mi">Middle initial</label>
          <input id="f-mi" name="mi" maxlength="2" autocomplete="off"></div>
      </div>
    </section>

    <section class="rw-step" data-id="job" data-if="fill=yes" data-form>
      <h1>Your job</h1>
      <div class="rw-chips" data-chips="job">
        <button type="button" class="rw-chip">Teacher</button>
        <button type="button" class="rw-chip">TTOC</button>
        <button type="button" class="rw-chip">Education Assistant</button>
        <button type="button" class="rw-chip">Counsellor</button>
        <button type="button" class="rw-chip">Teacher-Librarian</button>
      </div>
      <div class="rw-field"><label for="f-job">Job title</label>
        <input id="f-job" name="job" autocomplete="organization-title" data-req></div>
    </section>

    <section class="rw-step" data-id="dob" data-if="fill=yes" data-form>
      <h1>Your date of birth</h1>
      <div class="rw-field"><label for="f-dob">Date of birth</label>
        <input id="f-dob" name="dob" type="date" autocomplete="bday" data-req></div>
    </section>

    <section class="rw-step" data-id="address" data-if="fill=yes" data-form>
      <h1>Your mailing address</h1>
      <div class="rw-field"><label for="f-addr">Mailing address</label>
        <input id="f-addr" name="addr" autocomplete="street-address" data-req></div>
      <div class="rw-field"><label for="f-phone">Phone number</label>
        <input id="f-phone" name="phone" type="tel" autocomplete="tel" data-req></div>
    </section>

    <section class="rw-step" data-id="when" data-if="fill=yes" data-form>
      <h1>When did it happen?</h1>
      <div class="rw-row">
        <div class="rw-field"><label for="f-idate">Date</label>
          <input id="f-idate" name="idate" type="date" data-req></div>
        <div class="rw-field"><label for="f-itime">Time</label>
          <input id="f-itime" name="itime" type="time"></div>
      </div>
    </section>

    <section class="rw-step" data-id="where" data-if="fill=yes" data-form>
      <h1>Where exactly?</h1>
      <div class="rw-chips" data-chips="spot">
        <button type="button" class="rw-chip">Classroom</button>
        <button type="button" class="rw-chip">Hallway</button>
        <button type="button" class="rw-chip">Playground</button>
        <button type="button" class="rw-chip">Gym</button>
        <button type="button" class="rw-chip">Office</button>
        <button type="button" class="rw-chip">Bus</button>
      </div>
      <div class="rw-field"><label for="f-spot">Place</label>
        <input id="f-spot" name="spot" placeholder="e.g. Room 12" data-req></div>
      <div class="rw-field"><label>At your school?</label>
        <div class="rw-chips" data-pick="site">
          <button type="button" class="rw-chip" data-v="school">Yes</button>
          <button type="button" class="rw-chip" data-v="away">No, somewhere else</button>
        </div>
      </div>
      <div data-show="site=away" hidden>
        <div class="rw-field"><label for="f-awayaddr">Address, with city</label>
          <input id="f-awayaddr" name="awayaddr" autocomplete="off"></div>
      </div>
    </section>

    <section class="rw-step" data-id="how" data-if="fill=yes" data-form>
      <h1>What happened?</h1>
      <p class="rw-sub">What you saw and experienced, in order.</p>
      <div class="rw-field"><label for="f-how" class="sr">Describe how it happened</label>
        <textarea id="f-how" name="how" data-req></textarea></div>
    </section>

    <section class="rw-step" data-id="feel" data-if="fill=yes" data-form>
      <h1>Since it happened, have you noticed any of these?</h1>
      <p class="rw-sub">Tap all that fit.</p>
      <div class="rw-chips" data-multi="feel">
          <button type="button" class="rw-chip" data-v="Anxious or on edge" aria-pressed="false">Anxious or on edge</button>
          <button type="button" class="rw-chip" data-v="Trouble sleeping" aria-pressed="false">Trouble sleeping</button>
          <button type="button" class="rw-chip" data-v="Nightmares or flashbacks" aria-pressed="false">Nightmares or flashbacks</button>
          <button type="button" class="rw-chip" data-v="Jumpy or easily startled" aria-pressed="false">Jumpy or easily startled</button>
          <button type="button" class="rw-chip" data-v="Low mood or tearful" aria-pressed="false">Low mood or tearful</button>
          <button type="button" class="rw-chip" data-v="Hard to concentrate" aria-pressed="false">Hard to concentrate</button>
          <button type="button" class="rw-chip" data-v="Dreading going back" aria-pressed="false">Dreading going back</button>
          <button type="button" class="rw-chip" data-v="Angry or irritable" aria-pressed="false">Angry or irritable</button>
          <button type="button" class="rw-chip" data-v="Numb or shut down" aria-pressed="false">Numb or shut down</button>
      </div>
    </section>

    <section class="rw-step" data-id="injury" data-if="fill=yes" data-form>
      <h1>How did it affect you?</h1>
      <p class="rw-sub">Your body, and anything else you've noticed.</p>
      <div class="rw-field"><label for="f-injury" class="sr">Describe the injury or effect</label>
        <textarea id="f-injury" name="injury"></textarea></div>
      <div class="rw-field"><label>Side of your body</label>
        <div class="rw-chips" data-pick="side">
          <button type="button" class="rw-chip" data-v="Left">Left</button>
          <button type="button" class="rw-chip" data-v="Right">Right</button>
          <button type="button" class="rw-chip" data-v="Both">Both</button>
          <button type="button" class="rw-chip" data-v="Not applicable">Not applicable</button>
        </div>
      </div>
    </section>

    <section class="rw-step" data-id="told" data-if="fill=yes" data-form>
      <h1>Who did you first tell?</h1>
      <div class="rw-chips" data-pick="toldrole">
        <button type="button" class="rw-chip" data-v="Supervisor">Principal / supervisor</button>
        <button type="button" class="rw-chip" data-v="First aid">First aid</button>
        <button type="button" class="rw-chip" data-v="Office">HR</button>
        <button type="button" class="rw-chip" data-v="Other">Someone else</button>
      </div>
      <div class="rw-field"><label for="f-toldname">Their name</label>
        <input id="f-toldname" name="toldname" autocomplete="off"></div>
      <div class="rw-row">
        <div class="rw-field"><label for="f-tdate">Date</label>
          <input id="f-tdate" name="tdate" type="date"></div>
        <div class="rw-field"><label for="f-ttime">Time</label>
          <input id="f-ttime" name="ttime" type="time"></div>
      </div>
    </section>

    <section class="rw-step" data-id="super" data-if="fill=yes" data-form>
      <h1>Who was the supervisor in charge?</h1>
      <div class="rw-field"><label for="f-super">Name</label>
        <input id="f-super" name="super" autocomplete="off"></div>
    </section>

    <section class="rw-step" data-id="witness" data-if="fill=yes" data-form data-auto>
      <h1>Were there any witnesses?</h1>
      <div class="rw-choices two">
        <button type="button" class="rw-choice" data-set="witnesses=Yes">Yes</button>
        <button type="button" class="rw-choice" data-set="witnesses=No">No</button>
      </div>
    </section>

    <section class="rw-step" data-id="firstaid" data-if="fill=yes" data-form>
      <h1>Did you get first aid?</h1>
      <div class="rw-choices two">
        <button type="button" class="rw-choice" data-set="firstaid=Yes">Yes</button>
        <button type="button" class="rw-choice" data-set="firstaid=No">No</button>
      </div>
      <div data-show="firstaid=Yes" hidden>
        <div class="rw-field"><label for="f-fadate">Date</label>
          <input id="f-fadate" name="fadate" type="date"></div>
        <div class="rw-field"><label for="f-faname">First aid attendant</label>
          <input id="f-faname" name="faname" autocomplete="off"></div>
      </div>
    </section>

    <section class="rw-step" data-id="doctor" data-if="fill=yes" data-form data-auto>
      <h1>Have you seen a doctor, clinic or hospital about it?</h1>
      <div class="rw-choices two">
        <button type="button" class="rw-choice" data-set="doctor=Yes">Yes</button>
        <button type="button" class="rw-choice" data-set="doctor=No">No</button>
      </div>
    </section>

    <section class="rw-step" data-id="prior" data-if="fill=yes" data-form>
      <h1>Any recent pain or problems in that area before this?</h1>
      <div class="rw-choices two">
        <button type="button" class="rw-choice" data-set="prior=Yes">Yes</button>
        <button type="button" class="rw-choice" data-set="prior=No">No</button>
      </div>
      <div data-show="prior=Yes" hidden>
        <div class="rw-field"><label for="f-priorwhy">Please explain</label>
          <input id="f-priorwhy" name="priorwhy" autocomplete="off"></div>
      </div>
    </section>

    <section class="rw-step" data-id="ppe" data-if="fill=yes" data-form data-auto>
      <h1>Were you using any protective equipment?</h1>
      <div class="rw-choices two">
        <button type="button" class="rw-choice" data-set="ppe=Yes">Yes</button>
        <button type="button" class="rw-choice" data-set="ppe=No">No</button>
      </div>
    </section>

    <section class="rw-step" data-id="timeoff" data-if="fill=yes" data-form>
      <h1>Have you missed, or will you miss, work after the day it happened?</h1>
      <p class="rw-sub">Not counting that day itself.</p>
      <div class="rw-choices two">
        <button type="button" class="rw-choice" data-set="timeoff=Yes">Yes</button>
        <button type="button" class="rw-choice" data-set="timeoff=No">No</button>
      </div>
      <div data-show="timeoff=Yes" hidden>
        <label class="rw-check"><input type="checkbox" name="offappt"> For medical or treatment appointments</label>
        <label class="rw-check"><input type="checkbox" name="offunable"> Because I can't work</label>
      </div>
    </section>

    <section class="rw-step" data-id="extra" data-if="fill=yes" data-form>
      <h1>Anything else?</h1>
      <p class="rw-sub">Optional.</p>
      <div class="rw-field"><label for="f-extra" class="sr">Additional information</label>
        <textarea id="f-extra" name="extra"></textarea></div>
    </section>

    <section class="rw-step" data-id="review" data-if="fill=yes" data-form>
      <h1>Check your answers</h1>
      <ul class="rw-review" id="rw-review"></ul>
    </section>

    <section class="rw-step" data-id="sign" data-if="fill=yes">
      <h1>Sign it</h1>
      <p class="rw-sub">With your finger or mouse.</p>
      <canvas class="rw-pad" id="rw-pad" aria-label="Signature"></canvas>
      <button type="button" class="rw-pad-clear" id="rw-pad-clear" hidden>Clear</button>
    </section>

    <section class="rw-step" data-id="ready" data-if="fill=yes">
      <h1>Your Form 6A is ready</h1>
      <p id="rw-ready-how">Print it, sign it, and give it to your principal.</p>
      <p class="rw-err" id="rw-make-err" hidden></p>
      <div class="rw-note" id="rw-over" hidden>
        <span id="rw-over-n"></span>
        <button type="button" class="rw-big line" data-edit="how" data-back="review">Shorten it</button>
      </div>
      <a class="rw-big line" id="rw-dl" href="#" download>Save the PDF</a>
      <button type="button" class="rw-big line" id="rw-share" hidden>Share or print</button>

      <div class="rw-field" style="margin-top:1.75rem"><label for="f-email">Your email</label>
        <input id="f-email" type="email" autocomplete="email" inputmode="email" placeholder="you@example.com"></div>
      <div class="rw-field"><label>Email a copy to</label>
        <p class="rw-sub" style="margin:0">All three should get one.</p>
        <label class="rw-check"><input type="checkbox" id="rw-to-me" checked> Me</label>
        <div id="rw-to-prin-f">
          <label class="rw-check"><input type="checkbox" id="rw-to-prin" checked> My principal</label>
          <div class="rw-to-more" id="rw-psend">
            <div class="rw-field" id="rw-padmin-f" hidden><label>Which one</label>
              <div class="rw-chips" data-pick="admin" id="rw-padmin"></div>
            </div>
            <div class="rw-field" id="rw-pany" hidden><label for="f-padmin">Who</label>
              <select id="f-padmin"></select>
            </div>
            <div id="rw-pother" hidden>
              <div class="rw-field"><label for="f-oname">Their name</label>
                <input id="f-oname" autocomplete="off"></div>
              <div class="rw-field"><label for="f-oemail">Their email</label>
                <input id="f-oemail" type="email" inputmode="email" autocomplete="off" placeholder="name@sd54.bc.ca"></div>
            </div>
          </div>
        </div>
        <label class="rw-check"><input type="checkbox" id="rw-to-pres" checked> My union president</label>
        <div class="rw-to-more" id="rw-pres-f">
          <div class="rw-field"><label>Which union</label>
            <div class="rw-chips" data-pick="union">
              <button type="button" class="rw-chip" data-v="bvtu">BVTU</button>
              <button type="button" class="rw-chip" data-v="cupe">CUPE 2145</button>
            </div>
          </div>
        </div>
      </div>
      <div id="rw-ts-ready"><?= turnstileWidget() ?></div>
      <p class="rw-sub" id="rw-pwho" hidden></p>
      <button type="button" class="rw-big solid" id="rw-send" disabled>Send</button>
      <p class="rw-ok" id="rw-sent" hidden></p>
      <p class="rw-err" id="rw-send-err" hidden></p>
    </section>

    <!-- ── After the form ────────────────────────────────────────────── -->
    <section class="rw-step" data-id="copies" data-if="sentp!=yes">
      <p class="rw-kicker">Step 2</p>
      <h1>Share the copies</h1>
      <ul class="rw-list" id="rw-copies-list">
        <li><span class="rw-num">1</span> Keep one for yourself</li>
        <li><span class="rw-num">2</span> Give one to your principal</li>
        <li><span class="rw-num">3</span> Send one to your local president</li>
      </ul>
      <a class="rw-big line" id="rw-pres-bvtu" href="mailto:lp54@bctf.ca?subject=Form%206A">Email the BVTU president</a>
      <a class="rw-big line" id="rw-pres-cupe" href="mailto:president@cupe2145.ca?subject=Form%206A">CUPE 2145 members: email your president</a>
    </section>

    <section class="rw-step" data-id="worksafe" data-if="hurt!=no">
      <p class="rw-kicker" id="rw-ws-step">Step 3</p>
      <h1>Report it to WorkSafeBC too</h1>
      <p>Even if you haven't missed work. Symptoms that show up later count.</p>
      <a class="rw-phone" href="tel:+18889675377">1-888-967-5377</a>
      <p class="rw-sub">Teleclaim, Mon–Fri, 8 a.m.–6 p.m.</p>
      <a class="rw-big solid" href="tel:+18889675377">Call Teleclaim</a>
      <a class="rw-big line" href="https://www.worksafebc.com/en/claims/report-workplace-injury-illness" target="_blank" rel="noopener">Report online</a>
    </section>

    <section class="rw-step" data-id="refused">
      <h1>Told they won't take your 6A?</h1>
      <p>Keep your copy. Write down who said it, and when.</p>
      <a class="rw-big line" href="mailto:lp54@bctf.ca?subject=6A%20not%20accepted">Contact the BVTU president</a>
      <p class="rw-sub" style="margin-top:1rem">CUPE members: <a href="mailto:president@cupe2145.ca">president@cupe2145.ca</a></p>
    </section>

    <section class="rw-step" data-id="unsafe" data-auto>
      <h1>Is the work still unsafe?</h1>
      <div class="rw-choices two">
        <button type="button" class="rw-choice" data-set="unsafe=yes">Yes</button>
        <button type="button" class="rw-choice" data-set="unsafe=no">No</button>
      </div>
    </section>

    <section class="rw-step" data-id="refuse" data-if="unsafe=yes">
      <h1>You can refuse unsafe work</h1>
      <ul class="rw-list">
        <li><span class="rw-num">1</span> Tell your supervisor you're refusing, and why</li>
        <li><span class="rw-num">2</span> If it's not fixed, a second look with a worker rep</li>
        <li><span class="rw-num">3</span> Still not fixed: WorkSafeBC is called in</li>
      </ul>
      <a class="rw-big line" href="health-safety-refuse.php">The full steps</a>
    </section>

    <section class="rw-step" data-id="end">
      <h1>That's it.</h1>
      <p>Thank you for reporting it. It makes the next person safer.</p>
      <a class="rw-big line" href="health-safety-report.php">The full guide</a>
      <button type="button" class="rw-big line" id="rw-again">Start over</button>
    </section>
  </main>

  <footer class="rw-foot" id="rw-foot">
    <button type="button" class="rw-big solid" id="rw-next">Start</button>
  </footer>
</div>

<style>.sr { position:absolute; width:1px; height:1px; overflow:hidden; clip:rect(0 0 0 0); white-space:nowrap; }</style>
<div class="rw-later" id="rw-later" hidden role="dialog" aria-modal="true" aria-labelledby="rw-later-h">
  <div class="rw-later-box">
    <h2 id="rw-later-h">Finish later</h2>
    <p class="rw-sub">We'll email you a link to pick up where you left off, on any device.</p>
    <div class="rw-field"><label for="f-later-email">Your email</label>
      <input id="f-later-email" type="email" autocomplete="email" inputmode="email" placeholder="you@example.com"></div>
    <div id="rw-ts-later"><?= turnstileWidget() ?></div>
    <button type="button" class="rw-big solid" id="rw-later-send">Email me a link</button>
    <p class="rw-ok" id="rw-later-ok" hidden></p>
    <p class="rw-err" id="rw-later-err" hidden></p>
    <button type="button" class="rw-big line" id="rw-later-close">Keep going</button>
  </div>
</div>

<?php
// The page needs who can be emailed at each school, not their addresses.
$schoolsOut = array_map(function ($s) {
    $s['admins'] = array_map(function ($p) { return $p['name']; }, $s['admins'] ?? []);
    return $s;
}, $schools);
$unionsOut = array_map(function ($u) { return ['name' => $u['name'], 'president' => $u['president']]; }, reportUnions());
?>
<script>window.BVTU_SCHOOLS = <?= json_encode($schoolsOut, $jsonFlags) ?>; window.BVTU_UNIONS = <?= json_encode($unionsOut, $jsonFlags) ?>; window.BVTU_EMPLOYER = <?= json_encode(sd54Employer(), $jsonFlags) ?>;</script>
<?= turnstileScript() ?>
<script type="module">
const KEY = 'bvtu-report-v1';
const steps = [...document.querySelectorAll('.rw-step')];
const stage = document.getElementById('rw-stage');
const nextBtn = document.getElementById('rw-next');
const backBtn = document.getElementById('rw-back');
const foot = document.getElementById('rw-foot');
const bar = document.getElementById('rw-bar');

let a = {};      // answers
let cur = 0;     // index into steps
let pdfUrl = null, pdfBlob = null;
let rev = 0;           // bumped on every answer change; a PDF built from an older rev is thrown away
let building = null;   // the PDF build in progress, so two taps do not start two
let finished = false;  // reached the end: answers are gone, so no going back into them
// Any change to the form, or to who gets it, means what was sent is out of
// date: the "share the copies" step comes back.
let edits = 0;                    // counts those changes, so a send that finishes late can tell
function unsent() { delete a.sentp; delete a.sentto; edits++; }
function stale() { rev++; pdfBlob = null; unsent(); }
let ret = null;  // the review step, when editing from it

const KEEP_DAYS = 7;              // on the device; drafts on the server last 14 (inc/report-drafts.php)
// Two copies. localStorage: the device's, for coming back another day.
// sessionStorage (same key): this tab's own, for a reload, so two tabs with
// two reports never swap answers. Answers saved before Dec 2026 exist only as
// the tab copy, which is why it is also the fallback below.
let offerResume = false;          // saved answers to offer on the start screen
let resumeAt = 0;                 // where they left off
const hasAnswers = o => !!o && typeof o === 'object' && Object.keys(o).length > 0;
// Storage can be refused outright (privacy settings): even naming it throws.
// Then the walkthrough simply runs without saving.
function store(name) { try { return window[name] || null; } catch (e) { return null; } }
function readJson(name) { try { const st = store(name); return st ? JSON.parse(st.getItem(KEY) || 'null') : null; } catch (e) { return null; } }
function dropCopy(name) { try { const st = store(name); if (st) st.removeItem(KEY); } catch (e) {} }
const fresh = o => !!o && typeof o.t === 'number' && Date.now() - o.t <= KEEP_DAYS * 864e5;
function load() {
  const nav = (performance.getEntriesByType && performance.getEntriesByType('navigation')[0]) || null;
  const reload = !!nav && nav.type === 'reload';
  let tab = readJson('sessionStorage');
  // Both copies carry the time they were saved and expire alike. A tab copy
  // with no time is from before Dec 2026; it is honoured only on a reload of
  // the tab that made it, then re-saved with one.
  const legacy = !!tab && tab.t === undefined && reload;
  if (tab && !fresh(tab) && !legacy) { dropCopy('sessionStorage'); tab = null; }
  // A reload carries straight on, with this tab's own answers.
  if (reload && tab && !tab.ask && hasAnswers(tab.a)) { a = tab.a; cur = tab.cur || 0; keepDevice = !!tab.kd; return; }
  let s = readJson('localStorage');
  if (s && !fresh(s)) { dropCopy('localStorage'); s = null; }
  if (!s && tab && hasAnswers(tab.a)) s = tab;
  // Anything else asks first, wherever they stopped: on a shared device, the
  // next person must not land in, or quietly carry on with, someone's answers.
  if (s && hasAnswers(s.a)) {
    a = s.a; resumeAt = Math.max(1, s.cur || 0); offerResume = true; cur = 0;
    // Until they choose, a reload must ask again, not take the shortcut above.
    // The tab copy is marked rather than removed: it may be the only copy.
    if (tab && hasAnswers(tab.a)) { try { const st = store('sessionStorage'); if (st) st.setItem(KEY, JSON.stringify(Object.assign({}, tab, { ask: true, t: tab.t || Date.now() }))); } catch (e) {} }
  }
}
// One saved walkthrough per device: the last one touched. Each report has its
// own id (a.rid), so clearing one never removes another's saved copy.
let gen = 0;                      // bumped whenever the answers are cleared
let keepDevice = false;           // opened from a link while another report is saved here: leave that one be
function save() {
  if (steps[cur] && steps[cur].dataset.id === 'end') return;   // finished: nothing to come back to
  if (offerResume) return;                                    // not chosen yet: leave the saved copy alone
  if (hasAnswers(a) && !a.rid) a.rid = hex(crypto.getRandomValues(new Uint8Array(8)));
  const t = Date.now();
  // The tab copy remembers keepDevice, so a reload goes on protecting the other report.
  const copies = { localStorage: JSON.stringify({ a, cur, t }), sessionStorage: JSON.stringify({ a, cur, t, kd: keepDevice }) };
  (keepDevice ? ['sessionStorage'] : ['localStorage', 'sessionStorage']).forEach(name => { try { const st = store(name); if (st) st.setItem(KEY, copies[name]); } catch (e) {} });
}
// keepDraft: the answers being cleared may be someone else's, left on a shared
// device; their emailed link must go on working.
function forget(keepDraft) {  // answers only; the screen stays where it is
  if (a.draftId && !keepDraft) dropDraft(a.draftId);
  const mine = readJson('localStorage');
  if (!mine || !mine.a || !mine.a.rid || mine.a.rid === a.rid) dropCopy('localStorage');
  dropCopy('sessionStorage');
  a = {}; stale(); resumeAt = 0; offerResume = false; keepDevice = false; gen++;
  ['f-padmin', 'f-oname', 'f-oemail'].forEach(id => { document.getElementById(id).value = ''; });
  // Nothing of the report stays in the page either: the PDF, its link, the
  // review list, and every field and choice on the page.
  if (pdfUrl) { URL.revokeObjectURL(pdfUrl); pdfUrl = null; }
  const dl = document.getElementById('rw-dl');
  dl.removeAttribute('href'); dl.removeAttribute('download'); dl.textContent = 'Save the PDF';
  document.getElementById('rw-share').hidden = true;
  document.getElementById('rw-review').textContent = '';
  fill();                       // with no answers, this empties every field and choice
}
function wipe() { forget(); cur = 0; }
// Any change to an answer makes an already-built PDF wrong.
function changed() { stale(); save(); fill(); updateNext(); }

// ── Conditions ───────────────────────────────────────────────────────────
function test(cond) {
  if (!cond) return true;
  const ne = cond.split('!=');
  if (ne.length === 2) return (a[ne[0]] || '') !== ne[1];
  const [k, v] = cond.split('=');
  return (a[k] || '') === v;
}
const visible = s => test(s.dataset.if);

// ── Binding fields to answers ────────────────────────────────────────────
function fill() {
  document.querySelectorAll('.rw-step [name]:not([name^="cf-"])').forEach(el => {
    if (el.type === 'checkbox') el.checked = !!a[el.name];
    else el.value = a[el.name] || '';
  });
  document.querySelectorAll('[data-set]').forEach(b => {
    const [k, v] = b.dataset.set.split('=');
    b.classList.toggle('sel', a[k] === v);
  });
  document.querySelectorAll('[data-pick]').forEach(g => {
    g.querySelectorAll('[data-v]').forEach(b => b.classList.toggle('sel', a[g.dataset.pick] === b.dataset.v));
  });
  document.querySelectorAll('[data-multi]').forEach(g => {
    const list = Array.isArray(a[g.dataset.multi]) ? a[g.dataset.multi] : [];
    g.querySelectorAll('[data-v]').forEach(b => { const on = list.includes(b.dataset.v); b.classList.toggle('sel', on); b.setAttribute('aria-pressed', String(on)); });
  });
  document.querySelectorAll('[data-show]').forEach(el => { el.hidden = !test(el.dataset.show); });
  document.querySelectorAll('[data-school]').forEach(b => b.classList.toggle('sel', String(a.school ?? '') === b.dataset.school));
  document.getElementById('rw-school-more').hidden = !(a.school === 'other' || (ret !== null && a.school !== undefined));
  updatePrincipal();
}

/** The send-to-principal block: only for a listed school with an address. */
// Who the form goes to. At a school with administrators on file: one of them
// (a.admin is "school:person", so changing school drops the choice by itself).
// Anywhere else: any administrator on the list, or someone the member names
// (a.admin2 is "school:person" or "other", with a.oname and a.oemail).
const okName = n => /^[\p{L}][\p{L} .'\u2019-]{0,59}$/u.test(String(n || '').trim());
const okEmail = e => /^[^\s@]+@sd54\.bc\.ca$/i.test(String(e || '').trim());   // the district's, as report-email.php requires
function listedAdmin(ref) {
  const m = /^(\d+):(\d+)$/.exec(String(ref || ''));
  const s = m ? window.BVTU_SCHOOLS[+m[1]] : null;
  return s && s.admins[+m[2]] ? s.admins[+m[2]] : '';
}
function principal() {
  if (a.school === undefined || a.school === '') return null;
  const own = /^\d+$/.test(String(a.school)) ? window.BVTU_SCHOOLS[+a.school] : null;
  if (own && own.admins.length) {
    let i = own.admins.length === 1 ? 0 : -1;
    const m = /^(\d+):(\d+)$/.exec(String(a.admin || ''));
    if (m && +m[1] === +a.school && own.admins[+m[2]]) i = +m[2];
    return { mode: 'own', school: +a.school, admins: own.admins, admin: i,
             ref: i >= 0 ? a.school + ':' + i : '', name: i >= 0 ? own.admins[i] : '' };
  }
  // a.admin2n is the name picked: if the list has changed since, the pick is dropped.
  const ref = String(a.admin2 || '');
  let name = listedAdmin(ref);
  if (name && name !== a.admin2n) { a.admin2 = ''; name = ''; }
  if (ref === 'other') name = okName(a.oname) && okEmail(a.oemail) ? String(a.oname).trim() : '';
  return { mode: 'any', school: own ? +a.school : null, admins: [], admin: -1, ref: name ? ref : '', name };
}
// The send list: who is ticked (a.notme, a.noprin, a.nopres mark an untick,
// so all three start ticked) and whether each is ready to go.
function sendList() {
  const p = principal();
  const email = document.getElementById('f-email').value.trim();
  const to = { me: !a.notme, principal: !!p && !a.noprin, president: !a.nopres };
  const u = window.BVTU_UNIONS[a.union];
  const ready = /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)
    && (to.me || to.principal || to.president)
    && (!to.principal || (!!p.name && !!p.ref))
    && (!to.president || !!u);
  return { p, u, to, email, ready };
}
function updatePrincipal() {
  const L = sendList(), p = L.p;
  document.getElementById('rw-to-me').checked = L.to.me;
  document.getElementById('rw-to-prin-f').hidden = !p;
  document.getElementById('rw-to-prin').checked = L.to.principal;
  document.getElementById('rw-psend').hidden = !L.to.principal;
  document.getElementById('rw-to-pres').checked = L.to.president;
  document.getElementById('rw-pres-f').hidden = !L.to.president;
  if (p) {
    const pickF = document.getElementById('rw-padmin-f'), pick = document.getElementById('rw-padmin');
    pickF.hidden = p.admins.length < 2;
    const anyF = document.getElementById('rw-pany'), sel = document.getElementById('f-padmin');
    anyF.hidden = p.mode !== 'any';
    document.getElementById('rw-pother').hidden = !(p.mode === 'any' && a.admin2 === 'other');
    if (p.mode === 'any') {
      if (sel.value !== String(a.admin2 || '')) sel.value = String(a.admin2 || '');
      [['f-oname', 'oname'], ['f-oemail', 'oemail']].forEach(([id, k]) => {
        const el = document.getElementById(id);
        if (document.activeElement !== el) el.value = a[k] || '';
      });
    }
    if (p.admins.length > 1) {
      pick.textContent = '';
      p.admins.forEach((n, i) => {
        const b = document.createElement('button');
        b.type = 'button'; b.className = 'rw-chip' + (i === p.admin ? ' sel' : '');
        b.dataset.v = p.school + ':' + i; b.textContent = n;
        pick.appendChild(b);
      });
    }
  }
  // Who gets it, in one line, once it is ready to go.
  const names = [];
  if (L.to.principal && p && p.name) names.push(p.name);
  if (L.to.president && L.u) names.push('the ' + L.u.president);
  if (L.to.me) names.push('you');
  const who = document.getElementById('rw-pwho');
  who.hidden = !L.ready;
  if (L.ready) {
    const list = names.length > 1 ? names.slice(0, -1).join(', ') + ' and ' + names[names.length - 1] : names[0];
    who.textContent = names.length > 1 ? list.charAt(0).toUpperCase() + list.slice(1) + ' each get a copy.'
      : (names[0] === 'you' ? 'You get a copy.' : list + ' gets a copy.');
  }
  const btn = document.getElementById('rw-send');
  if (btn.textContent !== 'Sending…') btn.disabled = !L.ready;
}
document.addEventListener('input', e => {
  const el = e.target;
  if (!el.name || el.name.startsWith('cf-') || !el.closest('.rw-step')) return;
  a[el.name] = el.type === 'checkbox' ? el.checked : el.value;
  stale(); save(); updateNext();
});
document.addEventListener('change', e => {
  if (e.target.type === 'checkbox' && e.target.name) { a[e.target.name] = e.target.checked; stale(); save(); }
});

document.addEventListener('click', e => {
  const set = e.target.closest('[data-set]');
  if (set) {
    const [k, v] = set.dataset.set.split('=');
    a[k] = v; changed();
    if (set.closest('[data-auto]')) advanceFrom(cur);
    return;
  }
  const multi = e.target.closest('[data-multi] [data-v]');
  if (multi) {
    const k = multi.parentElement.dataset.multi, v = multi.dataset.v;
    const list = Array.isArray(a[k]) ? a[k] : [];
    a[k] = list.includes(v) ? list.filter(x => x !== v) : list.concat(v);
    changed(); return;
  }
  const pick = e.target.closest('[data-pick] [data-v]');
  if (pick) {
    const k = pick.parentElement.dataset.pick;
    a[k] = pick.dataset.v;
    // Who gets a copy is not on the form: no need to rebuild the PDF.
    if (k === 'union' || k === 'admin') { unsent(); save(); fill(); return; }
    changed(); return;
  }
  const chip = e.target.closest('[data-chips] .rw-chip');
  if (chip) {
    const name = chip.parentElement.dataset.chips;
    a[name] = chip.textContent.trim(); changed(); return;
  }
  const sch = e.target.closest('[data-school]');
  if (sch) {
    const i = sch.dataset.school;
    a.school = i;
    const s = window.BVTU_SCHOOLS[+i];
    if (s) {
      a.schoolname = s.name;
      a.location = s.name + ', ' + s.address;
      a.econtact = s.contact; a.ephone = s.phone;
      // Refresh names we filled in ourselves; keep any the member typed.
      const who = s.contact.split(',')[0], prev = a.autowho || '';
      if (!a.toldname || a.toldname === prev) a.toldname = who;
      if (!a.super || a.super === prev) a.super = who;
      a.autowho = who;
      if (!a.toldrole) a.toldrole = 'Supervisor';
    } else if (a.schoolname) {
      // Leaving a listed school: drop everything it filled in, keep what the member typed.
      const prev = a.autowho || '';
      a.schoolname = ''; a.location = ''; a.econtact = ''; a.ephone = '';
      if (a.toldname === prev) a.toldname = '';
      if (a.super === prev) a.super = '';
      a.autowho = '';
    }
    changed();
    if (s && ret === null) advanceFrom(cur);
    else document.getElementById('rw-school-more').scrollIntoView({ behavior: 'smooth', block: 'start' });
    return;
  }
  const edit = e.target.closest('[data-edit]');
  if (edit) {
    ret = edit.dataset.back ? steps.findIndex(s => s.dataset.id === edit.dataset.back) : cur;
    show(steps.findIndex(s => s.dataset.id === edit.dataset.edit), 1); return;
  }
});

// ── Navigation ───────────────────────────────────────────────────────────
function complete(s) {
  if (s.dataset.auto !== undefined) {
    const b = s.querySelector('[data-set]'); if (!b) return true;
    return a[b.dataset.set.split('=')[0]] !== undefined;
  }
  // Physical, psychological or both: either a description or a symptom picked.
  if (s.dataset.id === 'injury') return !!(a.injury || '').trim() || feelings().length > 0;
  if (s.dataset.id === 'school') return a.school !== undefined && !!(a.location || '').trim();
  if (s.dataset.id === 'where') return !!(a.spot || '').trim() && (a.site === 'school' || (a.site === 'away' && !!(a.awayaddr || '').trim()));
  return [...s.querySelectorAll('[data-req]')].every(el => (a[el.name] || '').trim() !== '');
}
function updateNext() {
  const s = steps[cur], id = s.dataset.id;
  const labels = { start: offerResume ? 'Start over' : 'Start', sign: 'Make my 6A', end: '' };
  nextBtn.textContent = labels[id] !== undefined ? labels[id] : 'Next';
  foot.hidden = id === 'end' || (s.dataset.auto !== undefined && !complete(s));
  nextBtn.disabled = !complete(s);
  backBtn.disabled = cur === 0 || finished;
  document.getElementById('rw-resume').hidden = !(id === 'start' && offerResume);
  // Two choices on the start screen: picking up is the main one.
  const offer = id === 'start' && offerResume;
  nextBtn.classList.toggle('line', offer); nextBtn.classList.toggle('solid', !offer);
  // Finish later: while there is something to finish, up to the form being made.
  const readyAt = steps.findIndex(x => x.dataset.id === 'ready');
  document.getElementById('rw-later-open').hidden = !(cur > 0 && cur < readyAt && !finished);
  // Share the copies: only their own president, once they have said which.
  if (id === 'copies') {
    // Only who is still to get one, numbered afresh.
    const have = a.sentto || [], list = document.getElementById('rw-copies-list');
    const left = [['me', 'Keep one for yourself'], ['principal', 'Give one to your principal'], ['president', 'Send one to your local president']]
      .filter(([k]) => !have.includes(k));
    list.textContent = '';
    left.forEach(([, t], n) => {
      const li = document.createElement('li'), b = document.createElement('span');
      b.className = 'rw-num'; b.textContent = String(n + 1);
      li.append(b, ' ' + t); list.appendChild(li);
    });
    const u = a.union, bv = document.getElementById('rw-pres-bvtu'), cu = document.getElementById('rw-pres-cupe');
    const presDone = have.includes('president');
    bv.hidden = presDone || u === 'cupe'; cu.hidden = presDone || u === 'bvtu';
    cu.textContent = u === 'cupe' ? 'Email the CUPE 2145 president' : 'CUPE 2145 members: email your president';
  }
  if (id === 'worksafe') {
    const copies = steps.find(x => x.dataset.id === 'copies');
    document.getElementById('rw-ws-step').textContent = 'Step ' + (visible(copies) ? 3 : 2);
  }
  const vis = steps.filter(visible), i = vis.indexOf(s);
  bar.style.width = Math.round((i / (vis.length - 1)) * 100) + '%';
}
function show(i, dir, push = true) {
  steps[cur].classList.remove('on');
  cur = i;
  const s = steps[cur];
  s.classList.toggle('rw-back-anim', dir < 0);
  s.classList.add('on');
  stage.scrollTop = 0;
  if (s.dataset.id === 'review') renderReview();
  if (s.dataset.id === 'sign') drawPad();
  if (s.dataset.id === 'ready') {
    document.getElementById('rw-ready-how').textContent = signed()
      ? 'Give it to your principal.' : 'Print it, sign it, and give it to your principal.';
    makePdf();
  }
  if (s.dataset.id === 'end') { forget(); finished = true; }
  fill(); updateNext(); save();
  if (push) history.pushState({ i: cur, d: ((history.state && history.state.d) || 0) + 1 }, '');
  const f = s.querySelector('input:not([type=checkbox]),textarea');
  if (f && !f.value && window.matchMedia('(hover: hover)').matches) f.focus();
}
// An answer that moves on by itself does so once, and only from the screen it
// was given on: a double tap must not carry past the next question.
let autoTimer = null;
function advanceFrom(i) {
  clearTimeout(autoTimer);
  autoTimer = setTimeout(() => { autoTimer = null; if (cur === i) go(1); }, 160);
}
function go(dir) {
  if (dir < 0 && finished) return;
  // On the start screen with a saved walkthrough on offer, the footer button
  // is "Start over".
  if (dir > 0 && cur === 0 && offerResume) { forget(true); fill(); }
  if (dir > 0 && !complete(steps[cur])) return;
  if (dir > 0 && ret !== null) { const r = ret; ret = null; show(r, 1); return; }
  let i = cur + dir;
  while (i >= 0 && i < steps.length && !visible(steps[i])) i += dir;
  if (i < 0 || i >= steps.length) return;
  // Back through the browser's history while there is some of ours; after
  // reopening a saved session there is none, and history.back() would leave.
  if (dir < 0) {
    if ((history.state && history.state.d) > 0) history.back();
    else { show(i, -1, false); history.replaceState({ i: cur, d: 0 }, ''); }
    return;
  }
  show(i, dir);
}
nextBtn.addEventListener('click', () => go(1));
backBtn.addEventListener('click', () => go(-1));
window.addEventListener('popstate', e => {
  // History from before the end leads into answers that no longer exist.
  if (finished) { wipe(); location.replace(location.pathname); return; }
  const i = e.state && typeof e.state.i === 'number' ? e.state.i : 0;
  show(i, -1, false);
});
document.getElementById('rw-again').addEventListener('click', () => { wipe(); location.reload(); });

// Swipe: left for next, right for back. Not while typing in a field.
let tx = 0, ty = 0;
stage.addEventListener('touchstart', e => { tx = e.touches[0].clientX; ty = e.touches[0].clientY; }, { passive: true });
stage.addEventListener('touchend', e => {
  if (e.target.closest('input,textarea,canvas')) return;     // canvas: the signature pad
  const dx = e.changedTouches[0].clientX - tx, dy = e.changedTouches[0].clientY - ty;
  if (Math.abs(dx) > 70 && Math.abs(dx) > Math.abs(dy) * 1.5) go(dx < 0 ? 1 : -1);
}, { passive: true });

// ── Review ───────────────────────────────────────────────────────────────
function esc(s) { const d = document.createElement('div'); d.textContent = s; return d.innerHTML; }
function renderReview() {
  const rows = [
    ['school', 'Work site', a.location],
    ['name', 'Name', [a.first, a.mi, a.last].filter(Boolean).join(' ')],
    ['job', 'Job', a.job],
    ['dob', 'Date of birth', a.dob],
    ['address', 'Address and phone', [a.addr, a.phone].filter(Boolean).join('\n')],
    ['when', 'When', [a.idate, a.itime].filter(Boolean).join(' at ')],
    ['where', 'Where', [a.spot, a.site === 'away' ? a.awayaddr : ''].filter(Boolean).join(', ')],
    ['how', 'What happened', a.how],
    ['feel', 'Since then', feelings().join(', ')],
    ['injury', 'Effect on you', [a.injury, a.side ? 'Side: ' + a.side : ''].filter(Boolean).join('\n')],
    ['told', 'First told', [a.toldname, a.tdate, a.ttime].filter(Boolean).join(', ')],
    ['super', 'Supervisor', a.super],
    ['witness', 'Witnesses', a.witnesses],
    ['firstaid', 'First aid', [a.firstaid, a.firstaid === 'Yes' ? a.faname : ''].filter(Boolean).join(', ')],
    ['doctor', 'Saw a health-care provider', a.doctor],
    ['prior', 'Earlier problems', [a.prior, a.prior === 'Yes' ? a.priorwhy : ''].filter(Boolean).join(': ')],
    ['ppe', 'Protective equipment', a.ppe],
    ['timeoff', 'Work missed after that day', a.timeoff],
    ['extra', 'Anything else', a.extra],
  ];
  document.getElementById('rw-review').innerHTML = rows.filter(r => r[2]).map(r =>
    `<li><div class="t"><div class="k">${esc(r[1])}</div><div class="v">${esc(r[2])}</div></div>` +
    `<button type="button" data-edit="${r[0]}">Edit</button></li>`).join('');
}

// ── The PDF ──────────────────────────────────────────────────────────────
function ampm(t) {           // "14:05" → ["2:05", "p.m."]
  if (!t) return ['', ''];
  let [h, m] = t.split(':').map(Number);
  const pm = h >= 12; h = h % 12 || 12;
  return [h + ':' + String(m).padStart(2, '0'), pm ? 'p.m.' : 'a.m.'];
}
function today() {
  const d = new Date(), p = n => String(n).padStart(2, '0');
  return d.getFullYear() + '-' + p(d.getMonth() + 1) + '-' + p(d.getDate());
}

/* Form 6A (R26/07) field names → values. Text fields are strings; a checkbox
 * group is the export value to tick. Several of WorkSafeBC's names are bare
 * numbers; what each is was confirmed by filling every field with its name
 * and looking at the printed form. Re-check this list if the form changes. */
/* The 6A's text boxes are fixed: Helvetica 10 pt, and pdf.js neither shrinks
 * the font nor adds pages (the form forbids changes beyond filling it). Text
 * past the bottom of a box is clipped when printed. So each long answer is
 * wrapped here the way pdf.js will wrap it — 1.35 line height, 2 pt padding,
 * widths measured on a canvas with a margin for font differences — and what
 * does not fit flows into Additional information, labelled. Box sizes are
 * from R26/07: width, and lines that fit in the height. */
const BOX = { how: [551, 4], injury: [555, 3], extra: [552, 8], prior: [349, 3] };
let measureCtx = null;
function textWidth(t) {
  if (!measureCtx) { measureCtx = document.createElement('canvas').getContext('2d'); measureCtx.font = '10px Helvetica, Arial, sans-serif'; }
  return measureCtx.measureText(t).width;
}
function fitBox(text, width, maxLines, reserve = 0) {
  text = (text || '').trim();
  const w = (width - 4) * 0.94, max = maxLines - reserve, sp = textWidth(' ');
  let line = 0, cur = 0, end = 0, prevEnd = 0, m;
  const re = /\S+/g;
  while ((m = re.exec(text))) {
    const breaks = (text.slice(prevEnd, m.index).match(/\n/g) || []).length;
    if (breaks && end) { line += breaks; cur = 0; }
    const ww = textWidth(m[0]);
    if (cur && cur + sp + ww > w) { line++; cur = 0; }
    const extra = cur === 0 ? Math.max(0, Math.ceil(ww / w) - 1) : 0;
    if (line + extra >= max) return { fit: text.slice(0, end).trim(), rest: text.slice(end).trim() };
    line += extra;
    cur = cur ? cur + sp + ww : ww - extra * w;
    end = prevEnd = m.index + m[0].length;
  }
  return { fit: text, rest: '' };
}
function fitOrFlow(text, box, note) {
  const all = fitBox(text, box[0], box[1]);
  if (!all.rest) return all;
  const part = fitBox(text, box[0], box[1], 1);
  return { fit: part.fit + '\n' + note, rest: part.rest };
}
/** The three narrative boxes, with overflow carried into Additional information. */
function narrative() {
  const how = fitOrFlow(a.how, BOX.how, '(continued in Additional information)');
  // Field 16 asks for the injury in detail. Psychological effects are part of
  // it, so the symptoms picked go in the same box, after anything typed.
  const felt = feelings().length ? 'Since it happened: ' + feelings().map(f => f.toLowerCase()).join(', ') + '.' : '';
  const inj = fitOrFlow([(a.injury || '').trim(), felt].filter(Boolean).join('\n'), BOX.injury, '(continued in Additional information)');
  const pri = a.prior === 'Yes' ? fitOrFlow(a.priorwhy, BOX.prior, '(continued in Additional information)') : { fit: '', rest: '' };
  const more = [how.rest && 'What happened, continued: ' + how.rest,
                inj.rest && 'How it affected me, continued: ' + inj.rest,
                pri.rest && 'Earlier pain or disability, continued: ' + pri.rest,
                a.extra].filter(Boolean).join('\n');
  const ext = fitOrFlow(more, BOX.extra, '(continued on attached page)');
  return { how: how.fit, injury: inj.fit, prior: pri.fit, extra: ext.fit, over: ext.rest.length };
}

function feelings() { return Array.isArray(a.feel) ? a.feel.filter(f => typeof f === 'string') : []; }

function fields() {
  const [it, iap] = ampm(a.itime), [tt, tap] = ampm(a.ttime);
  // Field 18 is where it happened, not where they work: a field trip or a bus
  // run is not at the school's address.
  const place = [a.spot, a.site === 'away' ? a.awayaddr : a.location].filter(Boolean).join(', ');
  const nar = narrative();
  return {
    over: nar.over,
    text: {
      'First name': a.first, 'Workers last name': a.last, 'Middle initial': a.mi,
      'Occupation': a.job, 'DOB yyyymmdd': a.dob, 'Address line 1': a.addr,
      'Primary phone number': a.phone,
      'Organization name': window.BVTU_EMPLOYER, 'Operating location': a.location,
      'Employer contact name': a.econtact, 'Employer phone number': a.ephone,
      '1 Date': a.idate, '1 Time': it,
      '3 Date': a.tdate, '4 Time': tt, '4': a.toldname,
      '6': a.firstaid === 'Yes' ? a.fadate : '', '7 Name of first aid attendant': a.firstaid === 'Yes' ? a.faname : '',
      'If yes please explain': nar.prior,
      '14': a.super, '15': nar.how, '16': nar.injury, '18': place,
      'Additional information': nar.extra, '22': today(),
    },
    group: {
      '1 am pm': iap, '3 am pm': tap,
      'My injury or disease was first reported to': a.toldrole,
      '5': a.firstaid, '8': a.doctor, '11': a.prior, '12': a.ppe, '13': a.witnesses,
      '17': a.side, '20': a.timeoff,
      'To attend medical or treatment appointments': a.timeoff === 'Yes' && a.offappt ? 'Attend' : '',
      'Because my injury prevented me from working': a.timeoff === 'Yes' && a.offunable ? 'Prevent' : '',
    },
  };
}

function makePdf() {
  if (pdfBlob) return Promise.resolve();
  if (!building) building = buildPdf().finally(() => { building = null; });
  return building;
}
async function buildPdf() {
  const err = document.getElementById('rw-make-err');
  const dl = document.getElementById('rw-dl');
  err.hidden = true;
  const myRev = rev;
  dl.textContent = 'Preparing…'; dl.removeAttribute('href');
  try {
    const base = new URL('js/vendor/pdfjs-4.10.38/', document.baseURI).href;
    const pdfjs = await import(base + 'pdf.min.js');
    pdfjs.GlobalWorkerOptions.workerSrc = base + 'pdf.worker.min.js';
    const bytes = await (await fetch('forms/worksafebc-form-6a.pdf', { cache: 'force-cache' })).arrayBuffer();
    const doc = await pdfjs.getDocument({ data: bytes, isEvalSupported: false }).promise;
    const objs = await doc.getFieldObjects();
    const f = fields();
    const over = document.getElementById('rw-over');
    over.hidden = !f.over;
    if (f.over) document.getElementById('rw-over-n').textContent =
      'Too long for the form by about ' + f.over + ' characters. Shorten it, or attach a page when you print.';
    for (const [name, list] of Object.entries(objs)) {
      for (const o of list) {
        if (!o.id || o.page < 0) continue;
        if (o.type === 'text' && name in f.text) {
          doc.annotationStorage.setValue(o.id, { value: f.text[name] || '' });
        } else if (o.type === 'checkbox' && name in f.group) {
          doc.annotationStorage.setValue(o.id, { value: !!f.group[name] && o.exportValues === f.group[name] });
        }
      }
    }
    const ink = sigInk();
    if (ink) doc.annotationStorage.setValue('pdfjs_internal_editor_0', ink);
    const out = await doc.saveDocument();
    // Answers changed while this was building: these bytes are already wrong.
    if (myRev !== rev) return steps[cur].dataset.id === 'ready' ? buildPdf() : undefined;
    pdfBlob = new Blob([out], { type: 'application/pdf' });
    if (pdfUrl) URL.revokeObjectURL(pdfUrl);
    pdfUrl = URL.createObjectURL(pdfBlob);
    dl.href = pdfUrl;
    dl.download = 'Form-6A-' + (a.last || 'worker').replace(/[^A-Za-z0-9-]/g, '') + '-' + (a.idate || today()) + '.pdf';
    dl.textContent = 'Save the PDF';
    const file = new File([pdfBlob], dl.download, { type: 'application/pdf' });
    document.getElementById('rw-share').hidden = !(navigator.canShare && navigator.canShare({ files: [file] }));
  } catch (e) {
    console.error(e);
    dl.textContent = 'Try again';
    dl.href = '#';
    err.textContent = 'The form could not be made on this device.';
    err.hidden = false;
  }
}
document.getElementById('rw-dl').addEventListener('click', e => {
  if (!pdfBlob) { e.preventDefault(); makePdf(); }
});
document.getElementById('rw-share').addEventListener('click', async () => {
  if (!pdfBlob) return;
  const dl = document.getElementById('rw-dl');
  try { await navigator.share({ files: [new File([pdfBlob], dl.download, { type: 'application/pdf' })], title: 'Form 6A' }); } catch (e) {}
});
async function sendPdf() {
  const btn = document.getElementById('rw-send'), ok = document.getElementById('rw-sent'), bad = document.getElementById('rw-send-err');
  ok.hidden = true; bad.hidden = true;
  const sentAt = edits;            // who it goes to and what it says, as of the tap
  const L = sendList();
  if (!L.ready) { if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(L.email)) { bad.textContent = 'Check your email address.'; bad.hidden = false; } return; }
  if (!pdfBlob) await makePdf();
  // Changed while the form was being made: send nothing; the button is there to tap again.
  if (!pdfBlob || edits !== sentAt) return;
  const want = Object.keys(L.to).filter(k => L.to[k]);
  btn.disabled = true; btn.textContent = 'Sending…';
  try {
    const fd = new FormData();
    fd.append('send', want.join(','));
    fd.append('email', L.email);
    fd.append('name', [a.first, a.last].filter(Boolean).join(' '));
    if (L.p && L.p.school !== null) fd.append('school', String(L.p.school));
    else if (/^\d+$/.test(String(a.school ?? ''))) fd.append('school', String(a.school));
    if (L.to.principal) {
      fd.append('admin', L.p.ref);
      if (L.p.ref === 'other') { fd.append('oname', String(a.oname).trim()); fd.append('oemail', String(a.oemail).trim()); }
    }
    if (L.to.president) fd.append('union', a.union);
    fd.append('pdf', pdfBlob, 'form-6a.pdf');
    const ts = document.querySelector('#rw-ts-ready [name="cf-turnstile-response"]');
    if (ts) fd.append('cf-turnstile-response', ts.value);
    const r = await fetch('report-email.php', { method: 'POST', body: fd, credentials: 'same-origin' });
    const j = await r.json().catch(() => ({}));
    if (r.ok && j.ok) {
      const got = want.filter(k => j.sent && j.sent[k]), missed = want.filter(k => !got.includes(k));
      const label = k => k === 'me' ? 'you' : k === 'principal' ? L.p.name : 'the ' + L.u.president;
      // Remember who has it, if nothing changed meanwhile: the "share the
      // copies" step then lists only who is left, and goes once all three have it.
      if (edits === sentAt) {
        a.sentto = Array.from(new Set((a.sentto || []).concat(got)));
        if (['me', 'principal', 'president'].every(k => a.sentto.includes(k) || (k === 'principal' && !L.p))) a.sentp = 'yes';
        save();
      }
      ok.textContent = 'Sent to ' + got.map(label).join(', ') + '.'; ok.hidden = false;
      if (missed.length) { bad.textContent = 'Not sent to ' + missed.map(label).join(', ') + '. Save the PDF for them.'; bad.hidden = false; }
    } else { bad.textContent = j.error || 'It could not be sent. Save the PDF instead.'; bad.hidden = false; }
  } catch (e) {
    bad.textContent = 'It could not be sent. Save the PDF instead.'; bad.hidden = false;
  }
  btn.textContent = 'Send';
  updatePrincipal();
  resetTurnstile('rw-ts-ready');
}
// Turnstile tokens are single-use: get a fresh one for the next try.
function resetTurnstile(boxId) {
  const w = document.querySelector('#' + boxId + ' .cf-turnstile');
  if (window.turnstile && w) { try { window.turnstile.reset(w); } catch (e) {} }
}
document.getElementById('rw-send').addEventListener('click', () => sendPdf());
// Their own address is a recipient too: a new one means their copy went elsewhere.
document.getElementById('f-email').addEventListener('input', () => { if (a.sentto) { unsent(); save(); } else edits++; updatePrincipal(); });
// Ticking and unticking: who it goes to is not on the form, so no new PDF.
[['rw-to-me', 'notme'], ['rw-to-prin', 'noprin'], ['rw-to-pres', 'nopres']].forEach(([id, k]) => {
  document.getElementById(id).addEventListener('change', e => {
    if (e.target.checked) delete a[k]; else a[k] = true;
    unsent(); save(); updatePrincipal();
  });
});

// The "send to" list for a school with no administrator on file: everyone
// listed, by school, then someone else.
(function () {
  const sel = document.getElementById('f-padmin');
  const opt = (v, t) => { const o = document.createElement('option'); o.value = v; o.textContent = t; return o; };
  sel.appendChild(opt('', 'Choose…'));
  window.BVTU_SCHOOLS.forEach((s, i) => {
    if (!s.admins.length) return;
    const g = document.createElement('optgroup'); g.label = s.name;
    s.admins.forEach((n, j) => g.appendChild(opt(i + ':' + j, n)));
    sel.appendChild(g);
  });
  sel.appendChild(opt('other', 'Someone else'));
  // Who it goes to is not on the form: no need to rebuild the PDF.
  sel.addEventListener('change', () => { a.admin2 = sel.value; a.admin2n = listedAdmin(sel.value); unsent(); save(); updatePrincipal(); });
  [['f-oname', 'oname'], ['f-oemail', 'oemail']].forEach(([id, k]) => {
    document.getElementById(id).addEventListener('input', e => { a[k] = e.target.value; unsent(); save(); updatePrincipal(); });
  });
})();

// ── Signature ────────────────────────────────────────────────────────────
// a.sig: strokes drawn on the pad, each [x, y, x, y, …] as fractions of the
// pad (y down), to three places. When the PDF is made they are scaled to fit
// the form's "Worker's signature" box and added as one ink mark, which
// inc/pdf6a-check.php accepts only inside that box.
const SIG = { pageIndex: 1, rect: [285.106, 128.225, 580.323, 151.045] };  // fields.json "signature"
const PAD_W = 3;                  // the pad is 3 wide for 1 high (.rw-pad)
const SIG_MAX = 3000;             // numbers in all; the server allows 8000
const pad = document.getElementById('rw-pad');
function signed() { return Array.isArray(a.sig) && a.sig.some(st => Array.isArray(st) && st.length >= 2); }
function sigSize() { return (a.sig || []).reduce((n, st) => n + st.length, 0); }
function drawPad() {
  const r = pad.getBoundingClientRect();
  if (!r.width) return;
  const dpr = window.devicePixelRatio || 1;
  pad.width = Math.round(r.width * dpr); pad.height = Math.round(r.height * dpr);
  const c = pad.getContext('2d');
  c.setTransform(dpr, 0, 0, dpr, 0, 0);
  c.lineWidth = 2.4; c.lineCap = 'round'; c.lineJoin = 'round'; c.strokeStyle = '#0b1f14';
  (a.sig || []).forEach(st => {
    c.beginPath();
    for (let i = 0; i < st.length; i += 2) {
      const x = st[i] * r.width, y = st[i + 1] * r.height;
      if (i) c.lineTo(x, y); else c.moveTo(x, y);
    }
    if (st.length === 2) c.lineTo(st[0] * r.width + 0.1, st[1] * r.height);
    c.stroke();
  });
  document.getElementById('rw-pad-clear').hidden = !signed();
}
function padPoint(e) {
  const r = pad.getBoundingClientRect();
  const f = v => Math.round(Math.min(1, Math.max(0, v)) * 1000) / 1000;
  return [f((e.clientX - r.left) / r.width), f((e.clientY - r.top) / r.height)];
}
let stroke = null;
pad.addEventListener('pointerdown', e => {
  e.preventDefault();
  if (!Array.isArray(a.sig)) a.sig = [];
  if (a.sig.length >= 100 || sigSize() >= SIG_MAX) return;
  try { pad.setPointerCapture(e.pointerId); } catch (x) {}
  stroke = padPoint(e);
  a.sig.push(stroke);
  drawPad();
});
pad.addEventListener('pointermove', e => {
  if (!stroke || sigSize() >= SIG_MAX) return;
  const [x, y] = padPoint(e), n = stroke.length;
  if (Math.hypot((x - stroke[n - 2]) * PAD_W, y - stroke[n - 1]) < 0.012) return;
  stroke.push(x, y);
  drawPad();
});
// The signature is on the form: a new one means a new PDF, and anything sent is out of date.
function endStroke() { if (!stroke) return; stroke = null; stale(); save(); }
pad.addEventListener('pointerup', endStroke);
pad.addEventListener('pointercancel', endStroke);
document.getElementById('rw-pad-clear').addEventListener('click', () => { delete a.sig; stale(); save(); drawPad(); });
window.addEventListener('resize', () => { if (steps[cur].dataset.id === 'sign') drawPad(); });

/** The signature as pdf.js's ink annotation, fitted into the box: left-aligned, centred up and down. */
function sigInk() {
  if (!signed()) return null;
  const strokes = a.sig.filter(st => Array.isArray(st) && st.length >= 2);
  let minX = Infinity, minY = Infinity, maxX = -Infinity, maxY = -Infinity;
  strokes.forEach(st => { for (let i = 0; i < st.length; i += 2) {
    minX = Math.min(minX, st[i] * PAD_W); maxX = Math.max(maxX, st[i] * PAD_W);
    minY = Math.min(minY, st[i + 1]);     maxY = Math.max(maxY, st[i + 1]);
  } });
  const [x0, y0, x1, y1] = SIG.rect, m = 1.5;
  const bw = Math.max(maxX - minX, 0.01), bh = Math.max(maxY - minY, 0.01);
  const k = Math.min((x1 - x0 - 2 * m) / bw, (y1 - y0 - 2 * m) / bh);
  const top = y1 - m - ((y1 - y0 - 2 * m) - bh * k) / 2;
  const r2 = v => Math.round(v * 100) / 100;
  const points = strokes.map(st => {
    const o = [];
    for (let i = 0; i < st.length; i += 2) o.push(r2(x0 + m + (st[i] * PAD_W - minX) * k), r2(top - (st[i + 1] - minY) * k));
    return o;
  });
  const lines = points.map(p => { const e = []; for (let i = 0; i < p.length; i += 2) e.push(NaN, NaN, NaN, NaN, p[i], p[i + 1]); return e; });
  return { annotationType: 15, color: [0, 0, 0], thickness: 1, opacity: 1, paths: { lines, points },
           pageIndex: SIG.pageIndex, rect: SIG.rect.slice(), rotation: 0 };
}

// ── Finish later ─────────────────────────────────────────────────────────
function hex(u) { return Array.from(u, x => x.toString(16).padStart(2, '0')).join(''); }
const unhex = h => new Uint8Array(h.match(/../g).map(x => parseInt(x, 16)));
const b64 = buf => { let s = ''; new Uint8Array(buf).forEach(x => { s += String.fromCharCode(x); }); return btoa(s); };
const unb64 = s => Uint8Array.from(atob(s), c => c.charCodeAt(0));

/** Encrypt the answers with a fresh key. The server gets iv and data; the key goes only in the link. */
async function sealDraft() {
  const raw = crypto.getRandomValues(new Uint8Array(32)), iv = crypto.getRandomValues(new Uint8Array(12));
  const key = await crypto.subtle.importKey('raw', raw, 'AES-GCM', false, ['encrypt']);
  const plain = new TextEncoder().encode(JSON.stringify({ v: 1, a, at: steps[cur].dataset.id }));
  const ct = await crypto.subtle.encrypt({ name: 'AES-GCM', iv }, key, plain);
  return { key: hex(raw), iv: b64(iv), data: b64(ct) };
}
async function openDraft(id, keyHex) {
  const r = await fetch('report-draft.php?id=' + encodeURIComponent(id), { cache: 'no-store' });
  const j = await r.json().catch(() => ({}));
  if (!r.ok || !j.ok) throw new Error(j.error || 'That link has expired.');
  const key = await crypto.subtle.importKey('raw', unhex(keyHex), 'AES-GCM', false, ['decrypt']);
  const plain = await crypto.subtle.decrypt({ name: 'AES-GCM', iv: unb64(j.iv) }, key, unb64(j.data));
  const o = JSON.parse(new TextDecoder().decode(plain));
  if (!o || typeof o.a !== 'object' || o.a === null) throw new Error('That link could not be opened.');
  return o;
}
function dropDraft(id) {
  const fd = new FormData(); fd.append('action', 'delete'); fd.append('id', id);
  fetch('report-draft.php', { method: 'POST', body: fd, keepalive: true, credentials: 'same-origin' }).catch(() => {});
}

const later = document.getElementById('rw-later');
let laterFrom = null;
function openLater() {
  laterFrom = document.activeElement;
  ['rw-later-ok', 'rw-later-err'].forEach(id => { document.getElementById(id).hidden = true; });
  const em = document.getElementById('f-later-email');
  if (!em.value) em.value = document.getElementById('f-email').value;
  later.hidden = false;
  em.focus();
}
function closeLater() { later.hidden = true; if (laterFrom && laterFrom.focus) laterFrom.focus(); }
document.getElementById('rw-later-open').addEventListener('click', openLater);
// Leaving on purpose: the next visit to this tab asks before showing anything.
document.getElementById('rw-close').addEventListener('click', () => dropCopy('sessionStorage'));
document.getElementById('rw-later-close').addEventListener('click', closeLater);
later.addEventListener('click', e => { if (e.target === later) closeLater(); });
document.addEventListener('keydown', e => { if (e.key === 'Escape' && !later.hidden) closeLater(); });
document.getElementById('rw-later-send').addEventListener('click', async () => {
  const btn = document.getElementById('rw-later-send'), ok = document.getElementById('rw-later-ok'), bad = document.getElementById('rw-later-err');
  const email = document.getElementById('f-later-email').value.trim();
  ok.hidden = true; bad.hidden = true;
  if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) { bad.textContent = 'Check your email address.'; bad.hidden = false; return; }
  btn.disabled = true; btn.textContent = 'Sending…';
  const sentGen = gen;
  try {
    const sealed = await sealDraft();
    const fd = new FormData();
    fd.append('action', 'save'); fd.append('email', email);
    fd.append('iv', sealed.iv); fd.append('data', sealed.data); fd.append('key', sealed.key);
    if (a.draftId) fd.append('replace', a.draftId);
    const ts = document.querySelector('#rw-ts-later [name="cf-turnstile-response"]');
    if (ts) fd.append('cf-turnstile-response', ts.value);
    const r = await fetch('report-draft.php', { method: 'POST', body: fd, credentials: 'same-origin' });
    const j = await r.json().catch(() => ({}));
    if (r.ok && j.ok && gen !== sentGen) {
      // Finished or started over while this was sending: the draft has no
      // report to belong to any more, so it goes too.
      dropDraft(j.id);
    } else if (r.ok && j.ok) {
      a.draftId = j.id; save();
      ok.textContent = 'Sent. The link works for 14 days.'; ok.hidden = false;
    } else { bad.textContent = j.error || 'It could not be sent. Your answers are still on this device.'; bad.hidden = false; }
  } catch (e) {
    bad.textContent = 'It could not be sent. Your answers are still on this device.'; bad.hidden = false;
  }
  btn.disabled = false; btn.textContent = 'Email me a link';
  resetTurnstile('rw-ts-later');
});

document.getElementById('rw-resume').addEventListener('click', () => {
  const i = steps[resumeAt] && visible(steps[resumeAt]) ? resumeAt : 1;
  offerResume = false; resumeAt = 0;
  show(i, 1);
  save();
});

// Enter moves on from a one-line answer, as it would in any form on a computer.
document.addEventListener('keydown', e => {
  if (e.key !== 'Enter' || e.isComposing || !later.hidden) return;
  const t = e.target;
  if (!t || t.tagName !== 'INPUT' || !t.closest('.rw-step.on')) return;
  if (steps[cur].dataset.id === 'ready') return;   // its fields lead to Send buttons, not Next
  e.preventDefault();
  if (!nextBtn.disabled && !foot.hidden) go(1);
});

// ── Go ───────────────────────────────────────────────────────────────────
// Opened from a finish-later link: /report/?d=<id>#k=<key>.
const linkId = new URLSearchParams(location.search).get('d');
if (linkId !== null) {
  const m = /^#k=([a-f0-9]{64})$/.exec(location.hash);
  // Take the key out of the address bar and history straight away.
  history.replaceState(null, '', location.pathname);
  try {
    if (!m || !/^[a-f0-9]{32}$/.test(linkId)) throw new Error('That link could not be opened.');
    const o = await openDraft(linkId, m[1]);
    a = o.a; a.draftId = linkId;
    const other = readJson('localStorage');
    keepDevice = !!other && fresh(other) && hasAnswers(other.a) && other.a.rid !== a.rid;
    const i = steps.findIndex(x => x.dataset.id === o.at);
    cur = i > 0 ? i : 0;
    save();
  } catch (e) {
    load();
    const le = document.getElementById('rw-link-err');
    le.textContent = e && e.message ? e.message : 'That link could not be opened.';
    le.hidden = false;
  }
} else {
  load();
}
if (!visible(steps[cur])) cur = 0;
history.replaceState({ i: cur, d: 0 }, '');
show(cur, 1, false);
</script>
</body>
</html>
