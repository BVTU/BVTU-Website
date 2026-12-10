<?php
/**
 * hs-tabs.php — the tab row shared by the Health & Safety pages.
 *
 * Three pages, one topic: the overview, reporting an incident, and refusing
 * unsafe work. Someone on one of them is often one click from needing another
 * (an assault that leaves a hazard behind it), so each carries the same row.
 * It sits under the page hero, above the content.
 *
 * The current tab is worked out from the script name, like the main nav, so a
 * page never passes it by hand. Add a page here and nowhere else.
 */
function hsTabs(): void {
    $tabs = [
        'health-safety.php'        => 'Overview',
        'health-safety-report.php' => 'Report an incident',
        'health-safety-refuse.php' => 'Refuse unsafe work',
    ];
    if (!reportItShown()) unset($tabs['health-safety-report.php']);   // see inc/env.php
    $here = basename($_SERVER['SCRIPT_NAME'] ?? '');
    ?>
  <style>
    .hs-tabs { display: flex; gap: .35rem; overflow-x: auto; scrollbar-width: none; border-bottom: 2px solid var(--border); margin: 0 0 1.75rem; }
    .hs-tabs a { white-space: nowrap; flex-shrink: 0; padding: .6rem 1rem; font-weight: 700; font-size: .93rem; color: var(--gray-600); text-decoration: none;
                 border: 2px solid transparent; border-bottom: 0; border-radius: var(--radius-s) var(--radius-s) 0 0; margin-bottom: -2px; }
    .hs-tabs a:hover { color: var(--primary-dk); background: var(--gray-50); }
    .hs-tabs a[aria-current="page"] { color: var(--primary-dk); background: var(--white); border-color: var(--border); border-bottom: 2px solid var(--white); }
    @media (max-width: 480px) { .hs-tabs { gap: 0; } .hs-tabs a { padding: .5rem .5rem; font-size: .8rem; } }
  </style>
  <nav class="hs-tabs" aria-label="Health and safety">
    <?php foreach ($tabs as $file => $label): ?>
    <a href="<?= $file ?>"<?= $file === $here ? ' aria-current="page"' : '' ?>><?= htmlspecialchars($label) ?></a>
    <?php endforeach; ?>
  </nav>
    <?php
}
