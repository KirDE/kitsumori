<?php
declare(strict_types=1);
namespace kirde\KobametalBot\Helpers;

/** Spelling candidates only: never evidence of a person's real name or an alias. */
final class ParticipantNameMatcher
{
    public static function keys(string $value): array
    {
        $value=mb_substr(mb_strtolower($value),0,120);
        $variants=[$value];
        // Latin u is sometimes a visual substitute for Cyrillic и in mixed names.
        if(preg_match('/[а-яё]/u',$value))$variants[]=str_replace('u','и',$value);
        $map=['а'=>'a','б'=>'b','в'=>'v','г'=>'g','д'=>'d','е'=>'e','ё'=>'e','ж'=>'zh','з'=>'z','и'=>'i','й'=>'i','к'=>'k','л'=>'l','м'=>'m','н'=>'n','о'=>'o','п'=>'p','р'=>'r','с'=>'s','т'=>'t','у'=>'u','ф'=>'f','х'=>'kh','ц'=>'ts','ч'=>'ch','ш'=>'sh','щ'=>'shch','ъ'=>'','ы'=>'y','ь'=>'','э'=>'e','ю'=>'yu','я'=>'ya'];
        $keys=[];
        foreach($variants as $v){
            $latin=strtr($v,$map);
            foreach([$latin,strtr($latin,['4'=>'ch','0'=>'o','1'=>'i','3'=>'z'])] as $k){
                $k=preg_replace('/[^a-z0-9]/','',$k);
                if($k!=='')$keys[$k]=true;
            }
        }
        return array_map('strval',array_keys($keys));
    }

    public static function match(string $query, array $profile): ?array
    {
        $best=null;$raw=mb_strtolower(ltrim(trim($query),'@'));
        foreach(['user_username','user_first_name','user_last_name'] as $field){
            $value=(string)($profile[$field]??'');
            if($value==='')continue;
            $lower=mb_strtolower($value);
            if($raw===$lower)$candidate=['score'=>100,'basis'=>'literal_profile_match','field'=>$field];
            elseif(mb_strlen($raw)>=2&&mb_strpos($lower,$raw)!==false)$candidate=['score'=>90,'basis'=>'literal_profile_fragment','field'=>$field];
            else $candidate=null;
            if($candidate!==null&&($best===null||$candidate['score']>$best['score']))$best=$candidate;
            // Whole field plus individual words; preserve digits and mixed scripts.
            foreach(array_merge([$value],preg_split('/[^\p{L}\p{N}]+/u',$value,-1,PREG_SPLIT_NO_EMPTY)) as $part){
                foreach(self::keys($query) as $q)foreach(self::keys($part) as $k){
                    $n=strlen($q);$score=0;$basis='';
                    if($n<2)continue;
                    if($q===$k){$score=85;$basis='normalized_spelling_hypothesis';}
                    elseif($n>=4&&str_contains($k,$q)){$score=75;$basis='normalized_fragment_hypothesis';}
                    elseif(min($n,strlen($k))>=5&&abs($n-strlen($k))<=2&&levenshtein($q,$k)<=($n>=10?2:1)){$score=65;$basis='typo_hypothesis';}
                    elseif($n>=2&&$n<=4&&strlen($k)>=4&&substr($q,0,2)===substr($k,0,2)){$score=25;$basis='weak_name_prefix_only_not_a_confirmed_diminutive';}
                    if($score&&($best===null||$score>$best['score']))$best=['score'=>$score,'basis'=>$basis,'field'=>$field];
                }
            }
        }
        return $best;
    }
}
