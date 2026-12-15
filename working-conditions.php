<?php
/**
 * working-conditions.php — the Working Conditions section page.
 *
 * The subject directory comes from bvtuNavSections() in inc/nav.php, the same
 * list as the menu. These pages were a group under Contract & Benefits until
 * December 2026. Public: nothing here needs a login.
 */
require_once __DIR__ . '/members/auth.php';   // so the nav can tell you are signed in
require_once __DIR__ . '/inc/nav.php';
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="site-root" content="">
  <title>Working Conditions — Bulkley Valley Teachers' Union</title>
  <meta name="description" content="Class size and remedy, health and safety, reporting an injury, and your right to refuse unsafe work.">
  <link rel="stylesheet" href="css/style.css?v=<?= @filemtime(__DIR__ . '/css/style.css') ?>">
  <link rel="icon" href="favicon.ico">
</head>
<body>

  <?php bvtuNav(); ?>

  <section class="page-hero">
    <div class="container">
      <h1>Working Conditions</h1>
      <p><?= bvtuNavSections()['conditions']['intro'] ?></p>
    </div>
  </section>

  <main class="page-content">
    <div class="container">

      <?php bvtuTopicDirectory(['conditions']); ?>

      <div class="section-group">
        <h2 class="section-group-title">Outside help</h2>
        <ul class="topic-support-links">
          <li><a href="https://www.worksafebc.com" target="_blank" rel="noopener">WorkSafeBC — claims and workplace injury</a></li>
        </ul>
      </div>

      <p class="section-more">Not sure where your question fits? <a href="contact.php">Contact the union</a>.</p>

    </div>
  </main>

  <?php require_once __DIR__ . '/inc/footer.php'; bvtuFooter(); ?>

  <script src="js/site.js?v=<?= @filemtime(__DIR__ . '/js/site.js') ?>"></script>
  <script src="js/search.js"></script>
</body>
</html>
