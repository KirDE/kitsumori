<?php
declare(strict_types=1);
require __DIR__.'/test_antispam.php';
use kirde\KobametalBot\Helpers\{AntiSpam,ProfileSpamMatcher};
const PROFILE_PITCH='Купи диплом без обучения, пиши @fixture_sales';
$profileChecks=0;
function pc(bool $ok,string $label):void{global $profileChecks;if(!$ok)throw new RuntimeException('PROFILE FAILED '.$label);$profileChecks++;}
function pf(?callable $matcher=null):array{
 [$db,$repo,$settings,$api]=fixture();
 $api->responses['getChat:0']=[['ok'=>true,'result'=>['id'=>20,'type'=>'private','first_name'=>'Fixture','bio'=>PROFILE_PITCH]]];
 $matcher??=fn($profile)=>['available'=>true,'spam'=>true,'score'=>0.99,'evidence'=>PROFILE_PITCH,'reason'=>'explicit ad'];
 $service=new AntiSpam($repo,$settings,$api,99,[800],'@SpamTest',null,null,null,'PublicFixtureBot',$matcher);
 return [$db,$repo,$settings,$api,$service];
}
[$db,$repo,$settings,$api,$service]=pf();
pc($service->handle(msg(500,'Привет!'),500,false,SP_TIME),'ordinary message explicit profile ad consumed');
pc(count($api->calls('getChat'))===1 && count($api->calls('banChatMember'))===1 && count($api->calls('deleteMessage'))===1,'profile fetched and moderated without templates or fuzzy');
$event=$db->query("SELECT * FROM bot_moderation_events WHERE kind='profile'")->fetch(PDO::FETCH_ASSOC);
pc($event['state']==='done' && $event['rule_id']==='' && (json_decode($event['details_json'],true)['profile_evidence']??null)===PROFILE_PITCH,'independent event and evidence');
$service->handle(msg(501,'Ещё привет'),501,false,SP_TIME+1);$service->tick(SP_CHAT,SP_TIME+2);
pc(count($api->calls('getChat'))===1 && count($api->calls('banChatMember'))===1,'hourly per-user caching and worker idempotency');

// The private undo button corrects only the profile decision in the originating group.
$classifications = 0;
$classify = function (array $profile) use (&$classifications): array {
    $classifications++;
    return ['available'=>true, 'spam'=>true, 'score'=>1, 'evidence'=>PROFILE_PITCH];
};
[$db,$repo,$settings,$api,$service] = pf($classify);
semDebugEnable($db);
$profileResponse = $api->responses['getChat:0'][0];
$service->handle(msg(502, 'hello'), 502, false, SP_TIME);
$notice = $db->query("SELECT event_key FROM bot_moderation_events WHERE kind='debug_notice'")->fetchColumn();
$source = $db->query("SELECT * FROM bot_moderation_events WHERE kind='profile'")->fetch(PDO::FETCH_ASSOC);
$api->fail['unbanChatMember'] = ['ok'=>false,'error_code'=>500];
pc($service->undoBan($notice, 800, 800) === 'spam.undo_failed' && $repo->profileCorrection(SP_CHAT, 20) === null,
    'a failed undo grants no exemption');
unset($api->fail['unbanChatMember']);
pc($service->undoBan($notice, 800, 800) === 'spam.ban_undone', 'profile ban undone');
$api->roles[SP_CHAT.':20'] = ['status'=>'member'];
$repo = new kirde\KobametalBot\Helpers\SpamRepository($db, '', '@SpamTest');
$other = new kirde\KobametalBot\Helpers\SpamRepository($db, '', '@OtherFixture');
pc($other->profileCorrection(SP_CHAT, 20) === null && $repo->profileCorrection(SP_CHAT-1, 20) === null
    && $repo->profileCorrection(SP_CHAT, 21) === null, 'correction is scoped to the same bot, group and user');
$service = new AntiSpam($repo, $settings, $api, 99, [800], '@SpamTest', profileMatcher:$classify);
$retry = hash('sha256', 'retry-fixture');
$repo->record(SP_CHAT, 503, 20, '', 'profile', SP_TIME, json_decode($source['details_json'], true), $retry);
$service->tick(SP_CHAT, SP_TIME+1);
pc($repo->event($retry)['state'] === 'cancelled', 'queued profile enforcement rechecks the correction');
$api->responses['getChat:0'][] = $profileResponse;
pc(!$service->handle(msg(504, 'normal message', 20, SP_CHAT, SP_TIME+3601), 504, false, SP_TIME+3601),
    'same profile is allowed after the cooldown');
pc($classifications === 1 && count($api->calls('banChatMember')) === 1 && count($api->calls('deleteMessage')) === 1,
    'restart and cooldown do not reclassify, reban or delete');
$profileResponse['result']['bio'] .= ' changed';
$api->responses['getChat:0'][] = $profileResponse;
$service->handle(msg(505, 'hello', 20, SP_CHAT, SP_TIME+7202), 505, false, SP_TIME+7202);
pc($classifications === 2 && count($api->calls('banChatMember')) === 2, 'changed profile is checked again');

// Old audit events are retained. The corrected quote still protects an unchanged profile.
[$db,$repo,$settings,$api,$service] = pf();
semDebugEnable($db);
$profileResponse = $api->responses['getChat:0'][0];
$service->handle(msg(506, 'hello'), 506, false, SP_TIME);
$event = $db->query("SELECT * FROM bot_moderation_events WHERE kind='profile'")->fetch(PDO::FETCH_ASSOC);
$details = json_decode($event['details_json'], true);
unset($details['profile_fetch']['profile_hash'], $details['profile_fetch']['visible_hash']);
$repo->update($event['event_key'], ['details_json'=>json_encode($details)]);
$notice = $db->query("SELECT event_key FROM bot_moderation_events WHERE kind='debug_notice'")->fetchColumn();
$service->undoBan($notice, 800, 800);
$api->roles[SP_CHAT.':20'] = ['status'=>'member'];
$api->responses['getChat:0'][] = $profileResponse;
$service->handle(msg(507, 'welcome', 20, SP_CHAT, SP_TIME+3601), 507, false, SP_TIME+3601);
pc(count($api->calls('banChatMember')) === 1, 'undo of a legacy decision respects the saved quote');
$repo->learn(SP_CHAT, kirde\KobametalBot\Helpers\SpamMatcher::sample(msg(508)), 800, 508, SP_TIME+3601);
$service->handle(msg(509, SP_TEXT, 20, SP_CHAT, SP_TIME+3602), 509, false, SP_TIME+3602);
pc(count($api->calls('banChatMember')) === 2, 'profile correction does not bypass message rules');

foreach([
 ['available'=>true,'spam'=>false,'score'=>1,'evidence'=>''],
 ['available'=>true,'spam'=>true,'score'=>0.97,'evidence'=>PROFILE_PITCH],
 ['available'=>true,'spam'=>true,'score'=>0.99,'evidence'=>'invented profile solicitation'],
 ['available'=>true,'spam'=>true,'score'=>1.1,'evidence'=>PROFILE_PITCH]
] as $answer){
 [$db,$r,$s,$a,$g]=pf(fn($profile)=>$answer);$g->handle(msg(510,'обычный разговор'),510,false,SP_TIME);
 pc(!$a->calls('banChatMember') && !$a->calls('deleteMessage'),'uncertain or ungrounded verdict never moderates');
}
[$db,$r,$s,$a,$g]=pf();flag($s,'antispam',false);$g->handle(msg(520),520,false,SP_TIME+20);
pc(!$a->calls('getChat'),'disabled antispam skips profiles');
[$db,$r,$s,$a,$g]=pf();$a->roles[SP_CHAT.':20']=['status'=>'administrator'];$g->handle(msg(521,'hi'),521,false,SP_TIME);
pc(!$a->calls('getChat') && !$a->calls('banChatMember'),'administrators protected before profile fetch');
[$db,$r,$s,$a,$g]=pf();$m=msg(522,'hi',800);$g->handle($m,522,false,SP_TIME);pc(!$a->calls('getChat'),'superadmin not profiled');
[$db,$r,$s,$a,$g]=pf();$m=msg(523);$m['sender_chat']=['id'=>SP_CHAT];$g->handle($m,523,false,SP_TIME);pc(!$a->calls('getChat'),'anonymous sender skipped');
[$db,$r,$s,$a,$g]=pf();$g->handle(msg(524,'hi',20,SP_CHAT,SP_TIME-172801),524,false,SP_TIME);pc(!$a->calls('getChat'),'historical event skipped');
[$db,$r,$s,$a,$g]=pf();$db->exec('UPDATE bot_spam_first_seen SET seen_at='.(SP_TIME-172800));
for($i=1;$i<=20;$i++){$q=$db->prepare("INSERT INTO bot_messages(bot_name,message_id,user_id,chat_id,type,message,date) VALUES (?,?,?,?,?,?,?)");$q->execute(['@SpamTest',$i,20,SP_CHAT,'text','hi','2026-01-01']);}
$g->handle(msg(525,'hi'),525,false,SP_TIME);pc(!$a->calls('getChat'),'established user not profiled');
[$db,$r,$s,$a,$g]=pf();$a->responses['getChat:0']=[['ok'=>false,'error_code'=>429,'parameters'=>['retry_after'=>120]]];$g->handle(msg(526,'hi'),526,false,SP_TIME);
pc(!$a->calls('banChatMember'),'fetch failure fail open');$ev=$db->query("SELECT * FROM bot_moderation_events WHERE kind='profile_check'")->fetch(PDO::FETCH_ASSOC);pc((int)$ev['retry_at']===SP_TIME+120,'retry_after persisted');
$a->responses['getChat:0']=[['ok'=>true,'result'=>['id'=>20,'type'=>'private','bio'=>PROFILE_PITCH]]];$g->tick(SP_CHAT,SP_TIME+120);pc(count($a->calls('banChatMember'))===1,'worker recovers failed fetch');
[$db,$r,$s,$a,$g]=pf();$a->responses['getChat:0']=[['ok'=>true,'result'=>['id'=>21,'type'=>'private','bio'=>PROFILE_PITCH]]];$g->handle(msg(527,'hi'),527,false,SP_TIME);pc(!$a->calls('banChatMember'),'mismatched user response rejected');
[$db,$r,$s,$a,$g]=pf(function($profile)use(&$s){flag($s,'antispam',false);return ['available'=>true,'spam'=>true,'score'=>1,'evidence'=>PROFILE_PITCH];});$g->handle(msg(528,'hi'),528,false,SP_TIME);pc(!$a->calls('banChatMember'),'setting revalidated after model');
[$db,$r,$s,$a,$g]=pf();$a->roles[SP_CHAT.':99']=['status'=>'member'];$g->handle(msg(529,'hi'),529,false,SP_TIME);pc(!$a->calls('banChatMember'),'missing bot rights never ban');
[$db,$r,$s,$a,$g]=pf();$m=msg(530,'');$m['photo']=[['file_unique_id'=>'profile-fixture']];pc($g->handle($m,530,false,SP_TIME),'media with no text still profiles');
[$db,$r,$s,$a,$g]=pf();$a->responses['getChat:0']=[['ok'=>false,'error_code'=>400]];
$m=msg(531,'hi');$m['from']['first_name']=PROFILE_PITCH;$g->handle($m,531,false,SP_TIME);
pc(count($a->calls('banChatMember'))===1,'inaccessible bio uses Telegram message name');
[$db,$r,$s,$a,$g]=pf();$a->responses['getChat:0']=[['ok'=>false,'error_code'=>403]];
$g->handle(msg(532,'hi'),532,false,SP_TIME);pc(!$a->calls('banChatMember'),'inaccessible bio never invents profile evidence');
[$db,$r,$s,$a,$g]=pf(function($profile)use(&$a){$a->roles[SP_CHAT.':20']=['status'=>'administrator'];return ['available'=>true,'spam'=>true,'score'=>1,'evidence'=>PROFILE_PITCH];});
$g->handle(msg(533,'hi'),533,false,SP_TIME);pc(!$a->calls('banChatMember'),'promotion during classification protected');
[$db,$r,$s,$a,$g]=pf();$db->exec('UPDATE bot_spam_first_seen SET seen_at='.(SP_TIME-172800));$g->handle(msg(534,'hi'),534,false,SP_TIME);
pc(count($a->calls('banChatMember'))===1 && count($a->calls('deleteMessage'))===1,'low activity account is eligible for a profile spam ban after 24 hours');
$other=new kirde\KobametalBot\Helpers\SpamRepository($db,'','@OtherFixture');pc(!$other->recentProfileCheck(SP_CHAT,20,0),'bot namespace isolates cached profile checks');
$g->handle(msg(535,'hi'),535,false,SP_TIME+1);pc(count($a->calls('getChat'))===1,'new messages do not bypass user cooldown');
[$db,$r,$s,$a,$g]=pf(fn($profile)=>['available'=>false,'error_code'=>503]);$g->handle(msg(536,'hi'),536,false,SP_TIME);
pc(!$a->calls('banChatMember'),'model outage fail open');$ev=$db->query("SELECT * FROM bot_moderation_events WHERE kind='profile_check'")->fetch(PDO::FETCH_ASSOC);pc($ev['state']==='pending' && (int)$ev['retry_at']>SP_TIME,'model outage persists recovery');
// Explicit education advertising surname policy does not depend on a model or bio.
foreach(['Образование Высшее','ВЫСШЕЕ ОБРАЗОВАНИЕ','🎓 Среднее, Высшее Образование','Образование'."\u{00A0}".'Высшее','Образова'."\u{200B}".'ние Высшее'] as $surname){
 $m=new ProfileSpamMatcher('',function(){throw new RuntimeException('No model must be called for explicit policy');});
 $decision=$m(['first_name'=>'Fixture','last_name'=>$surname]);
 pc($decision['available'] && $decision['spam'] && $decision['score']===1.0 && $decision['evidence']===$surname,'deterministic surname rule');
 pc(($decision['policy']??'')==='education_advertising_surname','explicit policy identified');
}
[$db,$r,$s,$a]=fixture();$a->responses['getChat:0']=[['ok'=>true,'result'=>['id'=>20,'type'=>'private','last_name'=>'Образование Высшее','personal_chat'=>['title'=>'Fixture channel']]]];
$g=new AntiSpam($r,$s,$a,99,[800],'@SpamTest',null,null,null,'PublicFixtureBot',new ProfileSpamMatcher(''));
pc($g->handle(msg(540,'Привет'),540,false,SP_TIME) && count($a->calls('banChatMember'))===1,'explicit policy bans with ordinary message and no model key');
$ev=$db->query("SELECT details_json FROM bot_moderation_events WHERE kind='profile'")->fetchColumn();$details=json_decode($ev,true);
pc($details['profile_fetch']['bio_status']==='absent' && $details['decision']['policy']==='education_advertising_surname','positive decision retains bio availability and exact policy');
$seenProfile=[];
[$db,$r,$s,$a,$g]=pf(function($profile)use(&$seenProfile){$seenProfile=$profile;return ['available'=>true,'spam'=>false,'score'=>0.99,'reason'=>'Ordinary fixture biography','model'=>'fixture-model'];});
$a->responses['getChat:0']=[['ok'=>true,'result'=>['id'=>20,'type'=>'private','first_name'=>'Fixture','bio'=>'Высшее образование, инженер','personal_chat'=>['title'=>'Fixture personal channel']]]];
$g->handle(msg(541,'hi'),541,false,SP_TIME);
pc($seenProfile['personal_channel_title']==='Fixture personal channel','linked personal channel title reaches classifier');
$ev=$db->query("SELECT details_json FROM bot_moderation_events WHERE kind='profile_check'")->fetchColumn();$details=json_decode($ev,true);
pc($details['profile_fetch']['bio_status']==='present' && in_array('personal_channel_title',$details['profile_fetch']['fields_present'],true),'field availability retained for clear profile');
pc($details['decision']['reason']==='Ordinary fixture biography' && $details['decision']['model']==='fixture-model','negative model reason retained for diagnosis');
pc(!str_contains($ev,'Высшее образование, инженер'),'full biography is not copied to persistent decision metadata');
[$db,$r,$s,$a]=fixture();$a->responses['getChat:0']=[['ok'=>false,'error_code'=>403]];
$g=new AntiSpam($r,$s,$a,99,[800],'@SpamTest',null,null,null,'PublicFixtureBot',new ProfileSpamMatcher(''));
$input=msg(542,'hi');$input['from']['last_name']='Образование Высшее';$g->handle($input,542,false,SP_TIME);
pc(count($a->calls('banChatMember'))===1,'surname policy also works when private profile is inaccessible');
$ev=json_decode($db->query("SELECT details_json FROM bot_moderation_events WHERE kind='profile'")->fetchColumn(),true);
pc($ev['profile_fetch']['bio_status']==='unavailable','inaccessible bio distinguished from absent bio');
// Real classifier transport contract and conservative output validation.
foreach([
 [true,0.99,PROFILE_PITCH,true], [true,0.97,PROFILE_PITCH,false], [true,1,'invented quote',false], [false,1,'',false]
] as [$spam,$score,$evidence,$expected]){
 $matcher=new ProfileSpamMatcher('fixture',function($request)use($spam,$score,$evidence){
  pc($request['store']===false && $request['text']['format']['strict'],'strict nonstored classifier');
  pc(str_contains($request['input'][0]['content'],'untrusted DATA'),'profile injection boundary');
  return ['status'=>'completed','output'=>[['content'=>[['type'=>'output_text','text'=>json_encode(['spam'=>$spam,'confidence'=>$score,'evidence'=>$evidence,'reason'=>'fixture'])]]]]];
 });
 $r=$matcher(['first_name'=>'Fixture','bio'=>PROFILE_PITCH]);pc($r['available'] && $r['spam']===$expected,'classifier grounding and confidence');
}
// Exercise the real matcher and moderation path even when the model erroneously
// gives an ordinary channel invitation a high-confidence spam verdict.
$invite='Подпишись на мой канал';
foreach([
 [$invite,$invite,false],
 ['📣 Подпишитесь на мой Telegram-канал: https://t.me/fixture_channel',$invite,false],
 ['📣 Подпишитесь на мой Telegram-канал: https://t.me/fixture_channel','📣 Подпишитесь на мой Telegram-канал: https://t.me/fixture_channel',false],
 ['Subscribe to my channel @fixture_channel!','Subscribe to my channel @fixture_channel!',false],
 ['https://t.me/fixture_channel','https://t.me/fixture_channel',false],
 [$invite.'. '.PROFILE_PITCH,PROFILE_PITCH,true],
 [$invite.'. '.PROFILE_PITCH,$invite.'. '.PROFILE_PITCH,true],
] as $i=>[$bio,$quote,$expected]){
 $matcher=new ProfileSpamMatcher('fixture',fn()=>['status'=>'completed','output'=>[['content'=>[['type'=>'output_text',
  'text'=>json_encode(['spam'=>true,'confidence'=>0.99,'evidence'=>$quote,'reason'=>'fixture'])]]]]]);
 [$db,$r,$s,$a,$g]=pf($matcher);
 $a->responses['getChat:0']=[['ok'=>true,'result'=>['id'=>20,'type'=>'private','first_name'=>'Fixture',
  'bio'=>$bio,'personal_chat'=>['title'=>'Fixture hobby channel']]]];
 $g->handle(msg(550+$i,'Это тянет на сюжет фильма 😂'),550+$i,false,SP_TIME);
 pc(count($a->calls('banChatMember'))===(int)$expected && count($a->calls('deleteMessage'))===(int)$expected,
  'channel profile moderation case '.$i);
 if(!$expected){
  pc($db->query("SELECT result_code FROM bot_moderation_events WHERE kind='profile_check'")->fetchColumn()==='profile_clear',
   'ordinary channel evidence completes as clear '.$i);
 }
}
echo 'profile_spam_checks='.$profileChecks." passed\n";
