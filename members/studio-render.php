<?php
/** Server-side rendering adapter for the BVTU publisher campaign schema. */
function studioEsc(string $s): string { return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function studioInline(string $s, array $phrases): string {
    $phrases = array_values(array_filter($phrases, function ($p) { return is_string($p) && $p !== ''; }));
    usort($phrases, function ($a, $b) { return strlen($b) - strlen($a); });
    $out = '';
    while ($s !== '') {
        $pos = false; $match = '';
        foreach ($phrases as $p) { $n = strpos($s, $p); if ($n !== false && ($pos === false || $n < $pos)) { $pos = $n; $match = $p; } }
        if ($pos === false) { $out .= studioEsc($s); break; }
        $out .= studioEsc(substr($s, 0, $pos)) . '<strong>' . studioEsc($match) . '</strong>';
        $s = substr($s, $pos + strlen($match));
    }
    return str_replace("\n", '<br>', $out);
}
function studioP(string $s, array $phrases): string { return '<p style="margin:0 0 14px;font-size:16px;line-height:1.65">' . studioInline($s, $phrases) . '</p>'; }
function studioImage(array $i): string { $w = $i['width'] ?? 536; return '<p style="margin:18px 0"><img src="' . studioEsc($i['url']) . '" alt="' . studioEsc($i['alt']) . '" width="' . (int)$w . '" style="display:block;width:100%;max-width:' . (int)$w . 'px;height:auto;border:0"></p>'; }
function studioButton(array $b): string { return '<table role="presentation" cellspacing="0" cellpadding="0"><tr><td bgcolor="#0F481E" style="border-radius:4px"><a href="' . studioEsc($b['url']) . '" style="display:inline-block;padding:14px 24px;color:#fff;font-size:16px;font-weight:bold;text-decoration:none">' . studioEsc($b['label']) . '</a></td></tr></table>'; }
function studioRender(array $c, string $logo): array {
    $phrases = $c['boldPhrases'] ?? [];
    $parts = [$c['headline']];
    $html = '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . studioEsc($c['subject']) . '</title><style>@media(max-width:620px){.pad{padding-left:20px!important;padding-right:20px!important}h1{font-size:28px!important}}@media(max-width:480px){.book-cover,.book-copy{display:block!important;width:100%!important}}</style></head><body style="margin:0;background:#fff;color:#202820;font-family:Arial,Helvetica,sans-serif"><div style="display:none;max-height:0;overflow:hidden">' . studioEsc($c['preview']) . '</div><table role="presentation" width="100%" cellspacing="0" cellpadding="0"><tr><td align="center"><table role="presentation" width="600" cellspacing="0" cellpadding="0" style="width:100%;max-width:600px;background:#fff"><tr><td class="pad" align="right" style="padding:16px 32px;font-size:12px"><a href="*|ARCHIVE|*" style="color:#526052">View this email in your browser</a></td></tr><tr><td align="center" style="padding:12px 32px 24px"><img src="' . studioEsc($logo) . '" width="220" alt="Bulkley Valley Teachers’ Union (BVTU) mountain logo" style="display:block;width:220px;max-width:100%;height:auto"></td></tr><tr><td class="pad" style="padding:0 32px 12px"><h1 style="margin:0 0 18px;color:#0F481E;font-size:32px;line-height:1.2">' . studioEsc($c['headline']) . '</h1>';
    if (!empty($c['hero'])) { $html .= studioImage($c['hero']); $parts[] = $c['hero']['alt'] . ': ' . $c['hero']['url']; }
    foreach ($c['intro'] as $p) { $html .= studioP($p, $phrases); $parts[] = $p; }
    foreach ($c['highlights'] ?? [] as $h) { $html .= '<p style="padding:16px;background:#f1f6f1;border-left:4px solid #0F481E">' . studioEsc($h['label']) . ': <strong>' . studioEsc($h['value']) . '</strong></p>'; $parts[] = $h['label'] . ': ' . $h['value']; }
    foreach ($c['images'] ?? [] as $i) { $html .= studioImage($i); $parts[] = $i['alt'] . ': ' . $i['url']; }
    $html .= '</td></tr>';
    if (!empty($c['books'])) $html .= '<tr><td class="pad" style="padding:0 32px 14px"><h2 style="color:#0F481E">The book choices</h2></td></tr>';
    foreach ($c['books'] ?? [] as $b) {
        $url = studioEsc($b['url']);
        $html .= '<tr><td class="pad" style="padding:0 32px 24px"><table role="presentation" width="100%"><tr><td class="book-cover" valign="top" width="148" style="padding:8px 20px 22px 0"><a href="' . $url . '"><img src="' . studioEsc($b['cover']['url']) . '" alt="' . studioEsc($b['cover']['alt']) . '" width="128" style="width:128px;max-width:100%;height:auto"></a></td><td class="book-copy" valign="top"><h3 style="color:#0F481E;font-size:20px">' . studioEsc($b['title']) . '</h3><p>' . studioEsc($b['author']) . '</p>' . studioP($b['blurb'], $phrases) . '<a style="color:#0F481E" href="' . $url . '">Read a little more about the book →</a></td></tr></table></td></tr>';
        array_push($parts, $b['title'], $b['author'], $b['blurb'], 'Read a little more about the book: ' . $b['url']);
    }
    foreach ($c['sections'] as $s) {
        $html .= '<tr><td class="pad" style="padding:0 32px 26px"><div style="border-top:1px solid #dde6dd;padding-top:22px;' . (($s['treatment'] ?? '') === 'opportunity' ? 'background:#f1f6f1;padding:22px;border-left:4px solid #0F481E;' : '') . '"><h2 style="margin:0 0 10px;color:#0F481E;font-size:21px">' . studioEsc($s['heading']) . '</h2>';
        $parts[] = $s['heading'];
        foreach ($s['paragraphs'] as $p) { $html .= studioP($p, $phrases); $parts[] = $p; }
        if (!empty($s['bullets'])) { $html .= '<ul style="font-size:16px;line-height:1.65">'; foreach ($s['bullets'] as $b) { $html .= '<li>' . studioInline($b, $phrases) . '</li>'; $parts[] = '• ' . $b; } $html .= '</ul>'; }
        if (!empty($s['image'])) { $html .= studioImage($s['image']); $parts[] = $s['image']['alt'] . ': ' . $s['image']['url']; }
        foreach ($s['textLinks'] ?? [] as $l) { $html .= '<p><a style="color:#0F481E" href="' . studioEsc($l['url']) . '">' . studioEsc($l['label']) . '</a></p>'; $parts[] = $l['label'] . ': ' . $l['url']; }
        if (!empty($s['link'])) { $html .= studioButton($s['link']); $parts[] = $s['link']['label'] . ': ' . $s['link']['url']; }
        $html .= '</div></td></tr>';
    }
    $html .= '<tr><td class="pad" style="padding:0 32px 28px">';
    if (!empty($c['deadline'])) { $d = ($c['deadlineLabel'] ?? 'Apply by') . ' ' . date('F j, Y', strtotime($c['deadline'] . 'T12:00:00+00:00')) . '.'; $html .= '<p><strong>' . studioEsc($d) . '</strong></p>'; $parts[] = $d; }
    if (!empty($c['cta'])) { if (!empty($c['cta']['url'])) $html .= studioButton($c['cta']); else $html .= '<p>Application link pending.</p>'; $parts[] = $c['cta']['label'] . ': ' . ($c['cta']['url'] ?: '[Application link pending]'); }
    $html .= '</td></tr><tr><td class="pad" style="padding:22px 32px;border-top:1px solid #dde6dd;color:#526052;font-size:12px;line-height:1.65"><p>' . studioEsc($c['footer']) . '</p><p>Copyright © *|CURRENT_YEAR|* *|LIST:COMPANY|*. All rights reserved.<br>Our mailing address is:<br>*|LIST:ADDRESS|*</p><p><a href="*|UPDATE_PROFILE|*">Update your preferences</a> or <a href="*|UNSUB|*">unsubscribe</a>.</p>';
    array_push($parts, $c['footer'], 'Copyright © *|CURRENT_YEAR|* *|LIST:COMPANY|*. All rights reserved.', 'Mailing address: *|LIST:ADDRESS|*', 'Update preferences: *|UPDATE_PROFILE|*', 'Unsubscribe: *|UNSUB|*', 'View in browser: *|ARCHIVE|*');
    if (($c['showReferralBadge'] ?? true) !== false) { $html .= '*|REWARDS|*'; $parts[] = '*|REWARDS|*'; }
    return ['html' => $html . '</td></tr></table></td></tr></table></body></html>', 'plain_text' => implode("\n\n", $parts)];
}
