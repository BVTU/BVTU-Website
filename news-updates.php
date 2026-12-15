<?php
/**
 * news-updates.php — the BVTU section page.
 *
 * The subject directory from bvtuNavSections() in inc/nav.php, with the
 * 2026 trustee election archive as one more group in the same grid.
 */
require_once __DIR__ . '/members/auth.php';           // so the nav can tell you are signed in
require_once __DIR__ . '/inc/nav.php';
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="site-root" content="">
  <title>BVTU — Bulkley Valley Teachers' Union</title>
  <meta name="description" content="BVTU events and meetings, newsletters, the union and its governance, and the 2026 trustee election archive.">
  <link rel="stylesheet" href="css/style.css?v=<?= @filemtime(__DIR__ . '/css/style.css') ?>">
  <link rel="icon" href="favicon.ico">
</head>
<body>

  <?php bvtuNav(); ?>

  <section class="page-hero">
    <div class="container">
      <h1>BVTU</h1>
      <p><?= bvtuNavSections()['news']['intro'] ?></p>
    </div>
  </section>

  <main class="page-content">
    <div class="container">

      <?php
      // The 2026 trustee election archive: those pages lost their only routes
      // when the homepage promotion came down on 18 October, so this is their
      // permanent home. Same directory grid as the menu groups above it.
      bvtuTopicDirectory(['news'], ['extra' => [[
          'label' => '2026 trustee election', 'id' => 'election-2026', 'items' => [
              ['label' => 'All-candidates forum recording', 'url' => 'forum.php'],
              ['label' => 'Candidate survey responses',     'url' => 'trustee-candidates.php'],
              ['label' => 'Candidate responses (PDF)',
               'url'   => 'documents/BVTU-Trustee-Candidate-Responses-2026-09-28.pdf', 'ext' => true],
              ['label' => 'Trustee zone map',               'url' => 'trustee-zones.php'],
          ],
      ]]]); ?>

    </div>
  </main>

  <?php require_once __DIR__ . '/inc/footer.php'; bvtuFooter(); ?>

  <script src="js/site.js?v=<?= @filemtime(__DIR__ . '/js/site.js') ?>"></script>
  <script src="js/search.js"></script>
</body>
</html>
