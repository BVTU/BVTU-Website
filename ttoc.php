<?php
/*
 * The TTOC home page: one card per topic, from the 'ttoc' section in
 * inc/nav.php. Each topic is its own page — see inc/ttoc-page.php.
 */
require_once __DIR__ . '/inc/ttoc-page.php';
ttocPageStart('TTOC Resources',
    'Resources for Teachers Teaching on Call in SD54 — copier login, EI, call-out pay, experience credit, sick leave and benefits.',
    'For Teachers Teaching on Call in SD54.',
    true);
?>

      <div style="margin-bottom:2.5rem;">
        <?php // The handbook has its own section below, with the contact sheet. ?>
        <?php bvtuSectionCards('ttoc', ['headings' => false, 'skip' => ['documents/ttoc-handbook-2025-2026.pdf']]); ?>
      </div>

      <!-- ── TTOC Handbook ──────────────────────────────────────── -->
      <div class="ttoc-section">
        <div class="ttoc-section-head">
          <div class="ttoc-icon"><svg viewBox="0 0 24 24"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6"/><path d="M8 13h8"/><path d="M8 17h8"/></svg></div>
          TTOC Handbook 2025–2026
        </div>
        <p>The SD54 and BVTU handbook for Teachers Teaching on Call: call-out, arrival at the school, expectations, and Atrieve dispatch.</p>
        <a href="documents/ttoc-handbook-2025-2026.pdf" target="_blank" rel="noopener" class="btn btn-outline" style="margin-top:.5rem;display:inline-block;font-size:.9rem;">TTOC Handbook (PDF)</a>
        <a href="documents/ttoc-school-contacts-2025-2026.pdf" target="_blank" rel="noopener" class="btn btn-outline" style="margin-top:.5rem;display:inline-block;font-size:.9rem;">School Contacts (PDF)</a>
      </div>

<?php ttocPageEnd(); ?>
