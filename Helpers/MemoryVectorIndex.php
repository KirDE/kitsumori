<?php
declare(strict_types=1);
namespace kirde\KobametalBot\Helpers;

/** Qdrant is a rebuildable index, never the authority for memory or access. */
final class MemoryVectorIndex
{
    private string $collection;
    public function __construct(private string $url,private string $apiKey='',string $collection='community_memory_v1')
    {
        if(!preg_match('/^[a-zA-Z0-9_-]+$/D',$collection)||!preg_match('~^https?://~',$url))throw new \InvalidArgumentException('Invalid vector configuration');
        $this->collection=$collection;
    }
    private function request(string $method,string $path,?array $body=null):mixed
    {
        $ch=curl_init(rtrim($this->url,'/').$path);$headers=['Content-Type: application/json'];if($this->apiKey!=='')$headers[]='api-key: '.$this->apiKey;
        $options=[CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_HTTPHEADER=>$headers,CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>3,CURLOPT_TIMEOUT=>15];
        if($body!==null)$options[CURLOPT_POSTFIELDS]=json_encode($body,JSON_THROW_ON_ERROR);curl_setopt_array($ch,$options);
        $raw=curl_exec($ch);$status=curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
        if($status<200||$status>=300||!is_string($raw))throw new \RuntimeException('Vector index unavailable HTTP '.(int)$status);
        $data=json_decode($raw,true,512,JSON_THROW_ON_ERROR);if(($data['status']??'')!=='ok')throw new \RuntimeException('Vector operation failed');return $data['result']??[];
    }
    public function provision():void
    {
        $collections=$this->request('GET','/collections');$found=false;
        foreach($collections['collections']??[] as $c)if($c['name']===$this->collection)$found=true;
        if(!$found)$this->request('PUT','/collections/'.$this->collection,['vectors'=>['size'=>256,'distance'=>'Cosine']]);
        foreach(['bot_name'=>'keyword','chat_id'=>'keyword','participants'=>'keyword','kind'=>'keyword','source_max_id'=>'integer','occurred_at'=>'integer'] as $field=>$type)
            $this->request('PUT','/collections/'.$this->collection.'/index?wait=true',['field_name'=>$field,'field_schema'=>$type]);
    }
    public static function pointId(string $bot,string $chat,string $key):string
    {
        $h=hash('sha256',$bot.'|'.$chat.'|'.$key);return substr($h,0,8).'-'.substr($h,8,4).'-'.substr($h,12,4).'-'.substr($h,16,4).'-'.substr($h,20,12);
    }
    public function upsert(string $bot,string $chat,array $entries):void
    {
        $points=[];foreach($entries as $e){
            if(!is_array($e['embedding'])||count($e['embedding'])!==256)throw new \RuntimeException('Invalid embedding dimension');
            $points[]=['id'=>self::pointId($bot,$chat,$e['entry_key']),'vector'=>$e['embedding'],'payload'=>[
                'bot_name'=>$bot,'chat_id'=>$chat,'entry_key'=>$e['entry_key'],'participants'=>$e['participants'],'kind'=>$e['kind'],
                'source_max_id'=>(int)$e['source_max_id'],'occurred_at'=>(new \DateTimeImmutable($e['occurred_at']))->getTimestamp()]];
        }
        if($points)$this->request('PUT','/collections/'.$this->collection.'/points?wait=true',['points'=>$points]);
    }
    public function delete(string $bot,string $chat,array $keys):void
    {
        if($keys)$this->request('POST','/collections/'.$this->collection.'/points/delete?wait=true',['points'=>array_map(fn($k)=>self::pointId($bot,$chat,$k),$keys)]);
    }
    public static function filter(string $bot,string $chat,int $cutoff,?string $participant,string $kind,?string $from,?string $to):array
    {
        $must=[['key'=>'bot_name','match'=>['value'=>$bot]],['key'=>'chat_id','match'=>['value'=>$chat]],['key'=>'source_max_id','range'=>['lt'=>$cutoff]]];
        if($participant!==null)$must[]=['key'=>'participants','match'=>['value'=>$participant]];
        if($kind!=='all')$must[]=['key'=>'kind','match'=>['value'=>$kind]];
        if($from!==null||$to!==null){$r=[];if($from!==null)$r['gte']=(new \DateTimeImmutable($from))->getTimestamp();if($to!==null)$r['lt']=(new \DateTimeImmutable($to))->getTimestamp();$must[]=['key'=>'occurred_at','range'=>$r];}
        return ['must'=>$must];
    }
    public function search(string $bot,string $chat,int $cutoff,array $vector,?string $participant=null,string $kind='all',?string $from=null,?string $to=null):array
    {
        if(count($vector)!==256)throw new \InvalidArgumentException('Invalid query vector');
        return $this->request('POST','/collections/'.$this->collection.'/points/search',['vector'=>$vector,'filter'=>self::filter($bot,$chat,$cutoff,$participant,$kind,$from,$to),'limit'=>60,'with_payload'=>true]);
    }
}
