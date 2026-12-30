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
        $raw = AiUsage::request(
            $body['model'], static fn() => curl_exec($ch), static fn() => (int)curl_getinfo($ch, CURLINFO_HTTP_CODE),
            $route === 'embeddings' ? 'embedding' : 'memory'
        );
        $status=curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);
        if($status!==200||!is_string($raw))throw new \RuntimeException('Memory provider request failed HTTP '.(int)$status);
        $data=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
        if(!is_array($data)||isset($data['error'])||($data['status']??null)==='failed')throw new \RuntimeException('Invalid memory provider result');
        return $data;
    }
    public function extract(array $messages): array
    {
        $r=$this->request('responses',['model'=>$this->model(),'store'=>false,
            'instructions'=>MemoryExtractor::instructions(),
            'input'=>json_encode($messages,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),
            'max_output_tokens'=>6000,'text'=>['format'=>['type'=>'json_schema','name'=>'social_memory_batch','strict'=>true,'schema'=>MemoryExtractor::schema()]]]);
        return ['entries'=>self::decodeExtraction($r),'usage'=>$r['usage']??[],'model'=>$this->model()];
    }
    public static function decodeExtraction(array $response): array
    {
        $status=$response['status']??'completed';
        $usage=$response['usage']??[];
        if (isset($response['error']) || !is_array($usage)) {
            throw new \RuntimeException('Invalid memory provider response');
        }
        if ($status==='incomplete' && ($response['incomplete_details']['reason']??'')==='max_output_tokens') {
            throw new MemoryExtractionException('Truncated memory extraction',$usage);
        }
        if ($status!=='completed' || !is_array($response['output']??null)) {
            throw new \RuntimeException('Invalid memory provider response');
        }
        $text=null;
        foreach ($response['output'] as $item) {
            foreach ($item['content']??[] as $part) {
                if (($part['type']??'')==='output_text' && is_string($part['text']??null)) {
                    $text=($text??'').$part['text'];
                }
            }
        }
        if ($text===null)throw new \RuntimeException('Missing memory provider output');
        $data=json_decode($text);
        if (!is_array($data->entries??null)) {
            throw new MemoryExtractionException('Malformed memory extraction',$usage);
        }
        $entries=[];
        foreach ($data->entries as $entry) {
            if (!is_object($entry))throw new MemoryExtractionException('Invalid memory entry',$usage);
            $entries[]=(array)$entry;
        }
        return $entries;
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
