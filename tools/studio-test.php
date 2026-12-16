<?php
require_once __DIR__ . '/../members/studio-core.php';
require __DIR__ . '/../members/studio-seeds.php';
function check($yes, $label) { if (!$yes) throw new RuntimeException($label); }
function rejects(callable $fn, $label) { try { $fn(); } catch (Throwable $e) { return; } throw new RuntimeException($label); }
$n=0;
foreach ($studioSeed['campaigns'] as $c) {
    studioValidate($c);
    $out=studioRender($c,$studioHostedLogo);
    foreach (['*|UNSUB|*','*|UPDATE_PROFILE|*','*|LIST:ADDRESS|*','*|LIST:COMPANY|*','*|CURRENT_YEAR|*'] as $tag) check(strpos($out['html'],$tag)!==false && strpos($out['plain_text'],$tag)!==false,'Missing footer');
    check(strpos($out['html'],studioEsc($c['headline']))!==false,'Missing headline');
    $c['headline']='<script>alert("x")</script>';
    $out=studioRender($c,$studioHostedLogo);check(strpos($out['html'],'<script>')===false,'Copy injection');
    $c['sections']=[['heading'=>'Added section','paragraphs'=>['Added paragraph']]];
    check(strpos(studioRender($c,$studioHostedLogo)['plain_text'],'Added paragraph')!==false,'Section addition');
    $n++;
}
$c=$studioSeed['campaigns'][0];
foreach ([['sections'=>[['heading'=>'X','paragraphs'=>['first'=>'wrong']]]],['sections'=>[['heading'=>'X','paragraphs'=>[],'bullets'=>['first'=>'wrong']]]],['images'=>['cover'=>['url'=>'https://bvtu.ca/x.png','alt'=>'X']]],['headline'=>'*|SECRET|*'],['intro'=>'wrong'],['sections'=>[null]],['hero'=>['url'=>'http://127.0.0.1/','alt'=>'x']],['deadline'=>'2026-02-31'],['cta'=>['label'=>'Go','url'=>'javascript:alert(1)']],['books'=>[['title'=>'A','author'=>'B','blurb'=>'C','cover'=>null,'url'=>'https://bvtu.ca']]]] as $change) rejects(function () use ($c,$change) { studioValidate(array_replace($c,$change)); },'Unsafe schema accepted');
foreach ([['POST','/campaigns/x/actions/send'],['POST','/campaigns/x/actions/schedule'],['POST','/campaigns/x/actions/test'],['PUT','/lists/x/members/y'],['GET','/campaigns/../lists']] as $op) rejects(function () use ($op) { studioRequest($op[0],$op[1]); },'Forbidden API operation');
rejects(function () { studioDraft(['id'=>'x','type'=>'regular','status'=>'sent']); },'Sent draft accepted');
rejects(function () { studioVerifyImage('https://127.0.0.1/x.png'); },'Private image fetch');
check(!studioURL('https://example.com/x'),'Example URL accepted');
check(!studioURL('mailto:a@bvtu.ca?cc=b@bvtu.ca',true),'Extra recipients accepted');
echo 'Studio checks passed for ' . $n . " campaigns, escaping, schema, draft guards, and API allowlist.\n";
