<?php
require_once __DIR__ . '/studio-render.php';
function studioURL($url, bool $reply = false): bool {
    if (!is_string($url)) return false;
    if ($reply && preg_match('/^mailto:([^?]+)(?:\?(.*))?$/D', $url, $m)) {
        if (!filter_var(rawurldecode($m[1]), FILTER_VALIDATE_EMAIL)) return false;
        parse_str($m[2] ?? '', $q);
        foreach ($q as $k => $v) if (!in_array($k, ['subject', 'body'], true) || !is_string($v)) return false;
        return strpos($q['subject'] ?? '', "\n") === false && strpos($q['subject'] ?? '', "\r") === false;
    }
    $p = parse_url($url);
    return $p && ($p['scheme'] ?? '') === 'https' && !empty($p['host']) && empty($p['user']) && empty($p['pass']) && !preg_match('/(^|\.)(localhost|example\.(com|org|net)|invalid|test)$|^127\.|^\[?::1\]?$/i', $p['host']);
}
function studioValidate(array $c, bool $ready = false): void {
    foreach (['key','title','subject','preview','headline','footer'] as $k) if (!isset($c[$k]) || !is_string($c[$k]) || trim($c[$k]) === '') throw new RuntimeException($k . ' is required.');
    if (!preg_match('/^[a-z0-9][a-z0-9-]{0,79}$/D', $c['key'])) throw new RuntimeException('Invalid campaign key.');
    if (!in_array($c['template'] ?? '', ['announcement','member-update'], true)) throw new RuntimeException('Choose a supported template.');
    foreach (['intro','sections'] as $k) if (!isset($c[$k]) || !is_array($c[$k]) || array_values($c[$k]) !== $c[$k]) throw new RuntimeException($k . ' must be a list.');
    $textList = function ($list) { if (!is_array($list) || array_values($list) !== $list) throw new RuntimeException('Expected a list of text.'); foreach ($list as $s) if (!is_string($s) || trim($s) === '') throw new RuntimeException('Paragraphs and bullets must contain text.'); };
    $image = function ($i) { if (!is_array($i) || !studioURL($i['url'] ?? null) || !is_string($i['alt'] ?? null) || trim($i['alt']) === '') throw new RuntimeException('Images need a hosted URL and description.'); if (isset($i['width']) && (!is_int($i['width']) || $i['width'] < 1 || $i['width'] > 536)) throw new RuntimeException('Invalid image width.'); };
    $link = function ($l, $reply = false) { if (!is_array($l) || !is_string($l['label'] ?? null) || trim($l['label']) === '' || !studioURL($l['url'] ?? null, $reply)) throw new RuntimeException('Links need wording and a valid destination.'); };
    $textList($c['intro']);
    foreach (['books','highlights','images','boldPhrases'] as $k) if (isset($c[$k]) && (!is_array($c[$k]) || array_values($c[$k]) !== $c[$k])) throw new RuntimeException($k . ' must be a list.');
    foreach ($c['sections'] as $s) {
        if (!is_array($s) || !is_string($s['heading'] ?? null) || trim($s['heading']) === '') throw new RuntimeException('Each section needs a heading.');
        $textList($s['paragraphs'] ?? null); if (isset($s['bullets'])) $textList($s['bullets']);
        if (isset($s['image'])) $image($s['image']); if (isset($s['link'])) $link($s['link']);
        if (isset($s['textLinks']) && (!is_array($s['textLinks']) || array_values($s['textLinks']) !== $s['textLinks'])) throw new RuntimeException('Invalid text links.');
        foreach ($s['textLinks'] ?? [] as $l) $link($l, true);
    }
    if (isset($c['hero'])) $image($c['hero']); foreach ($c['images'] ?? [] as $i) $image($i);
    foreach ($c['books'] ?? [] as $b) { foreach (['title','author','blurb'] as $k) if (!is_string($b[$k] ?? null) || trim($b[$k]) === '') throw new RuntimeException('Book copy is incomplete.'); $image($b['cover'] ?? null); if (!studioURL($b['url'] ?? null)) throw new RuntimeException('Invalid book link.'); }
    foreach ($c['highlights'] ?? [] as $h) if (!is_string($h['label'] ?? null) || !is_string($h['value'] ?? null)) throw new RuntimeException('Invalid highlight.');
    if (isset($c['deadline']) && (!is_string($c['deadline']) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $c['deadline']) || date('Y-m-d', strtotime($c['deadline'])) !== $c['deadline'])) throw new RuntimeException('Invalid deadline.');
    if (isset($c['deadlineLabel']) && !is_string($c['deadlineLabel'])) throw new RuntimeException('Invalid deadline label.');
    if (isset($c['cta'])) {
        if (!is_array($c['cta']) || !is_string($c['cta']['label'] ?? null)) throw new RuntimeException('Invalid main button.');
        if (!in_array($c['cta']['type'] ?? 'link', ['link','reply'], true)) throw new RuntimeException('Invalid button type.');
        if ($ready || !empty($c['cta']['url'])) $link($c['cta'], ($c['cta']['type'] ?? '') === 'reply');
        if (($c['cta']['type'] ?? '') === 'reply' && !empty($c['cta']['url']) && strcasecmp(rawurldecode(explode('?', substr($c['cta']['url'],7))[0]), $c['replyTo'] ?? '') !== 0) throw new RuntimeException('Reply button must use the reply-to address.');
    } elseif ($c['template'] === 'announcement') throw new RuntimeException('Announcements require a main button.');
    if (isset($c['showReferralBadge']) && !is_bool($c['showReferralBadge'])) throw new RuntimeException('Invalid referral setting.');
    if ($ready) foreach (['audienceId','fromName','replyTo'] as $k) if (!is_string($c[$k] ?? null) || trim($c[$k]) === '') throw new RuntimeException('Campaign needs ' . $k . ' before saving to Mailchimp.');
    if (!empty($c['replyTo']) && !filter_var($c['replyTo'], FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Invalid reply-to address.');
    foreach ($c['boldPhrases'] ?? [] as $p) if (!is_string($p) || $p === '') throw new RuntimeException('Invalid bold phrase.');
    $walk = function ($v) use (&$walk) { if (is_array($v)) { foreach ($v as $x) $walk($x); } elseif (is_string($v) && preg_match('/\*\||\{\{.*?\}\}|\$\{|\b(TODO|TBD|CHANGEME|PLACEHOLDER)\b/i', $v)) throw new RuntimeException('Remove unresolved placeholders or unsupported merge tags.'); };
    if(isset($c['editorNotes'])) {
        if(!is_array($c['editorNotes']) || array_values($c['editorNotes'])!==$c['editorNotes'] || count($c['editorNotes'])>20)throw new RuntimeException('Invalid editor questions.');
        foreach($c['editorNotes'] as $note)if(!is_string($note) || trim($note)==='' || strlen($note)>2000)throw new RuntimeException('Invalid editor question.');
    }
    $check = $c;
    unset($check['editorNotes']);
    $url = $check['cta']['url'] ?? '';
    if (is_string($url) && preg_match('~^https://us\d+\.list-manage\.com/survey\?~', $url)) { parse_str(parse_url($url, PHP_URL_QUERY), $q); if (($q['e'] ?? '') === '*|UNIQID|*' && preg_match('/^[a-f0-9]+$/D',$q['u'] ?? '') && preg_match('/^[a-f0-9]+$/D',$q['id'] ?? '')) $check['cta']['url'] = str_replace('*|UNIQID|*','',$url); }
    $walk($check);
}
function studioTables(PDO $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS campaign_studio (campaign_key VARCHAR(80) PRIMARY KEY, payload LONGTEXT NOT NULL, revision CHAR(64) NOT NULL, remote_id VARCHAR(80) NULL, pending TINYINT NOT NULL DEFAULT 0, updated_by VARCHAR(200) NOT NULL, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS campaign_studio_history (id BIGINT AUTO_INCREMENT PRIMARY KEY, campaign_key VARCHAR(80) NOT NULL, payload LONGTEXT NOT NULL, updated_by VARCHAR(200) NOT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, INDEX idx_key (campaign_key)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}
function studioRow(PDO $db, string $key): array { $q=$db->prepare('SELECT * FROM campaign_studio WHERE campaign_key=?'); $q->execute([$key]); $r=$q->fetch(); if (!$r) throw new RuntimeException('Campaign not found.'); return $r; }
function studioRequest(string $method, string $path, ?array $body = null): array {
    // Only draft operations, required reads, and explicit Studio image hosting; no sending or contact writes.
    $allowed = $method === 'GET' && preg_match('~^/(?:\?fields=pricing_plan_type|campaigns(?:\?[a-zA-Z0-9_,.=&-]+|/[a-zA-Z0-9_-]+(?:/(?:content|send-checklist))?)?)$~D', $path);
    $allowed = $allowed || ($method === 'GET' && preg_match('~^/file-manager/files\?count=100&offset=[0-9]+$~D',$path)) || ($method === 'POST' && $path === '/file-manager/files');
    $allowed = $allowed || ($method === 'POST' && $path === '/campaigns') || ($method === 'PATCH' && preg_match('~^/campaigns/[a-zA-Z0-9_-]+$~D',$path)) || ($method === 'PUT' && preg_match('~^/campaigns/[a-zA-Z0-9_-]+/content$~D',$path));
    if (!$allowed) throw new RuntimeException('Operation blocked.');
    if (!defined('MC_API_KEY') || !preg_match('/-(us\d+)$/D', MC_API_KEY, $m)) throw new RuntimeException('Mailchimp is not configured on this server.');
    $ch=curl_init('https://' . $m[1] . '.api.mailchimp.com/3.0' . $path);
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_USERPWD=>'bvtu:' . MC_API_KEY,CURLOPT_HTTPHEADER=>['Content-Type: application/json'],CURLOPT_TIMEOUT=>30,CURLOPT_FOLLOWLOCATION=>false]);
    if ($body !== null) curl_setopt($ch,CURLOPT_POSTFIELDS,json_encode($body));
    $raw=curl_exec($ch); $code=curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
    if ($raw === false || $code === 0) throw new RuntimeException('No Mailchimp response. A write may have succeeded; review the draft before retrying.');
    if ($code < 200 || $code >= 300) throw new RuntimeException('Mailchimp request failed (HTTP ' . $code . '). Review the draft before retrying.');
    $value=json_decode($raw,true); if (!is_array($value)) throw new RuntimeException('Invalid Mailchimp response.'); return $value;
}
function studioDraft(array $r): void { if (($r['status'] ?? '') !== 'save' || ($r['type'] ?? '') !== 'regular' || !preg_match('/^[a-zA-Z0-9_-]+$/D',$r['id'] ?? '')) throw new RuntimeException('Only regular unsent drafts can be edited.'); }
function studioSnapshot(string $id): array { $r=studioRequest('GET','/campaigns/' . $id); studioDraft($r); $content=studioRequest('GET','/campaigns/' . $id . '/content'); return ['remote'=>$r,'content'=>$content,'hash'=>hash('sha256',json_encode([$r['settings'],$r['recipients'],$content['html'] ?? '',$content['plain_text'] ?? '']))]; }
function studioFind(array $c, array $row): ?string {
    if (!empty($row['remote_id'])) return $row['remote_id'];
    $marker='[bvtu:' . substr(hash('sha256',$c['key']),0,16) . ']'; $matches=[];
    for ($offset=0;;$offset+=100) { $page=studioRequest('GET','/campaigns?count=100&offset=' . $offset . '&fields=campaigns.id,campaigns.settings.title,total_items'); foreach ($page['campaigns'] ?? [] as $r) if (substr($r['settings']['title'] ?? '',-strlen($marker)) === $marker) $matches[]=$r['id']; if ($offset+100 >= ($page['total_items'] ?? 0)) break; }
    if (count($matches)>1) throw new RuntimeException('Multiple drafts match this campaign. Resolve duplicates in Mailchimp.');
    if (!$matches && $row['pending']) throw new RuntimeException('Previous draft creation is uncertain. Check Mailchimp before attempting recovery.');
    return $matches[0] ?? null;
}
function studioVerifyImage(string $url): void {
    $host=parse_url($url,PHP_URL_HOST);
    if (!studioURL($url) || !is_string($host) || !preg_match('/(^|\.)mcusercontent\.com$/i',$host)) throw new RuntimeException('Publish images must be hosted in Mailchimp File Manager. Upload the image with the campaign builder first.');
    $bytes=''; $ch=curl_init($url);
    curl_setopt_array($ch,[CURLOPT_FOLLOWLOCATION=>false,CURLOPT_TIMEOUT=>15,CURLOPT_RANGE=>'0-31',CURLOPT_WRITEFUNCTION=>function ($ch,$chunk) use (&$bytes) { $bytes.=substr($chunk,0,max(0,32-strlen($bytes))); return strlen($bytes)>=32 ? 0 : strlen($chunk); }]);
    curl_exec($ch);$code=curl_getinfo($ch,CURLINFO_HTTP_CODE);$type=curl_getinfo($ch,CURLINFO_CONTENT_TYPE);curl_close($ch);
    $signature=substr($bytes,0,8)==="\x89PNG\r\n\x1a\n" || substr($bytes,0,3)==="\xff\xd8\xff" || preg_match('/^GIF8[79]a/',$bytes) || (substr($bytes,0,4)==='RIFF' && substr($bytes,8,4)==='WEBP');
    if (!in_array($code,[200,206],true) || !preg_match('~^image/(png|jpeg|gif|webp)(;|$)~i',(string)$type) || !$signature) throw new RuntimeException('A hosted image could not be verified. Your saved copy is retained.');
}
function studioImages(array $c, string $logo): array {
    $urls=[$logo]; foreach ($c['images'] ?? [] as $i) $urls[]=$i['url']; if (isset($c['hero'])) $urls[]=$c['hero']['url'];
    foreach ($c['sections'] as $s) if (isset($s['image'])) $urls[]=$s['image']['url'];
    foreach ($c['books'] ?? [] as $b) $urls[]=$b['cover']['url']; return array_unique($urls);
}
