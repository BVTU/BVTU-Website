<?php
require_once __DIR__ . '/inc/ttoc-page.php';
ttocPageStart('Sick Leave',
    'Sick leave for TTOCs in SD54 — the five paid and three unpaid Employment Standards Act days, and the separate collective agreement entitlement on day 21.',
    'Your five sick days, how to take one, and what changes on day 21.');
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
          <li><strong>For a call-out you can't work because you're sick</strong> — one you had accepted, or one you decline as Illness in Atrieve.</li>
          <li><strong>Eligible after 90 days of employment</strong> — calendar days since you were hired onto the TTOC list, not days worked. BVTU reads the Act this way.</li>
          <li><strong>Full 5 days every calendar year.</strong> Not prorated if you're hired mid-year; unused days don't carry over. A fresh 5 on January 1.</li>
        </ul>
      </div>

      <div class="ttoc-section">
        <div class="ttoc-section-head">How to take a sick day</div>
        <p class="ttoc-case">You had already accepted the call-out:</p>
        <ol class="ttoc-steps">
          <li><strong>Cancel it.</strong> With less than 24 hours to go, Atrieve won't let you, so text the school's admin that you're sick and can't come in. They will cancel it.</li>
          <li><strong>Email payroll</strong> that you're taking an ESA sick day.</li>
        </ol>
        <p class="ttoc-case">The call-out comes in while you're sick, the night before or the morning of:</p>
        <ol class="ttoc-steps">
          <li><strong>Decline it in Atrieve</strong> and choose <strong>Illness</strong> as the reason.</li>
          <li><strong>Email payroll</strong> that you're taking an ESA sick day.</li>
        </ol>
        <p>Payroll is the contact named at the bottom of your pay stub — currently Dion Brook, <a href="mailto:dion.brook@sd54.bc.ca">dion.brook@sd54.bc.ca</a>, 250-877-6825. Just say you're sick; no details.</p>
        <blockquote class="ttoc-email">I was called out on <em>[date]</em> to work at <em>[school]</em> for <em>[teacher]</em>, but I am sick and I am taking an ESA sick day.</blockquote>
      </div>

<?php /* s.49.1(3) average day's pay = amount paid or payable for work done
           and wages earned in the 30 calendar days before the leave (incl.
           vacation pay, stat pay, ESA sick pay; excl. overtime) / days worked
           or wages earned in that window (paid stats, vacation and ESA sick
           days count). gov.bc.ca guidance: not based on the hours scheduled
           on the sick day, and there are no partial sick days, so a booked
           part day (two blocks, 0.4, 0.6) called in sick still gets the full
           average. Part-day call-outs count as a whole day in the divisor,
           which is what pulls a TTOC's average below a full day's rate. */ ?>
      <div class="ttoc-section">
        <div class="ttoc-section-head">How the ESA days are paid</div>
        <div class="sick-formula" role="math" aria-label="Average day's pay equals earnings in the 30 days before you're sick, divided by days you were paid for in those 30 days">
          <span class="sf-lhs">Average day's pay</span>
          <span class="sf-op">=</span>
          <span class="sf-frac">
            <span class="sf-num">Earnings in the 30 days before you're sick</span>
            <span class="sf-den">Days you were paid for in those 30 days</span>
          </span>
        </div>

        <div class="sick-formula example" role="math" aria-label="Example: 8 full days and 2 two-block days. Earnings of 8 plus 0.5 plus 0.5, or 9 days' pay, divided by 10 days worked, equals 0.9 of a day's pay">
          <span class="sf-caption">Example: 8 full days + 2 two-block days</span>
          <span class="sf-frac">
            <span class="sf-num"><span class="sf-tag">Earnings</span> 8 + 0.5 + 0.5 = 9 days' pay</span>
            <span class="sf-den"><span class="sf-tag">Days worked</span> 8 + 2 = 10 days</span>
          </span>
          <span class="sf-op">=</span>
          <span class="sf-result">0.9 of a day's pay</span>
        </div>

        <ul>
          <li>So in this example, each sick day pays 0.9 of a day, whether you were booked for two blocks or a full day.</li>
          <li>Any part-day call-out (two blocks, a 0.4 or a 0.6) counts as a whole day, so part days in those 30 days pull your sick pay below a full day's rate.</li>
        </ul>
      </div>

      <div class="ttoc-section">

        <div class="milestone">
          <strong>Day 21 is different.</strong> Once you have been in the same assignment for <strong>21 consecutive days</strong>, Clause G.22 of the collective agreement gives you the same sick leave as a continuing teacher. That is a separate entitlement, not part of the 5 ESA days.
        </div>
      </div>

      <div class="ttoc-section" style="font-size:.9rem;">
        <div class="ttoc-section-head">Sources</div>
        <ul>
          <li><a href="https://www.bclaws.gov.bc.ca/civix/document/id/complete/statreg/00_96113_01" target="_blank" rel="noopener">Employment Standards Act, section 49.1</a> (BC Laws)</li>
          <li><a href="https://www2.gov.bc.ca/gov/content/employment-business/employment-standards-advice/employment-standards/forms-resources/igm/esa-part-6-section-49-1" target="_blank" rel="noopener">Province's interpretation guide to section 49.1</a> (gov.bc.ca)</li>
          <li><a href="https://www2.gov.bc.ca/gov/content/employment-business/employment-standards-advice/employment-standards/forms-resources/igm/esr-part-7-02-section-45-031" target="_blank" rel="noopener">Employment Standards Regulation, section 45.031: the 5 days</a> (gov.bc.ca)</li>
          <li><a href="https://www.cupe.bc.ca/2022/04/12/bulletin-paid-sick-leave-for-all-k-12-members" target="_blank" rel="noopener">CUPE BC bulletin on paid sick leave in K-12, April 2022</a></li>
        </ul>
      </div>

<?php ttocPageEnd(); ?>
