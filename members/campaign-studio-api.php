<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/exec-db.php';
require_once __DIR__ . '/studio-core.php';
sendPrivateHeaders();
header('Content-Type: application/json; charset=utf-8');
function studioJSON(array $value, int $code = 200): void { http_response_code($code); echo json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; }
if (!isLoggedIn() || mustChangePassword()) studioJSON(['error'=>'Sign in to the BVTU portal again.'],401);
$member=getMember();
if (!execIsAdmin($member['email'])) studioJSON(['error'=>'Administrator access required.'],403);
startSession();
if (!hash_equals(csrfToken(), (string)($_SERVER['HTTP_X_EDITOR_TOKEN'] ?? ''))) studioJSON(['error'=>'Reload Studio to reconnect.'],403);
$locked=false; $db=null;
try {
    $db=getDB(); studioTables($db);
    $action=reqStr('action');
    if ($_SERVER['REQUEST_METHOD']==='GET' && $action==='campaigns') {
        $list=[]; foreach ($db->query('SELECT campaign_key,payload FROM campaign_studio ORDER BY updated_at DESC') as $r) { $c=json_decode($r['payload'],true); $list[]=['name'=>$r['campaign_key'] . '.json','title'=>$c['title']]; }
        studioJSON($list);
    }
    $key=preg_replace('/\.json$/','',reqStr('name'));
    if ($_SERVER['REQUEST_METHOD']==='GET' && $action==='campaign') { $r=studioRow($db,$key); studioJSON(['campaign'=>json_decode($r['payload'],true),'revision'=>$r['revision']]); }
    if ($_SERVER['REQUEST_METHOD']!=='POST') studioJSON(['error'=>'Not found.'],404);
    if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0)>1048576) throw new RuntimeException('Campaign is too large.');
    $raw=file_get_contents('php://input',false,null,0,1048577); if (strlen($raw)>1048576) throw new RuntimeException('Campaign is too large.');
    $b=json_decode($raw,true); if (!is_array($b)) throw new RuntimeException('Invalid request.');
    if ($action==='preview') { studioValidate($b['campaign'] ?? []); studioJSON(studioRender($b['campaign'],'../bvtu-logo.png')); }
    $q=$db->query("SELECT GET_LOCK('bvtu_campaign_studio',0)"); if ((int)$q->fetchColumn()!==1) throw new RuntimeException('Another save is in progress. Try again shortly.'); $locked=true;
    if ($action==='import') {
        $c=$b['campaign'] ?? []; studioValidate($c); $key=$c['key'];
        foreach (['audienceId','fromName','replyTo'] as $f) if (!is_string($c[$f] ?? null) || trim($c[$f]) === '') throw new RuntimeException('Import needs ' . $f . '. Resolve delivery settings with the campaign builder first.');
        $q=$db->prepare('SELECT campaign_key FROM campaign_studio WHERE campaign_key=?');$q->execute([$key]);
        if ($q->fetch()) throw new RuntimeException('That campaign already exists. Open it to edit, or import a campaign with a new key.');
        $payload=json_encode($c,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES); $revision=hash('sha256',$payload);
        $q=$db->prepare('INSERT INTO campaign_studio (campaign_key,payload,revision,updated_by) VALUES (?,?,?,?)');$q->execute([$key,$payload,$revision,$member['email']]);
        $db->query("SELECT RELEASE_LOCK('bvtu_campaign_studio')");$locked=false; studioJSON(['name'=>$key . '.json']);
    }
    $key=preg_replace('/\.json$/','',$b['name'] ?? ''); $row=studioRow($db,$key); $c=json_decode($row['payload'],true);
    if ($action==='save') {
        if (!hash_equals($row['revision'],(string)($b['revision'] ?? ''))) throw new RuntimeException('This campaign changed since opening. Reopen it before saving; your edits are still on screen.');
        studioValidate($b['campaign'] ?? []); if ($b['campaign']['key']!==$key) throw new RuntimeException('Campaign identity cannot change.');
        // Copy editing cannot silently retarget an audience or sender.
        foreach (['audienceId','fromName','replyTo','template','showReferralBadge'] as $f) if (($b['campaign'][$f] ?? null)!==($c[$f] ?? null)) throw new RuntimeException('Keep the saved campaign delivery settings.');
        $payload=json_encode($b['campaign'],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES); $revision=hash('sha256',$payload);
        $db->beginTransaction();
        $q=$db->prepare('INSERT INTO campaign_studio_history (campaign_key,payload,updated_by) VALUES (?,?,?)');$q->execute([$key,$row['payload'],$member['email']]);
        $q=$db->prepare('UPDATE campaign_studio SET payload=?,revision=?,updated_by=? WHERE campaign_key=?');$q->execute([$payload,$revision,$member['email'],$key]);$db->commit();
        $db->query("SELECT RELEASE_LOCK('bvtu_campaign_studio')");$locked=false;studioJSON(['revision'=>$revision]);
    }
    if ($action==='review') {
        $id=studioFind($c,$row); $snap=$id ? studioSnapshot($id) : null;
        $_SESSION['studio_review']=['key'=>$key,'id'=>$id,'hash'=>$snap['hash'] ?? 'new','revision'=>$row['revision'],'ticket'=>bin2hex(random_bytes(24)),'expires'=>time()+600];
        $db->query("SELECT RELEASE_LOCK('bvtu_campaign_studio')");$locked=false;
        studioJSON(['ticket'=>$_SESSION['studio_review']['ticket'],'existing'=>(bool)$id,'title'=>$snap['remote']['settings']['title'] ?? $c['title']]);
    }
    if ($action==='publish') {
        if (siteIsTest()) throw new RuntimeException('Mailchimp writes are disabled on staging. Save and preview your copy here.');
        $review=$_SESSION['studio_review'] ?? []; unset($_SESSION['studio_review']);
        if (($review['key'] ?? '')!==$key || ($review['ticket'] ?? '')!==($b['ticket'] ?? null) || ($review['revision'] ?? '')!==$row['revision'] || ($review['expires'] ?? 0)<time() || $row['revision']!==($b['revision'] ?? '')) throw new RuntimeException('Review the current saved campaign before publishing.');
        studioValidate($c,true);
        if (($c['showReferralBadge'] ?? true)===false) { $plan=studioRequest('GET','/?fields=pricing_plan_type'); if (!in_array($plan['pricing_plan_type'] ?? '',['monthly','pay_as_you_go'],true)) throw new RuntimeException('Removing referral branding requires a verified paid plan.'); }
        require __DIR__ . '/studio-seeds.php';
        foreach (studioImages($c,$studioHostedLogo) as $imageURL) studioVerifyImage($imageURL);
        $rendered=studioRender($c,$studioHostedLogo);
        $id=studioFind($c,$row);
        $snap=$id ? studioSnapshot($id) : null;
        if ($id!==$review['id'] || ($snap['hash'] ?? 'new')!==$review['hash']) throw new RuntimeException('The Mailchimp draft changed after review. No campaign content was overwritten. Review again.');
        $settings=['title'=>$c['title'] . ' [bvtu:' . substr(hash('sha256',$key),0,16) . ']','subject_line'=>$c['subject'],'preview_text'=>$c['preview'],'from_name'=>$c['fromName'],'reply_to'=>$c['replyTo'],'auto_footer'=>false];
        if ($id) {
            if (($snap['remote']['recipients']['list_id'] ?? '')!==$c['audienceId']) throw new RuntimeException('Audience differs from the existing draft. Resolve this in the campaign builder.');
            // Durable backup before any draft mutation, retained even on uncertain writes.
            $q=$db->prepare('INSERT INTO campaign_studio_history (campaign_key,payload,updated_by) VALUES (?,?,?)'); $q->execute([$key,json_encode(['remote_backup'=>$snap]),$member['email']]);
            studioDraft(studioRequest('GET','/campaigns/' . $id));
            studioRequest('PATCH','/campaigns/' . $id,['settings'=>$settings]);
        } else {
            $q=$db->prepare('UPDATE campaign_studio SET pending=1 WHERE campaign_key=?');$q->execute([$key]);
            try { $remote=studioRequest('POST','/campaigns',['type'=>'regular','recipients'=>['list_id'=>$c['audienceId']],'settings'=>$settings]); }
            catch (RuntimeException $e) { if (preg_match('/HTTP 4[0-9]{2}/',$e->getMessage())) { $q=$db->prepare('UPDATE campaign_studio SET pending=0 WHERE campaign_key=?'); $q->execute([$key]); } throw $e; }
            studioDraft($remote); $id=$remote['id'];
        }
        $q=$db->prepare('UPDATE campaign_studio SET remote_id=?,pending=0 WHERE campaign_key=?');$q->execute([$id,$key]);
        studioDraft(studioRequest('GET','/campaigns/' . $id));
        studioRequest('PUT','/campaigns/' . $id . '/content',$rendered);
        $final=studioSnapshot($id);$r=$final['remote'];
        $verified=str_replace('&amp;','&',$final['content']['html'] ?? '')===str_replace('&amp;','&',$rendered['html']) && ($final['content']['plain_text'] ?? '')===$rendered['plain_text'];
        foreach (['subject_line','preview_text','from_name','reply_to'] as $f) $verified=$verified && ($r['settings'][$f] ?? '')===$settings[$f];
        $verified=$verified && ($r['recipients']['list_id'] ?? '')===$c['audienceId'];
        $checklist=studioRequest('GET','/campaigns/' . $id . '/send-checklist');
        if (empty($r['web_id']) || !is_numeric($r['web_id'])) throw new RuntimeException('Draft saved but Mailchimp returned no web ID. Review the draft in Mailchimp.');
        preg_match('/-(us\d+)$/D',MC_API_KEY,$m);
        $db->query("SELECT RELEASE_LOCK('bvtu_campaign_studio')");$locked=false;
        studioJSON(['verified'=>$verified,'warning'=>$verified ? '' : 'Draft saved but read-back did not match. Review it in Mailchimp.','url'=>'https://' . $m[1] . '.admin.mailchimp.com/campaigns/show/?id=' . (int)$r['web_id'],'checklist'=>$checklist]);
    }
    throw new RuntimeException('Unknown action.');
} catch (Throwable $e) {
    if ($db && $db->inTransaction()) $db->rollBack();
    if ($locked) $db->query("SELECT RELEASE_LOCK('bvtu_campaign_studio')");
    // DB errors and infrastructure paths stay in the server log.
    if ($e instanceof PDOException || !($e instanceof RuntimeException)) { error_log('Campaign Studio: ' . $e->getMessage()); studioJSON(['error'=>'Studio could not complete that request. Your saved copy is retained.'],500); }
    studioJSON(['error'=>$e->getMessage()],400);
}
