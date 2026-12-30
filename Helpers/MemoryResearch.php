<?php
declare(strict_types=1);
namespace kirde\KobametalBot\Helpers;

/** Hybrid retrieval with authoritative post-filtering and explicit coverage. */
final class MemoryResearch
{
    private \Closure $embed;
    public function __construct(private MemoryRepository $repo,private string $bot,private int|string $chat,private ?MemoryVectorIndex $index=null,?callable $embed=null)
    {$this->embed=$embed===null?static fn(array $x)=>[]:\Closure::fromCallable($embed);}
    public static function configured(object $bot,int|string $chat,array $config=[]):?self
    {
        if(!isset($bot->db->pdo)||!$bot->db->pdo instanceof \PDO)return null;
        $settings=$config['memory']??[];
        if(($settings['enabled']??true)===false)return null;
        $model=new MemoryModel((string)($config['chatGptApiKey']??''),$settings);
        $vector=empty($settings['qdrant_url'])?null:new MemoryVectorIndex($settings['qdrant_url'],$settings['qdrant_api_key']??'',$settings['collection']??'community_memory_v1');
        return new self(new MemoryRepository($bot->db->pdo,$bot->getDbPrefix(),$bot->botName,$chat),$bot->botName,$chat,$vector,$model->embeddings(...));
    }
    public function archiveProcessing(): array
    {
        $backfill = array_values(array_filter($this->repo->cursors(), static fn($c) => $c['lane'] === 'backfill'));
        if (!$backfill) return ['historical_complete' => null, 'status' => 'unknown'];
        $c = $backfill[0];
        $finished = (int)$c['cursor_id'] >= (int)$c['ceiling_id'];
        $skipped = (int)$c['skipped_messages'];
        return ['historical_complete' => $finished && !$skipped, 'skipped_messages' => $skipped,
            'status' => !$finished ? 'historical_in_progress' : ($skipped ? 'historical_with_gaps' : 'historical_complete'),
            'historical_ceiling_id' => (string)$c['ceiling_id'], 'processed_through_id' => (string)$c['cursor_id'],
            'note' => 'Captured saved-archive ceiling only; live processing is separate and Telegram gaps are unknown.'];
    }
    public static function broad(string $query):bool
    {return preg_match('/(?:компромат|(?:все|всё|всю|полную|подробн\p{L}*|all|full|comprehensive)\s+(?:истори\p{L}*|обо?\s+мн\p{L}*|обещани\p{L}*|(?:chat\s+)?history|about\s+me|stories|promises)|(?:портрет|досье|dossier)\b)/iu',$query)===1;}
    public function search(array $args,int $cutoff):array
    {
        $candidate=$this->repo->entries($cutoff,$args['participant_id'],$args['kind'],$args['date_from'],$args['date_to']);
        $rows=[];foreach($candidate['entries'] as $e)$rows[$e['entry_key']]=$e;
        $semantic=[];$semanticStatus='not_configured';$query=trim($args['query']);
        if($query!==''&&$this->index!==null){
            try{
                $v=($this->embed)([$query]);
                $hits=$this->index->search($this->bot,(string)$this->chat,$cutoff,$v[0],$args['participant_id'],$args['kind'],$args['date_from'],$args['date_to']);
                foreach($hits as $h)$semantic[$h['payload']['entry_key']]=(float)$h['score'];
                foreach($this->repo->byKeys(array_keys($semantic),$cutoff) as $e)$rows[$e['entry_key']]=$e;
                $semanticStatus='available';
            }catch(\Throwable){$semanticStatus='unavailable_lexical_fallback';}
        }
        $terms=preg_split('/\s+/u',mb_strtolower($query),-1,PREG_SPLIT_NO_EMPTY);$ranked=[];
        foreach($rows as $key=>$e){
            // Qdrant payload is not trusted for authorization, participants, date or kind.
            if($args['participant_id']!==null&&!in_array($args['participant_id'],$e['participants'],true))continue;
            if($args['kind']!=='all'&&$e['kind']!==$args['kind'])continue;
            if($args['date_from']!==null&&$e['occurred_at']<$args['date_from'])continue;
            if($args['date_to']!==null&&$e['occurred_at']>=$args['date_to'])continue;
            $body=mb_strtolower($e['title'].' '.$e['content']);$lex=0;foreach($terms as $term)if(mb_strpos($body,$term)!==false)$lex++;
            $score=($semantic[$key]??0)+($terms?$lex/count($terms):0);
            if($query!==''&&$lex===0&&($semantic[$key]??0)<0.2)continue;
            $ranked[]=['entry'=>$e,'score'=>$score];
        }
        usort($ranked,static fn($a,$b)=>$b['score']<=>$a['score']?:strcmp($b['entry']['occurred_at'],$a['entry']['occurred_at']));
        // Diversify at selection time: one repeated episode/burst must not dominate a broad portrait.
        $this->repo->primeSources(array_column($ranked,'entry'));
        $chosen=[];$periods=[];$sources=[];$pending=$ranked;
        for($pass=0;$pass<2&&count($chosen)<$args['limit'];$pass++)foreach($pending as $r){
            $e=$r['entry'];$key=$e['entry_key'];if(isset($chosen[$key]))continue;$month=substr($e['occurred_at'],0,7);
            if($pass===0&&($periods[$month]??0)>=2)continue;
            $ids=array_column($e['sources'],'message_id');if(count(array_intersect($ids,$sources))>count($ids)/2)continue;
            if(!$this->repo->valid($e,$cutoff))continue;
            $periods[$month]=($periods[$month]??0)+1;$sources=array_merge($sources,$ids);
            unset($e['embedding'],$e['embedding_model'],$e['vector_indexed'],$e['bot_name'],$e['chat_id'],$e['id']);
            foreach($e['sources'] as &$s){unset($s['hash']);$s['url']=str_starts_with((string)$this->chat,'-100')?'https://t.me/c/'.substr((string)$this->chat,4).'/'.$s['message_id']:null;}unset($s);
            $chosen[$key]=$e;if(count($chosen)>=$args['limit'])break;
        }
        return ['entries'=>array_values($chosen),'semantic_index'=>$semanticStatus,
            'coverage'=>['candidate_complete'=>$candidate['candidate_complete'],'indexed_candidates'=>$candidate['candidate_count'],'returned_periods'=>array_keys($periods),'backfill'=>$this->repo->cursors(),
                'complete'=>false,'selection_complete'=>false,'archive_processing'=>$this->archiveProcessing(),'note'=>'Selection completeness is NOT historical ingestion completeness. Ranked, diversified selection, NOT all events. Index coverage is independent of archive coverage. Read original message context before presenting claims. Newer explicit corrections override older conflicting facts; jokes/reported claims are not biography.']];
    }
    public function map(?string $participant,int $cutoff,string $period):array
    {
        $data=$this->repo->entries($cutoff,$participant);$maps=[];
        $this->repo->primeSources($data['entries']);
        // Maps are derived on read, so forget/edit cannot leave a stale stored summary.
        foreach($data['entries'] as $e){
            if(!$this->repo->valid($e,$cutoff))continue;
            $d=new \DateTimeImmutable($e['occurred_at']);$key=$period==='week'?$d->format('o-\\WW'):$d->format('Y-m');
            $maps[$key]['entry_count']=($maps[$key]['entry_count']??0)+1;
            if(count($maps[$key]['highlights']??[])<4)$maps[$key]['highlights'][]=['title'=>$e['title'],'kind'=>$e['kind'],'modality'=>$e['modality'],'source_ids'=>array_column($e['sources'],'message_id')];
        }
        ksort($maps);return ['periods'=>$maps,'candidate_complete'=>$data['candidate_complete'],'backfill'=>$this->repo->cursors(),'archive_processing'=>$this->archiveProcessing(),'summary_basis'=>'Evidence map, not an exhaustive narrative. Expand highlighted source IDs; originals outrank derived memory.'];
    }
    public function forgetEntry(string $user,string $key,int $cutoff):bool {return $this->repo->forgetEntry($user,$key,$cutoff);}
    public function personal(string $user,int $cutoff,?string $locale=null,?LanguageCatalogue $languages=null):string
    {
        $r=$this->search(['query'=>'','participant_id'=>$user,'kind'=>'all','date_from'=>null,'date_to'=>null,'limit'=>16],$cutoff);
        if(!$r['entries'])return '';
        $lines=[Localization::text('memory.entries', [], $locale, $languages)];
        foreach($r['entries'] as $e) {
            $lines[]=Localization::text('memory.entry', [
                'kind'=>$e['kind'], 'modality'=>$e['modality'], 'date'=>$e['occurred_at'],
                'title'=>$e['title'], 'content'=>$e['content'], 'id'=>$e['entry_key'],
                'sources'=>implode(',',array_column($e['sources'],'message_id')),
            ], $locale, $languages);
        }
        return implode("\n",$lines);
    }
    public function forget(string $user,int $cutoff):void {$this->repo->forget($user,$cutoff);}
}
