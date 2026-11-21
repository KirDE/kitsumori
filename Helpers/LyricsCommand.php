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
    public static function deliverSelection(\kirde\KobametalBot\Bot $bot,HistoryTools $tools,?LyricsClient $client=null): bool
    {
        $selection=$tools->takeLyricsSelection();
        if($selection===null){
            $choices=$tools->takeLyricsChoices();if(!$choices)return false;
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
    public static function send(\kirde\KobametalBot\Bot $bot,array $r):void
    {
        $status=$r['status']??'unavailable';
        if(in_array($status,['ambiguous','candidates'],true)){
            $text=$bot->t('lyrics.choose')."\n";
            foreach($r['candidates'] as $c){
                $text.="\n".$c['artist'].' — '.$c['title'].' | '.$c['album'].' | '.round($c['duration']).'s | '.$c['script']."\n/lyrics_id_".$c['record_id']."\n";
            }
            if(!empty($r['more_candidates']))$text.="\n".$bot->t('lyrics.refine');
        }elseif(in_array($status,['found','instrumental','lyrics_missing'],true)){
            $text=$r['artist'].' — '.$r['title']."\n".$r['album'].' | '.round($r['duration']).'s | '.$r['script']."\n".$r['source'].': '.$r['source_url']."\n\n";
            $text.=$status==='found'?$r['lyrics']:$bot->t('lyrics.'.$status);
        }else{
            $allowed=['not_found','needs_query','invalid_query','unavailable','authentication_failed','rate_limited','invalid_response'];
            $text=$bot->t('lyrics.'.(in_array($status,$allowed,true)?$status:'unavailable'));
            if(isset($r['retry_after']))$text.="\n".$bot->t('lyrics.retry',['seconds'=>$r['retry_after']]);
        }
        // Plain-text delivery preserves verses and avoids interpreting provider markup.
        foreach(self::parts($text) as $part)$bot->sendMessage($part,['reply'=>true,'nohtml'=>1]);
    }
}
