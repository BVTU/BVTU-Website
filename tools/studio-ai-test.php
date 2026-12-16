<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('DB_PASS','test-database-secret-only');define('SESSION_SECRET','test-session-secret-only');
require_once __DIR__ . '/../members/studio-openai.php';
require __DIR__ . '/../members/studio-seeds.php';
function aiCheck($ok,$label){if(!$ok)throw new RuntimeException($label);}
function aiReject(callable $fn,$label){try{$fn();}catch(Throwable $e){return;}throw new RuntimeException($label);}
$key='sk-test-private-fixture';$encrypted=studioEncrypt($key);aiCheck(strpos($encrypted,$key)===false,'Secret in ciphertext');aiCheck(studioDecrypt($encrypted)===$key,'Key round trip');$bytes=base64_decode($encrypted);$bytes[30]=chr(ord($bytes[30])^1);aiReject(function()use($bytes){studioDecrypt(base64_encode($bytes));},'Tampered key accepted');
$profile=['audienceId'=>'aud1','fromName'=>'BVTU','replyTo'=>'office@bvtu.ca'];aiCheck(studioAIBase($profile,'member-update')['showReferralBadge']===true,'Free profile lost badge');$profile['showReferralBadge']=false;aiCheck(studioAIBase($profile,'announcement')['showReferralBadge']===false,'Paid profile setting changed');
$schema=studioAISchema();aiCheck(!isset($schema['properties']['audienceId'])&&!isset($schema['properties']['key']),'AI can set identity');
$base=$studioSeed['campaigns'][0];
$withNotes=$base;$withNotes['editorNotes']=['What date replaces TBD?'];studioValidate($withNotes);$withNotes['editorNotes']=['bad'=>['not text']];aiReject(function()use($withNotes){studioValidate($withNotes);},'Invalid metadata accepted');

$copy=[];foreach(['title','subject','preview','headline','intro','boldPhrases','highlights','cta','deadline','deadlineLabel','footer']as$f)$copy[$f]=$base[$f] ?? (in_array($f,['boldPhrases','highlights'],true)?[]:null);
$copy['sections']=[];foreach($base['sections']as$i=>$s)$copy['sections'][]=['sourceIndex'=>$i,'heading'=>$s['heading'],'paragraphs'=>$s['paragraphs'],'bullets'=>$s['bullets'] ?? [],'links'=>$s['textLinks'] ?? [],'button'=>$s['link'] ?? null];
$copy['books']=[];foreach($base['books'] ?? []as$b){$item=[];foreach(['title','author','blurb','url']as$f)$item[$f]=$b[$f];$copy['books'][]=$item;}
$copy['key']='hostile-key';$copy['audienceId']='hostile-audience';$copy['replyTo']='other@bvtu.ca';$copy['headline']='An AI revision';
$merged=studioAIMerge($base,$copy);aiCheck($merged['key']===$base['key']&&$merged['audienceId']===$base['audienceId']&&$merged['replyTo']===$base['replyTo'],'Delivery changed');aiCheck($merged['headline']==='An AI revision','Copy not revised');aiCheck(($merged['books'][0]['cover'] ?? null)===($base['books'][0]['cover'] ?? null),'Cover lost');
$base['sections']=[['heading'=>'First','paragraphs'=>['One'],'image'=>['url'=>'https://mcusercontent.com/first.png','alt'=>'First']],['heading'=>'Second','paragraphs'=>['Two'],'image'=>['url'=>'https://mcusercontent.com/second.png','alt'=>'Second']]];
$copy['sections']=[['sourceIndex'=>1,'heading'=>'Second','paragraphs'=>['Two'],'bullets'=>[],'links'=>[]],['sourceIndex'=>0,'heading'=>'First','paragraphs'=>['One'],'bullets'=>[],'links'=>[]]];
$merged=studioAIMerge($base,$copy);aiCheck($merged['sections'][0]['image']['alt']==='Second','Reorder attached wrong image');
$base['sections'][1]['link']=['label'=>'Original button','url'=>'https://bvtu.ca/details'];
$copy['sections'][0]['button']=['label'=>'Read the details','url'=>'https://bvtu.ca/details'];
$copy['sections'][0]['links']=[['label'=>'Read the details','url'=>'https://bvtu.ca/details'],['label'=>'Other resource','url'=>'https://bvtu.ca/resource']];
$dedup=studioAIMerge($base,$copy);$rendered=studioRender($dedup,$studioHostedLogo);aiCheck(substr_count($rendered['html'],'href="https://bvtu.ca/details"')===1,'Duplicate section button after AI revision');aiCheck($dedup['sections'][0]['link']['label']==='Read the details','Button wording did not update');aiCheck(count($dedup['sections'][0]['textLinks'])===1,'Ordinary resource link lost');
$copy['sections'][0]['button']=['label'=>'New registration','url'=>'https://bvtu.ca/new-registration'];$copy['sections'][0]['links']=[];
$replacement=studioAIMerge($base,$copy);$replacedHTML=studioRender($replacement,$studioHostedLogo)['html'];aiCheck(strpos($replacedHTML,'https://bvtu.ca/details')===false,'Obsolete button survived URL replacement');aiCheck(substr_count($replacedHTML,'href="https://bvtu.ca/new-registration"')===1,'Replacement button missing');
$copy['sections'][0]['button']=null;$removed=studioAIMerge($base,$copy);aiCheck(!isset($removed['sections'][0]['link']),'Removed button restored');
$copy['sections'][0]['sourceIndex']=99;aiReject(function()use($base,$copy){studioAIMerge($base,$copy);},'Invalid section reference accepted');
$valid=['status'=>'completed','output'=>[['type'=>'message','content'=>[['type'=>'output_text','text'=>'{"title":"Fixture"}']]]]];aiCheck(studioAIParse($valid)['title']==='Fixture','Response parse');
aiReject(function(){studioAIParse(['status'=>'incomplete']);},'Incomplete response accepted');aiReject(function(){studioAIParse(['status'=>'completed','output'=>[['content'=>[['type'=>'refusal']]]]]);},'Refusal accepted');
$content=studioAIContent('Write a short member update.','Approved notes.',[['name'=>'notes.txt','data'=>base64_encode('Reference facts.')]],$base);aiCheck(count($content)===2,'Text reference lost');
aiReject(function()use($base){studioAIContent('Write','','files',$base);},'Bad files accepted');aiReject(function()use($base){studioAIContent('Write','',[['name'=>'evil.pdf','data'=>base64_encode('not a pdf')]],$base);},'Fake PDF accepted');
aiReject(function(){studioOpenAIRequest('../files',[],'fake');},'Unapproved OpenAI operation');
echo "OpenAI Studio checks passed: encrypted storage, immutable identity, preserved/reordered assets, structured responses, and references.\n";
