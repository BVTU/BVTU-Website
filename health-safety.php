<?php
require_once __DIR__ . '/members/auth.php';
$loggedIn = isLoggedIn();
$member   = $loggedIn ? getMember() : null;
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="site-root" content="">
  <title>Health &amp; Safety — Bulkley Valley Teachers' Union</title>
  <meta name="description" content="BVTU health and safety resources — workplace committees, WorkSafe forms, and reporting unsafe work.">
  <link rel="stylesheet" href="css/style.css?v=<?= @filemtime(__DIR__ . '/css/style.css') ?>">
  <link rel="icon" href="favicon.ico">
</head>
<body>

  <?php require_once __DIR__ . '/inc/nav.php'; bvtuNav(); ?>

  <section class="page-hero">
    <div class="container">
      <h1>Health &amp; Safety</h1>
      <p>Your workplace safety matters. Resources, forms, and support for BVTU members.</p>
    </div>
  </section>

  <main class="page-content">
    <div class="container">

      <?php require_once __DIR__ . '/inc/hs-tabs.php'; hsTabs(); ?>

      <!-- QUICK-ACCESS CARDS -->
      <style>
        .member-page-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(210px, 1fr)); gap: 1rem; margin-bottom: 2.5rem; }
        .member-page-card { display: flex; flex-direction: column; background: var(--white); border: 1.5px solid var(--border); border-radius: var(--radius); padding: 1.4rem 1.25rem 1.2rem; text-decoration: none; color: var(--text); transition: border-color .15s, box-shadow .15s, transform .12s; }
        .member-page-card:hover { border-color: var(--primary); box-shadow: 0 4px 18px rgba(27,107,66,.1); transform: translateY(-2px); color: var(--text); }
        .member-page-card-icon { width: 40px; height: 40px; background: var(--accent); border-radius: 10px; display: flex; align-items: center; justify-content: center; margin-bottom: .9rem; flex-shrink: 0; }
        .member-page-card-icon svg { width: 20px; height: 20px; stroke: var(--primary); fill: none; stroke-width: 2; stroke-linecap: round; stroke-linejoin: round; }
        .member-page-card h3 { font-size: 1rem; font-weight: 800; color: var(--primary); margin: 0 0 .35rem; }
        .member-page-card p { font-size: .85rem; color: var(--gray-500); margin: 0; line-height: 1.55; flex: 1; }
        .member-page-card-arrow { font-size: .82rem; font-weight: 700; color: var(--primary); margin-top: .9rem; }
      </style>
      <div class="member-page-grid">

        <?php if (reportItShown()): ?>
        <a href="health-safety-report.php" class="member-page-card">
          <div class="member-page-card-icon">
            <svg viewBox="0 0 24 24"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="12" y1="12" x2="12" y2="18"/><line x1="9" y1="15" x2="15" y2="15"/></svg>
          </div>
          <h3>Report an Injury or Incident</h3>
          <p>Violence, threats, injuries or near misses — Form 6A, WorkSafeBC, and a poster for the staff room.</p>
          <div class="member-page-card-arrow">What to do →</div>
        </a>
        <?php endif; ?>

        <a href="health-safety-refuse.php" class="member-page-card">
          <div class="member-page-card-icon">
            <svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/><line x1="4.93" y1="4.93" x2="19.07" y2="19.07"/></svg>
          </div>
          <h3>Refuse Unsafe Work</h3>
          <p>The steps when you believe work is dangerous, and the BCTF flowchart.</p>
          <div class="member-page-card-arrow">How it works →</div>
        </a>

        <a href="contact.php" class="member-page-card">
          <div class="member-page-card-icon">
            <svg viewBox="0 0 24 24"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
          </div>
          <h3>Workplace Safety Committee</h3>
          <p>Joint OH&amp;S committee — raise a safety concern with your school rep or union president.</p>
          <div class="member-page-card-arrow">Contact us →</div>
        </a>

        <a href="https://www.worksafebc.com/en/health-safety/hazards-exposures/violence" target="_blank" rel="noopener" class="member-page-card">
          <div class="member-page-card-icon">
            <svg viewBox="0 0 24 24"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
          </div>
          <h3>Violence in the Workplace</h3>
          <p>Your rights, how to report incidents, and WorkSafe BC guidance on violence prevention.</p>
          <div class="member-page-card-arrow">View resources →</div>
        </a>

        <a href="https://www.worksafebc.com" target="_blank" rel="noopener" class="member-page-card">
          <div class="member-page-card-icon">
            <svg viewBox="0 0 24 24"><polyline points="9 11 12 14 22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/></svg>
          </div>
          <h3>WorkSafe BC</h3>
          <p>Report workplace injuries, access claim forms, and get guidance from WorkSafe BC.</p>
          <div class="member-page-card-arrow">Visit WorkSafe BC →</div>
        </a>

      </div>

    </div>
  </main>

  <?php require_once __DIR__ . '/inc/footer.php'; bvtuFooter(); ?>

  <script src="js/site.js?v=<?= @filemtime(__DIR__ . '/js/site.js') ?>"></script>
  <script src="js/search.js"></script>
</body>
</html>
