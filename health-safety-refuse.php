<?php
/*
 * Refusing unsafe work — the OHS Regulation s. 3.12 procedure as steps, with
 * the BCTF handout (page 29 of the BCTF Health and Safety Handbook 2023, a
 * BCPSEA flowchart) to download.
 *
 * The flowchart's two investigation rounds have the same shape: fixed and you
 * agree, you go back; otherwise it moves up a level. So it is drawn here as
 * three levels with one "if it is still unsafe" line each, not as the
 * branching chart, which does not survive a phone screen. The PDF carries the
 * chart for anyone who wants it.
 */
require_once __DIR__ . '/members/auth.php';
$loggedIn = isLoggedIn();
$member   = $loggedIn ? getMember() : null;
$pdf = 'documents/health-safety/refusal-of-unsafe-work-flowchart.pdf';
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="site-root" content="">
  <title>Refuse Unsafe Work — Bulkley Valley Teachers' Union</title>
  <meta name="description" content="Your right to refuse unsafe work: the steps under the B.C. OHS Regulation, from reporting to your supervisor to a WorkSafeBC prevention officer, and the BCTF flowchart.">
  <link rel="stylesheet" href="css/style.css?v=<?= @filemtime(__DIR__ . '/css/style.css') ?>">
  <link rel="icon" href="favicon.ico">
  <style>
    .ruw-flow { list-style: none; margin: 0 0 2rem; padding: 0; counter-reset: ruw; }
    .ruw-level { position: relative; background: var(--white); border: 1.5px solid var(--border); border-radius: var(--radius);
                 padding: 1.15rem 1.25rem 1rem 4rem; margin: 0 0 1.5rem; counter-increment: ruw; }
    .ruw-level::before { content: counter(ruw); position: absolute; left: 1.1rem; top: 1.1rem; width: 2rem; height: 2rem; border-radius: 50%;
                         background: var(--primary); color: var(--white); font-weight: 800; display: flex; align-items: center; justify-content: center; }
    .ruw-level:not(:last-child)::after { content: ''; position: absolute; left: 2.05rem; bottom: -1.5rem; height: 1.5rem; border-left: 2px solid var(--border); }
    .ruw-level h2 { font-size: 1.1rem; font-weight: 800; color: var(--primary-dk); margin: 0 0 .4rem; }
    .ruw-level p { font-size: .93rem; line-height: 1.55; margin: 0 0 .5rem; }
    .ruw-out { display: flex; flex-wrap: wrap; gap: .5rem; margin-top: .6rem; }
    .ruw-out span { font-size: .85rem; border-radius: var(--radius-s); padding: .3rem .6rem; }
    .ruw-ok   { background: var(--accent); color: var(--primary-dk); }
    .ruw-next { background: #fff6e0; color: #6b4a00; font-weight: 700; }
    .ruw-last { border-color: var(--gray-400); }
    .ruw-last::before { background: var(--gray-600); }

    .ruw-split { display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 1rem; margin: 0 0 2rem; }
    .ruw-panel { border: 1.5px solid var(--border); border-radius: var(--radius); background: var(--white); padding: 1.25rem; }
    .ruw-panel h2 { font-size: .8rem; font-weight: 800; letter-spacing: .08em; text-transform: uppercase; color: var(--gray-600); margin: 0 0 .5rem; }
    .ruw-panel p, .ruw-panel li { font-size: .93rem; line-height: 1.55; margin: 0 0 .5rem; }
    .ruw-panel ul { padding-left: 1.1rem; margin: 0 0 .5rem; }
    .ruw-muted { color: var(--gray-500); font-size: .85rem !important; }
    .ruw-fine { font-size: .82rem; color: var(--gray-500); margin: 0 0 1rem; }
  </style>
</head>
<body>

  <?php require_once __DIR__ . '/inc/nav.php'; bvtuNav(); ?>

  <section class="page-hero">
    <div class="container">
      <h1>Refuse Unsafe Work</h1>
      <p>You have the right to refuse work you have reasonable cause to believe is dangerous. Here is how it works.</p>
    </div>
  </section>

  <main class="page-content">
    <div class="container">

      <?php require_once __DIR__ . '/inc/hs-tabs.php'; hsTabs(); ?>

      <ol class="ruw-flow">
        <li class="ruw-level">
          <h2>Tell your supervisor, right away</h2>
          <p>Say what the hazard is and that you are refusing unsafe work. Your supervisor or employer must investigate immediately and fix any unsafe condition without delay.</p>
          <div class="ruw-out">
            <span class="ruw-ok">Fixed, or not unsafe, and you agree → back to work</span>
            <span class="ruw-next">Still unsafe → level 2</span>
          </div>
        </li>
        <li class="ruw-level">
          <h2>Second investigation, with a worker rep</h2>
          <p>The supervisor or employer investigates again with you and a worker member of the joint health and safety committee, or a worker chosen by your union.</p>
          <div class="ruw-out">
            <span class="ruw-ok">Fixed, or not unsafe, and you agree → back to work</span>
            <span class="ruw-next">Still unsafe → level 3</span>
          </div>
        </li>
        <li class="ruw-level ruw-last">
          <h2>WorkSafeBC</h2>
          <p>You and the employer must immediately notify a WorkSafeBC prevention officer, who investigates without undue delay and issues a report.</p>
          <p><a href="tel:+18886217233">1-888-621-7233</a> <span class="ruw-muted">WorkSafeBC Prevention Information Line</span></p>
        </li>
      </ol>

      <div class="ruw-split">
        <section class="ruw-panel">
          <h2>While it is being sorted out</h2>
          <ul>
            <li>You can be given other work for the time being, without loss of pay.</li>
            <li>The refused work cannot go to someone else until it is resolved, unless the employer first tells that worker and your worker rep in writing: that you refused, the hazard, why they say it is safe, and that the other worker can refuse too.</li>
            <li>You cannot be disciplined or penalized for following these steps.</li>
          </ul>
          <p class="ruw-muted">OHS Regulation ss. 3.12–3.13</p>
        </section>

        <section class="ruw-panel">
          <h2>Get help early</h2>
          <p>Call your local president or your school's joint health and safety rep as soon as you refuse. Write down what you reported, to whom and when.</p>
          <p><a href="mailto:lp54@bctf.ca">lp54@bctf.ca</a></p>
          <p class="ruw-muted">CUPE members: <a href="mailto:president@cupe2145.ca">president@cupe2145.ca</a></p>
        </section>

        <section class="ruw-panel">
          <h2>The flowchart</h2>
          <p>The same steps as a one-page chart, from the BCTF Health and Safety Handbook.</p>
          <a class="btn btn-primary" href="<?= $pdf ?>" target="_blank" rel="noopener">Download PDF<span class="sr-only"> (opens in a new tab)</span></a>
        </section>
      </div>

      <p class="ruw-fine">
        <a href="https://www.worksafebc.com/en/health-safety/create-manage/rights-responsibilities/refusing-unsafe-work" target="_blank" rel="noopener">WorkSafeBC: Refusing unsafe work</a> ·
        <a href="https://www.worksafebc.com/en/law-policy/occupational-health-safety/searchable-ohs-regulation/ohs-regulation/part-03-rights-and-responsibilities" target="_blank" rel="noopener">OHS Regulation Part 3</a>
      </p>

    </div>
  </main>

  <?php require_once __DIR__ . '/inc/footer.php'; bvtuFooter(); ?>

  <script src="js/site.js?v=<?= @filemtime(__DIR__ . '/js/site.js') ?>"></script>
  <script src="js/search.js"></script>
</body>
</html>
