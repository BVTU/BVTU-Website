<?php
/*
 * Reporting violence, threats, injuries and near misses — Form 6A and
 * WorkSafeBC. A joint BVTU / CUPE Local 2145 guide, built from the December
 * 2026 6A flow-chart handoff (website-copy.md and the poster).
 *
 * The handoff copy was about 1,200 words. Most members reach this page right
 * after something has happened, so the steps come first and the background
 * (the legal definition, refusing unsafe work, Article E.3, mental-health
 * claims) is folded into closed <details> below them.
 *
 * The handoff's editorial-review-notes.md is internal and is deliberately not
 * on the site. Several of its points are still open with CUPE 2145 and SD54
 * (whether a district form is also required, leave coding, local safety-plan terms); where the copy hedges on those, it hedges
 * on purpose — do not firm it up without that confirmation.
 */
require_once __DIR__ . '/members/auth.php';
reportItOr404();
$loggedIn = isLoggedIn();
$member   = $loggedIn ? getMember() : null;

$form6a   = 'https://www.worksafebc.com/en/resources/claims/forms/workers-report-of-injury-or-occupational-disease-to-employer-form-6a';
$reportWs = 'https://www.worksafebc.com/en/claims/report-workplace-injury-illness';
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="site-root" content="">
  <title>Report an Injury or Incident — Bulkley Valley Teachers' Union</title>
  <meta name="description" content="Violence, threats, injuries and near misses at work: how to complete a WorkSafeBC Form 6A, report a claim to WorkSafeBC, and get support.">
  <link rel="stylesheet" href="css/style.css?v=<?= @filemtime(__DIR__ . '/css/style.css') ?>">
  <link rel="icon" href="favicon.ico">
  <style>
    .rpt-steps { display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 1rem; margin: 0 0 2rem; }
    .rpt-step { background: var(--white); border: 1.5px solid var(--border); border-radius: var(--radius); padding: 1.25rem 1.25rem 1.1rem; }
    .rpt-step-num { display: inline-flex; align-items: center; justify-content: center; width: 2rem; height: 2rem; border-radius: 50%;
                    background: var(--primary); color: var(--white); font-weight: 800; margin-bottom: .6rem; }
    .rpt-step h2 { font-size: 1.1rem; font-weight: 800; color: var(--primary-dk); margin: 0 0 .4rem; }
    .rpt-step p, .rpt-step li { font-size: .93rem; line-height: 1.55; margin: 0 0 .5rem; }
    .rpt-step ul { margin: 0 0 .5rem; padding-left: 1.1rem; }
    .rpt-step .btn { margin-top: .35rem; }

    .rpt-split { display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 1rem; margin: 0 0 2rem; }
    .rpt-panel { border-radius: var(--radius); padding: 1.25rem; border: 1.5px solid var(--border); background: var(--white); }
    .rpt-panel h2 { font-size: .8rem; font-weight: 800; letter-spacing: .08em; text-transform: uppercase; color: var(--gray-600); margin: 0 0 .5rem; }
    .rpt-panel h3 { font-size: 1.15rem; font-weight: 800; color: var(--primary-dk); margin: 0 0 .5rem; }
    .rpt-panel p, .rpt-panel li { font-size: .93rem; line-height: 1.55; margin: 0 0 .5rem; }
    .rpt-panel ul { margin: 0 0 .5rem; padding-left: 1.1rem; }
    .rpt-panel-6a { border-top: 5px solid var(--primary); }
    .rpt-panel-ws { border-top: 5px solid var(--gray-500); }
    .rpt-key { display: inline-block; background: #fff6e0; color: #6b4a00; font-weight: 700; font-size: .88rem;
               border-radius: var(--radius-s); padding: .3rem .6rem; margin: .25rem 0 .6rem; }
    .rpt-phone { font-size: 1.6rem; font-weight: 800; color: var(--primary-dk); text-decoration: none; display: inline-block; margin: .1rem 0; }
    .rpt-phone:hover { text-decoration: underline; }
    .rpt-muted { color: var(--gray-500); font-size: .85rem !important; }
    .rpt-btns { display: flex; flex-wrap: wrap; gap: .5rem; margin-top: .6rem; }

    .rpt-warn { border-color: #d9b8cc; background: #fbf4f8; }
    .rpt-warn h2 { color: #7a2a57; }

    .rpt-more { margin: 0 0 2rem; border: 1.5px solid var(--border); border-radius: var(--radius); background: var(--white); }
    .rpt-more details { border-top: 1px solid var(--border); }
    .rpt-more details:first-child { border-top: 0; }
    .rpt-more summary { cursor: pointer; padding: .9rem 1.25rem; font-weight: 700; color: var(--primary-dk); }
    .rpt-more summary:hover { background: var(--gray-50); }
    .rpt-more-body { padding: 0 1.25rem 1rem; }
    .rpt-more-body p, .rpt-more-body li { font-size: .93rem; line-height: 1.6; margin: 0 0 .6rem; }
    .rpt-more-body ol, .rpt-more-body ul { padding-left: 1.2rem; margin: 0 0 .6rem; }

    .rpt-poster { display: grid; grid-template-columns: minmax(0, 2fr) minmax(220px, 1fr); gap: 1.25rem; align-items: center; margin: 0 0 2rem; }
    .rpt-poster img { width: 100%; height: auto; border-radius: var(--radius); border: 1px solid var(--border); display: block; }
    .rpt-poster h2 { font-size: 1.15rem; font-weight: 800; color: var(--primary-dk); margin: 0 0 .4rem; }
    .rpt-poster p { font-size: .93rem; margin: 0 0 .6rem; }
    @media (max-width: 720px) { .rpt-poster { grid-template-columns: 1fr; } }

    .rpt-contacts { display: flex; flex-wrap: wrap; gap: .5rem 2.5rem; }
    .rpt-contacts strong { display: block; color: var(--primary-dk); }
    /* The same walkthrough runs here or on a phone. On a computer the code
       hands it over to a phone; on a phone or tablet it would only point at
       itself, so it is hidden. */
    .rpt-qr { display: flex; align-items: center; gap: .75rem; margin: 1rem 0 0; }
    .rpt-qr img { width: 112px; height: 112px; flex: none; }
    .rpt-qr figcaption { font-size: .88rem; font-weight: 600; color: var(--gray-600, #4b5563); }
    @media (max-width: 900px), (pointer: coarse) { .rpt-qr { display: none; } }
    .rpt-fine { font-size: .82rem; color: var(--gray-500); margin: 0 0 1rem; }
  </style>
</head>
<body>

  <?php require_once __DIR__ . '/inc/nav.php'; bvtuNav(); ?>

  <section class="page-hero">
    <div class="container">
      <h1>Report an Injury or Incident</h1>
      <p>Violence, a threat, an injury or a near miss at work. Report it, document it, keep a copy.</p>
    </div>
  </section>

  <main class="page-content">
    <div class="container">

      <?php require_once __DIR__ . '/inc/hs-tabs.php'; hsTabs(); ?>

      <div class="rpt-steps">
        <section class="rpt-step">
          <div class="rpt-step-num">1</div>
          <h2>Make it safe</h2>
          <p>Get help or first aid, and medical care if you need it. Tell an administrator when it is safe.</p>
          <p>Write down the date, time and place, what happened, who saw it, and the effect on you.</p>
        </section>

        <section class="rpt-step">
          <div class="rpt-step-num">2</div>
          <h2>Complete a Form 6A</h2>
          <p>For violence, threats, injuries or near misses that affect you. No visible injury needed.</p>
          <p>Give it to your employer, not WorkSafeBC.</p>
          <a class="btn btn-primary" href="report.php">Fill it out together</a>
          <a class="btn btn-outline" href="<?= htmlspecialchars($form6a) ?>" target="_blank" rel="noopener">Blank form</a>
          <figure class="rpt-qr">
            <img src="images/report-qr.svg" width="112" height="112" alt="QR code for bvtu.ca/report">
            <figcaption>Or scan to fill it out on your phone</figcaption>
          </figure>
        </section>

        <section class="rpt-step">
          <div class="rpt-step-num">3</div>
          <h2>Share the copies</h2>
          <ul>
            <li>Keep one for yourself</li>
            <li>Give one to your employer</li>
            <li>Send one to your local president</li>
          </ul>
          <p class="rpt-muted">Note when and how you submitted it.</p>
        </section>
      </div>

      <div class="rpt-split">
        <section class="rpt-panel rpt-panel-6a">
          <h2>Report the event</h2>
          <h3>Form 6A → your employer</h3>
          <span class="rpt-key">A 6A documents the event. It does not start a claim.</span>
          <p>Complete any district incident report your employer asks for as well, and ask for follow-up.</p>
        </section>

        <section class="rpt-panel rpt-panel-ws">
          <h2>Injured, or symptoms later?</h2>
          <h3>Report separately to WorkSafeBC</h3>
          <p>Physical or psychological. Report it even if you have not missed work.</p>
          <a class="rpt-phone" href="tel:+18889675377">1-888-967-5377</a>
          <p class="rpt-muted">Teleclaim, Monday–Friday, 8 a.m.–6 p.m. Online any time.</p>
          <div class="rpt-btns">
            <a class="btn btn-outline" href="<?= htmlspecialchars($reportWs) ?>" target="_blank" rel="noopener">Report online</a>
          </div>
        </section>
      </div>

      <div class="rpt-split">
        <section class="rpt-panel rpt-warn">
          <h2>Told the 6A won't be accepted?</h2>
          <p>Keep your copy. Write down what you were told, by whom and when.</p>
          <p><strong>Contact your local president.</strong></p>
        </section>

        <section class="rpt-panel">
          <h2>After an incident</h2>
          <ul>
            <li>Ask what will be done about the hazard, and whether the incident will be reviewed.</li>
            <li>If you report an injury or symptoms, your employer must advise you to see a physician of your choice (OHS Reg. s. 4.31).</li>
            <li>Tell your health-care provider it happened at work.</li>
            <li>Need time off? Say it is from a workplace incident and ask how it will be recorded.</li>
            <li>Ask for a debrief, or Employee &amp; Family Assistance support, if you need it.</li>
          </ul>
        </section>
      </div>

      <div class="rpt-poster">
        <a href="documents/worksafe-reporting-guide.pdf" target="_blank" rel="noopener">
          <img src="images/worksafe-reporting-guide.jpg" width="1600" height="927" loading="lazy"
               alt="Poster: Did you experience violence, a threat, injury or near miss? Steps for Form 6A and WorkSafeBC reporting.">
        </a>
        <div>
          <h2>Print the poster</h2>
          <p>The same steps on one page, for the staff room. BVTU and CUPE Local 2145.</p>
          <a class="btn btn-primary" href="documents/worksafe-reporting-guide.pdf" target="_blank" rel="noopener">Download PDF<span class="sr-only"> (opens in a new tab)</span></a>
          <p class="rpt-muted" style="margin-top:.5rem">19 × 11 in landscape</p>
        </div>
      </div>

      <div class="rpt-more">
        <details>
          <summary>What counts as violence?</summary>
          <div class="rpt-more-body">
            <p>Under s. 4.27 of the <em>Occupational Health and Safety Regulation</em>, violence is the attempted or actual use of physical force by someone other than a worker, intended to cause injury to a worker. It includes a threatening statement or behaviour that gives a worker reasonable cause to believe they are at risk of injury, even without physical force (WorkSafeBC Policy R4.27-1).</p>
            <p>A student's age, intent, baseline behaviour or behaviour plan does not change what happened or remove the need to report its impact on you.</p>
            <p><a href="https://www.worksafebc.com/en/law-policy/occupational-health-safety/searchable-ohs-regulation/ohs-regulation/part-04-general-conditions" target="_blank" rel="noopener">OHS Regulation ss. 4.27–4.31</a> ·
               <a href="https://www.worksafebc.com/en/law-policy/occupational-health-safety/searchable-ohs-regulation/ohs-policies/policies-part-04" target="_blank" rel="noopener">Policy R4.27-1</a></p>
          </div>
        </details>

        <details>
          <summary>Psychological injury claims</summary>
          <div class="rpt-more-body">
            <?php /* From WorkSafeBC's "Frequently asked questions: Mental disorder
                     claims" (CM089, R26/03). The school examples are ours, written
                     to fit its two routes; WorkSafeBC gives none. Teachers and SEAs
                     are not on its presumption list, which is why the record matters. */ ?>
            <p>WorkSafeBC can cover a psychological injury (the Act calls it a <em>mental disorder</em>) that is either:</p>
            <ul>
              <li><strong>a reaction to a traumatic event at work</strong>, such as being assaulted by a student, or seeing a colleague or student seriously hurt; or</li>
              <li><strong>mainly caused by a significant work-related stressor</strong>, or a build-up of them, such as repeated threats or assaults over a term, or bullying and harassment.</li>
            </ul>
            <p>It must be diagnosed by a psychiatrist or psychologist (for example, PTSD, anxiety or depression). Stress from the employer's own employment decisions, such as workload, discipline, evaluations or a transfer, is not covered.</p>
            <p>Teachers and SEAs are not among the jobs WorkSafeBC presumes are linked to work, so the link has to be shown. Your Form 6A and notes are that record. A 6A itself does not need a diagnosis.</p>
            <p>Tell your doctor or counsellor it is related to work, report symptoms to your employer and WorkSafeBC as soon as you can, even weeks later, and keep in touch with your employer about different duties if you need them. It is against the law for an employer to tell you not to report to WorkSafeBC.</p>
            <p><a href="https://www.worksafebc.com/en/claims/report-workplace-injury-illness/mental-health-injury-claims" target="_blank" rel="noopener">WorkSafeBC: Mental health injury claims</a> ·
               <a href="https://www.worksafebc.com/resources/health-care-providers/guides/frequently-asked-questions-mental-disorder-claims?lang=en" target="_blank" rel="noopener">FAQ: Mental disorder claims</a></p>
          </div>
        </details>

        <details>
          <summary>Student plans and worker safety</summary>
          <div class="rpt-more-body">
            <p>A student behaviour or support plan and a worker safety plan do different jobs. One does not replace the other.</p>
            <p>After an incident, ask your supervisor and the joint health and safety committee to review the risk controls, safe-work instructions and training. Where student behaviour is part of the risk, ask that the student's plan and the worker instructions be reviewed together.</p>
          </div>
        </details>

        <details>
          <summary>Where are the forms at my school? (Article E.3)</summary>
          <div class="rpt-more-body">
            <p>For BCTF members, Article E.3 of the 2025–2029 Provincial Collective Agreement says the employer must tell staff each September where violence-prevention resources, procedures and forms are, and put a review of them on a staff-meeting agenda before October 31. Ask your administrator.</p>
            <p>SEAs and other CUPE members: ask your supervisor or CUPE representative for your local procedures.</p>
          </div>
        </details>
      </div>

      <section class="rpt-panel" style="margin-bottom:1.25rem">
        <h2>Need support?</h2>
        <div class="rpt-contacts">
          <div><strong>BVTU President</strong><a href="mailto:lp54@bctf.ca">lp54@bctf.ca</a></div>
          <div><strong>CUPE Local 2145</strong><a href="mailto:president@cupe2145.ca">president@cupe2145.ca</a></div>
        </div>
      </section>

      <p class="rpt-fine">General information for B.C. school staff. It does not replace WorkSafeBC requirements, district procedures or advice from your union representative.</p>

    </div>
  </main>

  <?php require_once __DIR__ . '/inc/footer.php'; bvtuFooter(); ?>

  <script src="js/site.js?v=<?= @filemtime(__DIR__ . '/js/site.js') ?>"></script>
  <script src="js/search.js"></script>
</body>
</html>
