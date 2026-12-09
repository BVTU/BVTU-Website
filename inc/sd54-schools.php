<?php
/**
 * sd54-schools.php — SD54 work sites, for forms that ask "where do you work".
 *
 * Used by report.php to fill the employer section of WorkSafeBC Form 6A from
 * one tap. Copied from the SD54 School Contacts list in the TTOC handbook
 * (documents/ttoc-school-contacts-2025-2026.pdf, revised Aug 2025). Principals
 * change; every value lands in an editable field, so a stale name costs the
 * member one correction, not a wrong form. Update this when the list is
 * reissued.
 *
 * 'admins' are who a member can send their 6A to from report.php, by
 * report-email.php only. The first is the default; with more than one the
 * member picks. Empty means no send button for that school. Addresses are as
 * Cody supplied them (Dec 2026), never guessed from a name: a misdirected
 * injury report is worse than no button.
 *
 * The BVLC address is printed as "3966 2rd Avenue" in the source; 2nd is
 * assumed.
 */
function sd54Employer(): string {
    return 'School District No. 54 (Bulkley Valley)';
}

function sd54Schools(): array {
    return [
        ['name' => 'Muheim Memorial Elementary', 'town' => 'Smithers',
         'address' => '3659 3rd Avenue, Smithers, BC V0J 2N0',
         'contact' => 'Liliana Pesce, Principal', 'phone' => '250-847-2688', 
         'admins' => [['name' => 'Liliana Pesce', 'email' => 'liliana.pesce@sd54.bc.ca']]],
        ['name' => 'Walnut Park Elementary', 'town' => 'Smithers',
         'address' => '4092 Mountainview Drive, Smithers, BC V0J 2N0',
         'contact' => 'Jaksun Grice, Principal', 'phone' => '250-847-4464', 
         'admins' => [['name' => 'Jaksun Grice', 'email' => 'jaksun.grice@sd54.bc.ca']]],
        ['name' => 'Smithers Secondary', 'town' => 'Smithers',
         'address' => '4408 3rd Avenue, Smithers, BC V0J 2N0',
         'contact' => 'Julie Krall, Principal', 'phone' => '250-847-2231', 
         'admins' => [['name' => 'Julie Krall', 'email' => 'jkrall@sd54.bc.ca'], ['name' => 'Craig Bolton', 'email' => 'craig.bolton@sd54.bc.ca'], ['name' => 'Scott Richmond', 'email' => 'scott.richmond@sd54.bc.ca']]],
        ['name' => 'Bulkley Valley Learning Centre', 'town' => 'Smithers',
         'address' => 'CMC Campus, Rm 121, 3966 2nd Avenue, Smithers, BC V0J 2N0',
         'contact' => 'Matt Perry', 'phone' => '250-877-3218', 
         'admins' => []],
        ['name' => 'BV Education Connection', 'town' => 'Smithers',
         'address' => 'Box 758, Smithers, BC V0J 2N0',
         'contact' => 'Jana Fox, Assistant Superintendent', 'phone' => '250-877-6820', 
         'admins' => []],
        ['name' => 'Telkwa Elementary', 'town' => 'Telkwa',
         'address' => '1000 Hankin Avenue, Telkwa, BC V0J 2X0',
         'contact' => 'Dustin Hersee, Principal', 'phone' => '250-846-5851', 
         'admins' => [['name' => 'Dustin Hersee', 'email' => 'dustin.hersee@sd54.bc.ca']]],
        ['name' => 'Houston Secondary', 'town' => 'Houston',
         'address' => '1771 Walker Road, Houston, BC V0J 1Z0',
         'contact' => 'Dwayne Anderson, Principal', 'phone' => '250-845-7217', 
         'admins' => [['name' => 'Dwayne Anderson', 'email' => 'danderson@sd54.bc.ca']]],
        ['name' => 'Silverthorne Elementary', 'town' => 'Houston',
         'address' => '3455 13th Street, Houston, BC V0J 1Z0',
         'contact' => 'Mark Fehr, Principal', 'phone' => '250-845-2228', 
         'admins' => [['name' => 'Mark Fehr', 'email' => 'ma-fehr@sd54.bc.ca']]],
        ['name' => 'Twain Sullivan Elementary', 'town' => 'Houston',
         'address' => '1771 Walker Road, Houston, BC V0J 1Z0',
         'contact' => 'Mary Neto, Principal', 'phone' => '250-845-2227', 
         'admins' => [['name' => 'Mary Neto', 'email' => 'mary.neto@sd54.bc.ca']]],
    ];
}

/**
 * The local presidents a member can copy. Keys are what the page sends; the
 * address is looked up here, never taken from the request.
 */
function reportUnions(): array {
    return [
        'bvtu' => ['name' => 'BVTU',      'president' => 'BVTU president',      'email' => 'lp54@bctf.ca'],
        'cupe' => ['name' => 'CUPE 2145', 'president' => 'CUPE 2145 president', 'email' => 'president@cupe2145.ca'],
    ];
}
