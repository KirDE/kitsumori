<?php
declare(strict_types=1);
namespace kirde\KobametalBot\Helpers;

/** Caller holds the chat mutex. Transport and embedding failures never advance a cursor. */
final class MemoryWorker
{
    public function __construct(private MemoryRepository $repo,private \Closure $extract,private \Closure $embed,private string $embeddingModel='text-embedding-3-small',private ?\Closure $embeddingUsage=null) {}
    public function run(string $lane):array
    {
        $this->repo->initialize();$batch=$this->repo->batch($lane);
        if($batch['next']===$batch['cursor'] && $batch['next_row']===$batch['row'])return ['lane'=>$lane,'idle'=>true,'cursor'=>$batch['cursor'],'complete'=>$batch['complete']];
        try {
            $raw=$batch['sources']===[]?['entries'=>[],'usage'=>[],'model'=>'none']:($this->extract)($batch['sources']);
        } catch (MemoryExtractionException $error) {
            return $this->repo->invalidExtraction($lane,$batch,$error->usage);
        }
        $entries=MemoryExtractor::normalize($raw['entries'],$batch['sources']);
        // Overlap is context, not another opportunity to rewrite old entries.
        $entries=array_values(array_filter($entries,static fn($e)=>array_intersect(array_column($e['sources'], 'message_id'), $batch['fresh_ids']) !== []));
        $vectors=($this->embed)(array_map(static fn($e)=>$e['title']."\n".$e['content'],$entries));
        foreach($entries as $i=>&$e){$e['embedding']=$vectors[$i]??null;$e['embedding_model']=$this->embeddingModel;}unset($e);
        $usage=['model'=>$raw['model']??'unknown','tokens'=>$raw['usage']??[],'source_count'=>count($batch['sources']),'entries'=>count($entries),'embedding_model'=>$this->embeddingModel,'embedding_usage'=>$this->embeddingUsage!==null?($this->embeddingUsage)():null];
        $this->repo->commitBatch($lane,$batch,$entries,$usage);
        return ['lane'=>$lane,'cursor'=>$batch['next'],'complete'=>$batch['complete'],'usage'=>$usage];
    }
}
