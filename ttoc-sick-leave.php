<?php
require_once __DIR__ . '/inc/ttoc-page.php';
ttocPageStart('Sick Leave',
    'Sick leave for TTOCs in SD54 — the five paid and three unpaid Employment Standards Act days, and the separate collective agreement entitlement on day 21.',
    'Your five sick days, and what changes on day 21 of an assignment.');
?>

      <!-- ── Sick Leave ─────────────────────────────────────────── -->
      <div class="ttoc-section">
        <p>TTOCs have two separate sick leave entitlements.</p>

        <div class="callout-cards">
          <div class="callout-card primary">
            <div class="callout-pct">5 + 3</div>
            <div class="callout-time">Employment Standards Act</div>
            <div class="callout-desc">5 paid and 3 unpaid days each calendar year</div>
          </div>
          <div class="callout-card">
            <div class="callout-pct">Day 21</div>
            <div class="callout-time">Collective Agreement G.22</div>
            <div class="callout-desc">Full teacher sick leave after 21 consecutive days in one assignment</div>
          </div>
        </div>
      </div>

<?php /* ESA s.49.1 and Employment Standards Regulation s.45.031 (5 days).
           The 90 days are days of employment, not days worked (CUPE K-12
           bulletin, April 2022 reads it the same way), so we count from hire
           onto the TTOC list. That is our reading of the wording, hence "BVTU
           reads". Pay is an average day's pay by the s.49.1 formula; how SD54
           averages irregular call-outs is still to be confirmed. */ ?>
      <div class="ttoc-section">
        <div class="ttoc-section-head">The 5 ESA days</div>
        <ul>
          <li><strong>The day must already be booked.</strong> You call in sick for a TTOC assignment you have accepted, before it starts.</li>
          <li><strong>Eligible after 90 days of employment</strong> — calendar days since you were hired onto the TTOC list, not days worked. BVTU reads the Act this way.</li>
          <li><strong>Full 5 days every calendar year.</strong> Not prorated if you're hired mid-year; unused days don't carry over. A fresh 5 on January 1.</li>
          <li><strong>Paid at an average day's pay</strong>, by the formula in section 49.1 of the Act.</li>
        </ul>

        <div class="milestone">
          <strong>Day 21 is different.</strong> Once you have been in the same assignment for <strong>21 consecutive days</strong>, Clause G.22 of the collective agreement gives you the same sick leave as a continuing teacher. That is a separate entitlement, not part of the 5 ESA days.
        </div>

        <div class="info-box" style="font-size:.9rem;margin-top:.5rem;">
          A provincial grievance is currently active regarding TTOC sick leave when illness prevents accepting work (as opposed to cancelling a booked assignment). Contact the BVTU president for the latest status.
        </div>
      </div>

<?php ttocPageEnd(); ?>
