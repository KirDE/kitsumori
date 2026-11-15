<?php
declare(strict_types=1);
namespace kirde\KobametalBot\Helpers;

/** Dedicated inexpensive transports: no chat persona, web tools or raw prompt logging. */
final class MemoryModel
{
    public array $embeddingUsage=[];
    public function __construct(private string $apiKey, private array $config = []) {}
    public function model(): string { return (string)($this->config['model'] ?? 'gpt-6-luna'); }
    public function embeddingModel(): string { return (string)($this->config['embedding_model'] ?? 'text-embedding-3-small'); }
    private function request(string $route, array $body): array
    {
        $ch = curl_init('https://api.openai.com/v1/' . $route);
        curl_setopt_array($ch, [CURLOPT_POST=>true, CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$this->apiKey,'Content-Type: application/json'],
            CURLOPT_POSTFIELDS=>json_encode($body,JSON_THROW_ON_ERROR),CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>15,CURLOPT_TIMEOUT=>100]);
        $raw=curl_exec($ch);$status=curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
        if($status!==200||!is_string($raw))throw new \RuntimeException('Memory provider request failed HTTP '.(int)$status);
        $data=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
        if(!is_array($data)||isset($data['error']))throw new \RuntimeException('Invalid memory provider result');
        return $data;
    }
    public function extract(array $messages): array
    {
        $r=$this->request('responses',['model'=>$this->model(),'store'=>false,
            'instructions'=>MemoryExtractor::instructions(),
            'input'=>json_encode($messages,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),
            'max_output_tokens'=>6000,'text'=>['format'=>['type'=>'json_schema','name'=>'social_memory_batch','strict'=>true,'schema'=>MemoryExtractor::schema()]]]);
        $text='';foreach($r['output']??[] as $item)foreach($item['content']??[] as $c)if(($c['type']??'')==='output_text')$text.=$c['text'];
        $v=json_decode($text,true,512,JSON_THROW_ON_ERROR);if(!is_array($v)||!isset($v['entries']))throw new \RuntimeException('Incomplete memory extraction');
        return ['entries'=>$v['entries'],'usage'=>$r['usage']??[],'model'=>$this->model()];
    }
    public function embeddings(array $texts): array
    {
        $this->embeddingUsage=[];
        if($texts===[])return [];
        $r=$this->request('embeddings',['model'=>$this->embeddingModel(),'input'=>array_map(static fn($s)=>mb_substr($s,0,6000),$texts),'dimensions'=>256]);
        $this->embeddingUsage=$r['usage']??[];
        $out=[];foreach($r['data']??[] as $row)$out[(int)$row['index']]=$row['embedding'];ksort($out);
        if(count($out)!==count($texts))throw new \RuntimeException('Incomplete embedding batch');
        return array_values($out);
    }
}
