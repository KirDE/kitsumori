<?php
declare(strict_types=1);
namespace kirde\KobametalBot\Helpers;

/** Exact command path uses the same provider as the model tool, without an AI call. */
final class LyricsCommand
{
    public static function query(string $query,array $reply=[]): ?array
    {
        $a=['artist'=>null,'title'=>null,'album'=>null,'duration'=>null,'record_id'=>null,'script'=>'any'];
        if($query===''){
            $audio=$reply['audio']??[];
            if(empty($audio['performer'])||empty($audio['title']))return null;
            return array_replace($a,['artist'=>$audio['performer'],'title'=>$audio['title'],'duration'=>isset($audio['duration'])?(int)$audio['duration']:null]);
        }
        if(preg_match('/^id:([1-9][0-9]{0,9})$/D',$query,$m))return array_replace($a,['record_id'=>(int)$m[1]]);
        $parts=array_map('trim',explode('|',$query));
        if(count($parts)<2||count($parts)>4||$parts[0]===''||$parts[1]==='')return null;
        if(isset($parts[3])&&(!ctype_digit($parts[3])||(int)$parts[3]<1||(int)$parts[3]>3600))return null;
        return array_replace($a,['artist'=>$parts[0],'title'=>$parts[1],'album'=>($parts[2]??'')?:null,'duration'=>isset($parts[3])?(int)$parts[3]:null]);
    }
    public static function run(\kirde\KobametalBot\Bot $bot,string $query,array $reply=[],?LyricsClient $client=null): void
    {
        $args=self::query(trim($query),$reply);
        if($args===null && trim($query)===''){
            $media=QuestionMedia::detect($reply);$hint=$media===null?null:QuestionMedia::filenameQuery($media);
            if($hint!==null){self::send($bot,($client??$bot->lyricsClient())->discover(['query'=>$hint,'duration'=>($media['duration']??0)>0?(int)$media['duration']:null]));return;}
        }
        if($args===null){$bot->sendMessage($bot->t('lyrics.usage'),['reply'=>true,'nohtml'=>1]);return;}
        $result=($client??$bot->lyricsClient())->find($args);
        self::send($bot,$result);
    }
    /** Commit one request-local metadata selection through the existing sender. */
    public static function deliverSelection(\kirde\KobametalBot\Bot $bot,HistoryTools $tools,?LyricsClient $client=null,?string $modelReply=null): bool
    {
        $ids=null;
        if($modelReply!==null){preg_match_all('~(?<![a-z0-9_])/lyrics_id_([1-9][0-9]{0,9})(?![0-9])~i',$modelReply,$matches);$ids=array_map('intval',$matches[1]);}
        $selection=$tools->takeLyricsSelection($ids);
        if($selection===null){
            // Normalize only model-nominated, server-observed metadata choices, not
            // every broad search hit. Never inspect refusal wording or use prose as verses.
            $choices=$tools->takeLyricsChoices($ids);if(!$choices)return false;
            $policy=$bot->chatAiPolicy();if(!$bot->aiAccessAllowed()||!$bot->chatFeatureEnabled('ai_chat')||($policy['active']&&!$policy['enabled']))return true;
            self::send($bot,['status'=>'candidates','candidates'=>$choices]);return true;
        }
        $result=($client??$bot->lyricsClient())->find(['record_id'=>$selection['record_id']]);
        // Access may have changed while model/API requests were running.
        $policy=$bot->chatAiPolicy();
        if(!$bot->aiAccessAllowed()||!$bot->chatFeatureEnabled('ai_chat')||($policy['active']&&!$policy['enabled']))return true;
        self::send($bot,$result);
        return true;
    }

    public static function parts(string $text): array
    {
        $parts=[];
        // <=1800 code points also fits Telegram's 4096 UTF-16-unit limit with astral characters.
        while(mb_strlen($text)>1800){
            $chunk=mb_substr($text,0,1800);$newline=mb_strrpos($chunk,"\n");
            $length=$newline!==false&&$newline>900?$newline+1:1800;
            $parts[]=mb_substr($text,0,$length);$text=mb_substr($text,$length);
        }
        if($text!=='')$parts[]=$text;
        return $parts;
    }
    private static function escape(string $text): string
    {
        return htmlspecialchars($text,ENT_NOQUOTES|ENT_SUBSTITUTE,'UTF-8');
    }
    /** Bound display metadata, never the source verses. */
    private static function label(string $text): string
    {
        return self::escape(mb_strlen($text)>160?mb_substr($text,0,159).'…':$text);
    }
    private static function edition(array $r): string
    {
        $seconds=max(0,(int)round($r['duration']??0));
        $time=intdiv($seconds,60).':'.str_pad((string)($seconds%60),2,'0',STR_PAD_LEFT);
        return (($r['album']??'')!==''?self::label($r['album']).' · ':'').$time;
    }
    /** Pack already bounded raw fragments by escaped byte cost, without losing a character. */
    private static function richBodyParts(string $text): array
    {
        $parts=[];$current='';
        foreach(self::parts($text) as $raw){
            $escaped=str_replace("\n",'<br>',self::escape($raw));
            if($current!==''&&strlen($current.$escaped)>11000){$parts[]=$current;$current='';}
            $current.=$escaped;
        }
        if($current!=='')$parts[]=$current;
        return $parts?:[''];
    }
    private static function sendRecord(\kirde\KobametalBot\Bot $bot,array $r,string $status): void
    {
        $body=$status==='found'?$r['lyrics']:$bot->t('lyrics.'.$status);
        $parts=self::richBodyParts($body);$count=count($parts);
        $heading='<h3>🎵 '.self::label($r['title'])."</h3>\n<b>".self::label($r['artist'])."</b>\n<i>".self::edition($r)."</i>\n<hr>\n";
        foreach($parts as $i=>$part){
            $footer=self::label((string)($r['source']??'LRCLIB'));
            if($count>1)$footer.=' · '.self::escape($bot->t('lyrics.part',['current'=>$i+1,'total'=>$count]));
            // Every source field is a literal escaped text node. Do not decode it through
            // the legacy model-HTML sanitizer: source '<b>' must remain literal '<b>'.
            $bot->sendMessage($heading.$part."\n<footer>".$footer.'</footer>',[
                'reply'=>$i===0,'parse_mode'=>'html','literal_rich_html'=>true,'nopreview'=>true
            ]);
        }
    }
    private static function sendChoices(\kirde\KobametalBot\Bot $bot,array $r): void
    {
        $heading='<b>'.self::escape($bot->t('lyrics.choose')).'</b><br><br>';
        $text=$heading;$first=true;
        foreach($r['candidates'] as $c){
            $choice='<b>'.self::label($c['artist']).' — '.self::label($c['title']).'</b><br><i>'.self::edition($c).(!empty($c['script'])?' · '.self::label($c['script']):'').'</i><br>/lyrics_id_'.(int)$c['record_id'].'<br><br>';
            if(strlen($text.$choice)>11000&&$text!==$heading){$bot->sendMessage($text,['reply'=>$first,'literal_rich_html'=>true]);$first=false;$text=$heading;}
            $text.=$choice;
        }
        if(!empty($r['more_candidates']))$text.=self::escape($bot->t('lyrics.refine'));
        $bot->sendMessage($text,['reply'=>$first,'literal_rich_html'=>true]);
    }
    public static function send(\kirde\KobametalBot\Bot $bot,array $r):void
    {
        $status=$r['status']??'unavailable';
        if(in_array($status,['ambiguous','candidates'],true)){
            self::sendChoices($bot,$r);return;
        }elseif(in_array($status,['found','instrumental','lyrics_missing'],true)){
            self::sendRecord($bot,$r,$status);
            return;
        }else{
            $allowed=['not_found','needs_query','invalid_query','unavailable','authentication_failed','rate_limited','invalid_response'];
            $text=$bot->t('lyrics.'.(in_array($status,$allowed,true)?$status:'unavailable'));
            if(isset($r['retry_after']))$text.="\n".$bot->t('lyrics.retry',['seconds'=>$r['retry_after']]);
        }
        // Plain-text delivery preserves verses and avoids interpreting provider markup.
        foreach(self::parts($text) as $part)$bot->sendMessage($part,['reply'=>true,'nohtml'=>1]);
    }
}
