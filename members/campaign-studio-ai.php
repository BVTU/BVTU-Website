<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/exec-db.php';
require_once __DIR__ . '/studio-openai.php';
sendPrivateHeaders();
header('Content-Type: application/json; charset=utf-8');
function studioAIJSON(array $v, int $code=200): void {http_response_code($code);echo json_encode($v,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);exit;}
if (!isLoggedIn() || mustChangePassword()) studioAIJSON(['error'=>'Sign in to the BVTU portal again.'],401);
$member=getMember();if (!execIsAdmin($member['email']))studioAIJSON(['error'=>'Administrator access required.'],403);
$db=null;$lock='';
try {
    $db=getDB();studioTables($db);studioOpenAITables($db);$action=reqStr('action');
    if ($_SERVER['REQUEST_METHOD']==='GET' && $action==='image') {
        $id=reqStr('id');if(!preg_match('/^[a-f0-9]{32}$/D',$id))throw new RuntimeException('Image not found.');
        $q=$db->prepare('SELECT image_data FROM campaign_studio_images WHERE id=?');$q->execute([$id]);$bytes=$q->fetchColumn();if(!$bytes)throw new RuntimeException('Image not found.');header('Content-Type: image/png');echo $bytes;exit;
    }
    if (!hash_equals(csrfToken(),(string)($_SERVER['HTTP_X_EDITOR_TOKEN'] ?? '')))studioAIJSON(['error'=>'Reload Studio to reconnect.'],403);
    if ($_SERVER['REQUEST_METHOD']==='GET' && $action==='settings') {
        $profiles=[];$seen=[];foreach($db->query('SELECT campaign_key,payload FROM campaign_studio ORDER BY updated_at DESC') as $r){$c=json_decode($r['payload'],true);$sig=json_encode([$c['audienceId'] ?? '',$c['fromName'] ?? '',$c['replyTo'] ?? '']);if(isset($seen[$sig]) || empty($c['audienceId']) || empty($c['fromName']) || empty($c['replyTo']))continue;$seen[$sig]=true;$profiles[]=['id'=>$r['campaign_key'],'label'=>$c['fromName'].' · '.$c['replyTo'],'audience'=>$c['audienceId']];}
        studioAIJSON(['configured'=>studioOpenAIKey($db)!=='','profiles'=>$profiles]);
    }
    if($_SERVER['REQUEST_METHOD']!=='POST')studioAIJSON(['error'=>'Not found.'],404);
    if((int)($_SERVER['CONTENT_LENGTH'] ?? 0)>8*1024*1024)throw new RuntimeException('Request is too large.');
    $raw=file_get_contents('php://input',false,null,0,8*1024*1024+1);if(strlen($raw)>8*1024*1024)throw new RuntimeException('Request is too large.');$b=json_decode($raw,true);if(!is_array($b))throw new RuntimeException('Invalid request.');
    if(!in_array($action,['connect','generate','revise','image-generate','image-apply'],true))throw new RuntimeException('Unknown action.');
    // Serialize billed requests per administrator, while allowing ordinary editing in other tabs.
    $actor=hash('sha256',strtolower($member['email']));$lock='studio_ai_'.substr($actor,0,32);$q=$db->prepare('SELECT GET_LOCK(?,0)');$q->execute([$lock]);if((int)$q->fetchColumn()!==1){$lock='';throw new RuntimeException('A generation is already running for your account.');}
    $release=function()use($db,&$lock){if($lock!==''){$q=$db->prepare('SELECT RELEASE_LOCK(?)');$q->execute([$lock]);$lock='';}};
    if($action==='connect') {
        $key=trim((string)($b['key'] ?? ''));if(!preg_match('/^sk-[A-Za-z0-9_-]{16,500}$/D',$key))throw new RuntimeException('Enter an OpenAI project API key.');
        if(defined('OPENAI_API_KEY') && OPENAI_API_KEY!=='')throw new RuntimeException('OpenAI is configured in the server settings. Update that key on the server.');
        // Read-only check. Never echo keys or OpenAI response bodies.
        studioOpenAIRequest('models',[],$key);
        $secret=studioEncrypt($key);$q=$db->prepare('INSERT INTO campaign_studio_openai (id,secret,updated_by) VALUES (1,?,?) ON DUPLICATE KEY UPDATE secret=VALUES(secret),updated_by=VALUES(updated_by)');$q->execute([$secret,$member['email']]);$release();studioAIJSON(['configured'=>true]);
    }
    if($action==='image-apply') {
        if(siteIsTest())throw new RuntimeException('Mailchimp image hosting is disabled on staging.');
        $id=(string)($b['id'] ?? '');if(!preg_match('/^[a-f0-9]{32}$/D',$id))throw new RuntimeException('Image not found.');
        // One shared lock protects uncertain File Manager uploads across all admins.
        $q=$db->query("SELECT GET_LOCK('studio_image_upload',0)");if((int)$q->fetchColumn()!==1)throw new RuntimeException('Another image is being hosted. Try again shortly.');
        try {
            $q=$db->prepare('SELECT * FROM campaign_studio_images WHERE id=?');$q->execute([$id]);$img=$q->fetch();if(!$img)throw new RuntimeException('Image not found.');
            $url=$img['remote_url'];$name='bvtu-studio-'.hash('sha256',$img['image_data']).'.png';
            if(!$url){$matches=[];for($offset=0;;$offset+=100){$page=studioRequest('GET','/file-manager/files?count=100&offset='.$offset);foreach($page['files'] ?? [] as $f)if(($f['name'] ?? '')===$name)$matches[]=$f;if($offset+100>=($page['total_items'] ?? 0))break;}
                if(count($matches)>1)throw new RuntimeException('Duplicate images found in File Manager. Resolve them before applying.');
                if($matches)$url=$matches[0]['full_size_url'];
                elseif($img['pending'])throw new RuntimeException('Previous image upload is uncertain. Check Mailchimp File Manager before retrying.');
                else {$q=$db->prepare('UPDATE campaign_studio_images SET pending=1 WHERE id=?');$q->execute([$id]);try{$asset=studioRequest('POST','/file-manager/files',['name'=>$name,'file_data'=>base64_encode($img['image_data'])]);}catch(RuntimeException $e){if(preg_match('/HTTP 4[0-9]{2}/',$e->getMessage())){$q=$db->prepare('UPDATE campaign_studio_images SET pending=0 WHERE id=?');$q->execute([$id]);}throw $e;}$url=$asset['full_size_url'] ?? '';}
                if(!studioURL($url))throw new RuntimeException('Mailchimp did not return an image URL. Check File Manager before retrying.');
                $q=$db->prepare('UPDATE campaign_studio_images SET remote_url=?,pending=0 WHERE id=?');$q->execute([$url,$id]);
            }
            studioVerifyImage($url);
        }finally{$db->query("SELECT RELEASE_LOCK('studio_image_upload')");}
        $release();studioAIJSON(['url'=>$url]);
    }
    $key=studioOpenAIKey($db);if($key==='')throw new RuntimeException('Connect OpenAI using the connection page before generating.');
    $q=$db->prepare('SELECT COUNT(*) FROM campaign_studio_ai_usage WHERE actor=? AND created_at>=DATE_SUB(NOW(), INTERVAL 1 HOUR)');$q->execute([$actor]);if((int)$q->fetchColumn()>=20)throw new RuntimeException('This account has reached 20 AI requests this hour. Try again later.');
    $base=null;$content=null;
    if($action==='generate' || $action==='revise') {
        if($action==='generate'){
            $profile=studioRow($db,(string)($b['profile'] ?? ''));$p=json_decode($profile['payload'],true);
            $template=$b['template'] ?? 'announcement';if(!in_array($template,['announcement','member-update'],true))throw new RuntimeException('Choose an announcement or newsletter.');
            $base=['key'=>'studio-'.date('Y-m-d').'-'.bin2hex(random_bytes(5)),'title'=>'New BVTU campaign','subject'=>'New BVTU campaign','preview'=>'A member update from BVTU.','headline'=>'A member update from BVTU','intro'=>[],'sections'=>[],'footer'=>'You are receiving this email as a member of the Bulkley Valley Teachers’ Union.','template'=>$template,'showReferralBadge'=>false];
            foreach(['audienceId','fromName','replyTo']as$f){if(empty($p[$f]))throw new RuntimeException('Choose a complete delivery profile.');$base[$f]=$p[$f];}
        }else{
            $row=studioRow($db,preg_replace('/\.json$/','',(string)($b['name'] ?? '')));if(!hash_equals($row['revision'],(string)($b['revision'] ?? '')))throw new RuntimeException('Campaign changed since opening. Reopen it before asking AI to revise.');
            $base=$b['campaign'] ?? [];studioValidate($base);$saved=json_decode($row['payload'],true);foreach(['key','audienceId','fromName','replyTo','template','showReferralBadge']as$f)if(($base[$f] ?? null)!==($saved[$f] ?? null))throw new RuntimeException('Keep the saved campaign identity and delivery settings.');
        }
        $content=studioAIContent((string)($b['brief'] ?? ''),(string)($b['sources'] ?? ''),$b['files'] ?? [],$base);
    }elseif($action==='image-generate'){
        $prompt=trim((string)($b['prompt'] ?? ''));if($prompt==='' || strlen($prompt)>8000)throw new RuntimeException('Describe the image in up to 8,000 characters.');
        $q=$db->prepare("SELECT COUNT(*) FROM campaign_studio_ai_usage WHERE actor=? AND operation='image-generate' AND created_at>=DATE_SUB(NOW(), INTERVAL 1 HOUR)");$q->execute([$actor]);if((int)$q->fetchColumn()>=5)throw new RuntimeException('This account has reached five image requests this hour.');
    }
    $q=$db->prepare('INSERT INTO campaign_studio_ai_usage (actor,operation) VALUES (?,?)');$q->execute([$actor,$action]);$usageId=$db->lastInsertId();
    session_write_close();@set_time_limit(240);
    if($action==='image-generate') {
        $model=defined('STUDIO_OPENAI_IMAGE_MODEL')?STUDIO_OPENAI_IMAGE_MODEL:'gpt-image-2.5-sunburst';
        $imageBody=['model'=>$model,'prompt'=>'For a BVTU member email. Preserve supplied subjects when editing. Do not modify or invent the BVTU logo. Do not depict invented members as documentary photographs. '.$prompt,'size'=>'1536x1024','quality'=>'medium','output_format'=>'png','safety_identifier'=>$actor];$temp=null;
        try{if(!empty($b['reference'])){$bytes=base64_decode($b['reference']['data'] ?? '',true);$info=$bytes===false?false:@getimagesizefromstring($bytes);if(!$info || strlen($bytes)>4*1024*1024 || !in_array($info['mime'],['image/png','image/jpeg'],true) || $info[0]*$info[1]>20000000)throw new RuntimeException('Reference image must be a PNG or JPEG up to 4 MB and 20 megapixels.');$temp=tempnam(sys_get_temp_dir(),'studio-ref-');if($temp===false || file_put_contents($temp,$bytes)===false)throw new RuntimeException('Could not read the reference image.');$imageBody['image']=new CURLFile($temp,$info['mime'],'reference.'.($info['mime']==='image/png'?'png':'jpg'));$response=studioOpenAIRequest('images/edits',$imageBody,$key,true);}else$response=studioOpenAIRequest('images/generations',$imageBody,$key);}finally{if($temp!==null && is_file($temp))unlink($temp);}
        $bytes=base64_decode($response['data'][0]['b64_json'] ?? '',true);if($bytes===false || strlen($bytes)>12*1024*1024 || substr($bytes,0,8)!=="\x89PNG\r\n\x1a\n")throw new RuntimeException('OpenAI returned no usable PNG image.');
        $id=bin2hex(random_bytes(16));$q=$db->prepare('INSERT INTO campaign_studio_images (id,image_data,prompt,source_kind,created_by) VALUES (?,?,?,?,?)');$q->execute([$id,$bytes,$prompt,$temp!==null?'adapted':'generated',$member['email']]);$release();studioAIJSON(['id'=>$id,'preview'=>'campaign-studio-ai.php?action=image&id='.$id]);
    }
    $model=defined('STUDIO_OPENAI_TEXT_MODEL')?STUDIO_OPENAI_TEXT_MODEL:'gpt-6.3-astra';
    $response=studioOpenAIRequest('responses',['model'=>$model,'store'=>false,'max_output_tokens'=>6000,'reasoning'=>['effort'=>'low'],'instructions'=>studioAIInstructions(),'input'=>[['role'=>'user','content'=>$content]],'text'=>['format'=>['type'=>'json_schema','name'=>'bvtu_campaign_copy','strict'=>true,'schema'=>studioAISchema()]]],$key);
    $usage=$response['usage'] ?? [];$q=$db->prepare('UPDATE campaign_studio_ai_usage SET input_tokens=?,output_tokens=? WHERE id=?');$q->execute([(int)($usage['input_tokens'] ?? 0),(int)($usage['output_tokens'] ?? 0),$usageId]);
    $copy=studioAIParse($response);$candidate=studioAIMerge($base,$copy);$candidate['editorNotes']=$copy['notes'] ?? [];
    if($action==='generate'){$payload=json_encode($candidate,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);$revision=hash('sha256',$payload);$q=$db->prepare('INSERT INTO campaign_studio (campaign_key,payload,revision,updated_by) VALUES (?,?,?,?)');$q->execute([$candidate['key'],$payload,$revision,$member['email']]);$result=['name'=>$candidate['key'].'.json','revision'=>$revision,'campaign'=>$candidate];}
    else $result=['campaign'=>$candidate];
    $release();studioAIJSON($result);
}catch(Throwable $e){if($lock!=='' && $db){$q=$db->prepare('SELECT RELEASE_LOCK(?)');$q->execute([$lock]);}if($e instanceof PDOException || !($e instanceof RuntimeException)){error_log('Studio OpenAI: '.$e->getMessage());studioAIJSON(['error'=>'AI could not finish that request. Your existing copy is retained.'],500);}studioAIJSON(['error'=>$e->getMessage()],400);}
