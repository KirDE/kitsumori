<?php
declare(strict_types=1);
namespace kirde\KobametalBot\Helpers;

/** Tenant/chat boundaries are constructor-owned, never model arguments. */
final class MemoryRepository
{
    // Two attempts at one isolated message before recording a gap.
    private const RETRY_SIZES = [25, 5, 1, 1];
    private string $archiveSelect;
    private string $skipped;
    private string $entries; private string $cursors; private string $forget; private string $messages; private string $deletes; private string $suppressed; private string $suppressedSources;
    private ?array $sourceHashes=null; private ?array $forgottenCache=null; private ?array $suppressedCache=null;
    public function __construct(private \PDO $db, string $prefix, private string $bot, private int|string $chat)
    {
        if(!preg_match('/^[A-Za-z0-9_]*$/D',$prefix))throw new \InvalidArgumentException('Invalid prefix');
        $this->archiveSelect=MessageArchive::select($prefix, ingestion: true);
        $this->skipped='`'.$prefix.'bot_memory_skipped`';
        $this->suppressedSources='`'.$prefix.'bot_memory_suppressed_sources`';
        $this->suppressed='`'.$prefix.'bot_memory_suppressed`';
        $this->entries='`'.$prefix.'bot_memory_entries`';$this->cursors='`'.$prefix.'bot_memory_cursors`';
        $this->deletes='`'.$prefix.'bot_memory_vector_deletes`';
        $this->forget='`'.$prefix.'bot_memory_forget`';$this->messages='`'.$prefix.'bot_messages`';
    }
    private function query(string $sql,array $params=[]):\PDOStatement { $q=$this->db->prepare($sql);$q->execute($params);return $q; }
    private function scope():array {return [$this->bot,(string)$this->chat];}
    public static function source(array $r):array
    {
        $text=StringsHelper::getPlainMessageText((string)$r['message'],(string)$r['type']);
        if(in_array($r['type'],['photo','video','animation','sticker','video_note','audio','voice','document'],true)){
            $envelope=json_decode((string)$r['message'],true);if(!is_array($envelope)||($envelope['_format']??'')!=='telegram_message_v1')$text='';
        }
        // Keep the original fingerprint for unedited rows, including existing memories.
        $revision=isset($r['edit_id'])?'edit:'.$r['edit_id'].'|':'';
        return ['message_id'=>(string)$r['message_id'],'user_id'=>(string)$r['user_id'],'date'=>$r['date'],
            'reply_to_message_id'=>isset($r['reply_to_message_id'])?(string)$r['reply_to_message_id']:null,
            'text'=>mb_substr($text,0,2400),'hash'=>hash('sha256',$revision.(string)$r['user_id'].'|'.$r['date'].'|'.($r['reply_to_message_id']??'').'|'.$text)];
    }
    public function ceiling():int {return (int)$this->query("SELECT MAX(message_id) FROM {$this->messages} WHERE bot_name=? AND chat_id=?",$this->scope())->fetchColumn();}
    public function initialize(): void
    {
        $lanes = $this->query("SELECT lane FROM {$this->cursors} WHERE bot_name=? AND chat_id=?",
            $this->scope())->fetchAll(\PDO::FETCH_COLUMN);
        if (in_array('backfill', $lanes, true) && in_array('live', $lanes, true)) return;

        // Both lanes start from the same archive snapshot, even during concurrent inserts.
        [$ceiling, $row] = $this->query("SELECT COALESCE(MAX(message_id),0), COALESCE(MAX(id),0)
            FROM {$this->messages} WHERE bot_name=? AND chat_id=?", $this->scope())->fetch(\PDO::FETCH_NUM);
        foreach (['backfill' => 0, 'live' => $ceiling] as $lane => $cursor) {
            if (!in_array($lane, $lanes, true)) {
                $this->query("INSERT INTO {$this->cursors} (bot_name,chat_id,lane,cursor_id,ceiling_id,row_cursor,updated_at)
                    VALUES (?,?,?,?,?,?,?)", [...$this->scope(), $lane, $cursor,
                        $lane === 'backfill' ? $ceiling : null, $row, date('Y-m-d H:i:s')]);
            }
        }
    }
    public function cursors():array {return $this->query("SELECT lane,cursor_id,row_cursor,ceiling_id,batches,updated_at,usage_json,input_tokens,output_tokens,embedding_tokens,parse_failures,skipped_messages FROM {$this->cursors} WHERE bot_name=? AND chat_id=?",$this->scope())->fetchAll(\PDO::FETCH_ASSOC);}
    private function sourceRows(string $where, array $params): array
    {
        return $this->query("{$this->archiveSelect} WHERE m.bot_name=? AND m.chat_id=? AND $where",
            [$this->bot, ...$this->scope(), ...$params])->fetchAll(\PDO::FETCH_ASSOC);
    }
    public function batch(string $lane,int $size=100):array
    {
        $c=$this->query("SELECT * FROM {$this->cursors} WHERE bot_name=? AND chat_id=? AND lane=?",[...$this->scope(),$lane])->fetch(\PDO::FETCH_ASSOC);
        if(!$c)throw new \RuntimeException('Uninitialized cursor');
        $end=$lane==='backfill'?(int)$c['ceiling_id']:PHP_INT_MAX;
        $failures=(int)$c['parse_failures'];
        $size=max(1,min(200,$size,self::RETRY_SIZES[$failures-1]??200));
        $cursor = (int)$c['cursor_id'];
        $row = (int)$c['row_cursor'];
        // Backfill is frozen at initialization. On upgrade, drain the pending Telegram-ID
        // tail from the migration snapshot before switching to insertion order.
        $rows = $this->sourceRows("m.message_id>? AND m.message_id<=? AND m.id<=?
            ORDER BY m.message_id LIMIT $size", [$cursor, $end, $row]);
        if ($lane === 'live' && !$rows) {
            $rows = $this->sourceRows("m.id>? ORDER BY m.id LIMIT $size", [$row]);
        }
        $position = ['cursor'=>$cursor, 'row'=>$row, 'parse_failures'=>$failures];
        if (!$rows) {
            return $position + ['sources'=>[], 'fresh_ids'=>[], 'next_row'=>$row,
                'next'=>$lane === 'backfill' ? max($cursor, $end) : $cursor, 'complete'=>true];
        }

        // Retries remove context, so a failed parent cannot poison an unrelated message.
        $context="NOT EXISTS (SELECT 1 FROM {$this->skipped} s WHERE s.bot_name=? AND s.chat_id=m.chat_id AND s.message_id=m.message_id)";
        $prior = $failures ? [] : $this->sourceRows("m.message_id<=? AND m.id<=? AND $context
            ORDER BY m.message_id DESC LIMIT 8", [$cursor, $row, $this->bot]);
        $sources = $fresh = [];
        $chars = 0;
        $next = $cursor;
        $nextRow = $row;
        foreach (array_merge(array_reverse($prior), $rows) as $index => $r) {
            $s = self::source($r);
            $chars += mb_strlen($s['text']);
            if ($chars > 36000) break;
            if ($index >= count($prior)) {
                $fresh[] = $s['message_id'];
                $next = max($next, (int)$s['message_id']);
                $nextRow = max($nextRow, (int)$r['ingestion_id']);
            }
            if ($s['text'] !== '' && preg_match('/^[1-9][0-9]*$/D', $s['user_id']) && !self::containsSecret($s['text'])) {
                $sources[] = $s;
            }
        }
        $known=array_fill_keys(array_column($sources,'message_id'),true);$parents=[];
        foreach($sources as $s)if($s['reply_to_message_id']!==null&&!isset($known[$s['reply_to_message_id']])&&(int)$s['reply_to_message_id']<$next)$parents[$s['reply_to_message_id']]=true;
        $parentIds=$failures ? [] : array_slice(array_keys($parents),0,12);
        if($parentIds){$marks=implode(',',array_fill(0,count($parentIds),'?'));
            foreach($this->sourceRows("m.message_id IN ($marks) AND $context",[...$parentIds,$this->bot]) as $row){
                $s=self::source($row);if($s['text']!==''&&!self::containsSecret($s['text'])){$s['text']=mb_substr($s['text'],0,1000);$s['context_only']=true;$sources[]=$s;}
            }
        }
        return $position + ['sources'=>$sources, 'fresh_ids'=>$fresh, 'next'=>$next,
            'next_row'=>$nextRow, 'complete'=>$next >= $end];
    }
    private static function containsSecret(string $text):bool
    { return preg_match('/(?:sk-[a-zA-Z0-9_-]{16,}|[0-9]{7,}:[A-Za-z0-9_-]{25,}|-----BEGIN .*PRIVATE KEY|(?:password|пароль|api.?key|token)\s*[:=]\s*\S+)/iu',$text)===1; }
    private function exclusions():array {if($this->forgottenCache!==null)return $this->forgottenCache; return $this->query("SELECT user_id,before_message_id FROM {$this->forget} WHERE bot_name=? AND chat_id=?",$this->scope())->fetchAll(\PDO::FETCH_KEY_PAIR);}
    private function excluded(array $e,array $forgotten):bool
    {
        foreach($e['sources'] as $s)if($this->suppressedCache!==null ? isset($this->suppressedCache[$s['message_id']]) : $this->query("SELECT message_id FROM {$this->suppressedSources} WHERE bot_name=? AND chat_id=? AND message_id=?",[...$this->scope(),$s['message_id']])->fetchColumn())return true;
        foreach($e['sources'] as $s)if(isset($forgotten[$s['user_id']])&&(int)$s['message_id']<=(int)$forgotten[$s['user_id']])return true;
        foreach($e['participants'] as $p)if(isset($forgotten[$p])&&$e['source_max_id']<=(int)$forgotten[$p])return true;
        return false;
    }
    private function write(array $e):void
    {
        if($this->query("SELECT entry_key FROM {$this->suppressed} WHERE bot_name=? AND chat_id=? AND entry_key=?",[...$this->scope(),$e['entry_key']])->fetchColumn())return;
        $exists=$this->query("SELECT id FROM {$this->entries} WHERE bot_name=? AND chat_id=? AND entry_key=?",[...$this->scope(),$e['entry_key']])->fetchColumn();
        // Identical source identity is immutable: overlapping/retried batches do not churn facts.
        if($exists!==false)return;
        $columns=['entry_key','kind','subject_user_id','participants','title','content','modality','confidence','occurred_at','source_max_id','sources','embedding','embedding_model'];
        $params=$this->scope();foreach($columns as $k){$v=$e[$k]??null;$params[]=is_array($v)?json_encode($v,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR):$v;}
        $this->query("INSERT INTO {$this->entries} (bot_name,chat_id,".implode(',',$columns).') VALUES ('.implode(',',array_fill(0,count($params),'?')).')',$params);
    }
    private function lockCursor(string $lane, array $batch): int
    {
        $lock=$this->db->getAttribute(\PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
        $current=$this->query("SELECT cursor_id,row_cursor,parse_failures FROM {$this->cursors} WHERE bot_name=? AND chat_id=? AND lane=?$lock",
            [...$this->scope(),$lane])->fetch(\PDO::FETCH_ASSOC);
        if(!$current || (int)$current['cursor_id']!==$batch['cursor'] || (int)$current['row_cursor']!==$batch['row'])throw new \RuntimeException('Cursor changed');
        return (int)$current['parse_failures'];
    }

    /** Only malformed model output is eligible. A gap and its cursor advance commit together. */
    public function invalidExtraction(string $lane, array $batch, array $usage): array
    {
        $this->db->beginTransaction();
        try {
            $failures=$this->lockCursor($lane,$batch);
            if($failures!==$batch['parse_failures'])throw new \RuntimeException('Retry state changed');
            $attempts=$failures+1;
            $skip=$attempts>count(self::RETRY_SIZES);
            $now=date('Y-m-d H:i:s');
            $cursor=$batch['cursor'];
            if ($skip) {
                if (count($batch['sources'])!==1 || $batch['fresh_ids'] !== [$batch['sources'][0]['message_id']]) {
                    throw new \RuntimeException('Cannot skip multiple sources');
                }
                $cursor=$batch['next'];
                $this->query("INSERT INTO {$this->skipped} (bot_name,chat_id,lane,message_id,attempts,skipped_at)
                              VALUES (?,?,?,?,?,?)",[...$this->scope(),$lane,$batch['fresh_ids'][0],$attempts,$now]);
            }
            $this->query("UPDATE {$this->cursors} SET cursor_id=?,row_cursor=?,parse_failures=?,skipped_messages=skipped_messages+?,updated_at=?,
                          input_tokens=input_tokens+?,output_tokens=output_tokens+?
                          WHERE bot_name=? AND chat_id=? AND lane=?",
                [$cursor,$skip?$batch['next_row']:$batch['row'],$skip?0:$attempts,(int)$skip,$now,(int)($usage['input_tokens']??0),
                    (int)($usage['output_tokens']??0),...$this->scope(),$lane]);
            $this->db->commit();
            return ['lane'=>$lane,'cursor'=>$cursor,'attempts'=>$attempts,'status'=>$skip?'skipped':'retry'];
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    public function commitBatch(string $lane,array $batch,array $entries,array $usage):void
    {
        $this->resetCache();
        $this->db->beginTransaction();
        try{
            $failures = $this->lockCursor($lane, $batch);
            if ($failures !== $batch['parse_failures']) throw new \RuntimeException('Retry state changed');
            $forgotten=$this->exclusions();
            foreach($entries as $e)if(!$this->excluded($e,$forgotten))$this->write($e);
            $this->query("UPDATE {$this->cursors} SET cursor_id=?,row_cursor=?,parse_failures=0,batches=batches+1,updated_at=?,usage_json=?,input_tokens=input_tokens+?,output_tokens=output_tokens+?,embedding_tokens=embedding_tokens+? WHERE bot_name=? AND chat_id=? AND lane=? AND cursor_id=?",[$batch['next'],$batch['next_row'],date('Y-m-d H:i:s'),json_encode($usage,JSON_THROW_ON_ERROR),(int)($usage['tokens']['input_tokens']??0),(int)($usage['tokens']['output_tokens']??0),(int)($usage['embedding_usage']['total_tokens']??0),...$this->scope(),$lane,$batch['cursor']]);
            $this->db->commit();
        }catch(\Throwable $e){$this->db->rollBack();throw $e;}
    }
    public function primeSources(array $entries):void
    {
        $this->sourceHashes=[];$ids=[];
        $this->forgottenCache=null;$this->forgottenCache=$this->exclusions();
        $this->suppressedCache=array_fill_keys($this->query("SELECT message_id FROM {$this->suppressedSources} WHERE bot_name=? AND chat_id=?",$this->scope())->fetchAll(\PDO::FETCH_COLUMN),true);
        foreach($entries as $e)foreach($e['sources'] as $s)$ids[$s['message_id']]=true;
        foreach(array_chunk(array_keys($ids),300) as $chunk){
            $marks=implode(',',array_fill(0,count($chunk),'?'));
            foreach($this->sourceRows("m.message_id IN ($marks)",$chunk) as $r)
                $this->sourceHashes[(string)$r['message_id']]=self::source($r)['hash'];
        }
    }
    private function resetCache():void {$this->sourceHashes=null;$this->forgottenCache=null;$this->suppressedCache=null;}
    /** Source changes/deletions invalidate derived memory, never silently reuse stale claims. */
    public function valid(array $e,int $cutoff):bool
    {
        if($e['source_max_id']>=$cutoff||$this->excluded($e,$this->exclusions()))return false;
        foreach($e['sources'] as $s){
            if($this->sourceHashes!==null){if(!isset($this->sourceHashes[$s['message_id']])||!hash_equals($s['hash'],$this->sourceHashes[$s['message_id']]))return false;continue;}
            $r=$this->sourceRows("m.message_id=?",[$s['message_id']])[0]??null;
            if(!$r||!hash_equals($s['hash'],self::source($r)['hash']))return false;
        }
        return true;
    }
    public function entries(int $cutoff,?string $participant=null,string $kind='all',?string $from=null,?string $to=null):array
    {
        $where='bot_name=? AND chat_id=? AND active=1 AND source_max_id<?';$params=[...$this->scope(),$cutoff];
        if($kind!=='all'){$where.=' AND kind=?';$params[]=$kind;}
        if($from!==null){$where.=' AND occurred_at>=?';$params[]=$from;}
        if($to!==null){$where.=' AND occurred_at<?';$params[]=$to;}
        // Fetch in both directions so a cap cannot silently make the index recent-only.
        $rows=[];foreach(['ASC','DESC'] as $order)foreach($this->query("SELECT id,bot_name,chat_id,entry_key,kind,subject_user_id,participants,title,content,modality,confidence,occurred_at,source_max_id,sources,NULL AS embedding,embedding_model,vector_indexed,active FROM {$this->entries} WHERE $where ORDER BY source_max_id $order LIMIT 1001",$params)->fetchAll(\PDO::FETCH_ASSOC) as $r)$rows[$r['entry_key']]=$r;
        $out=[];foreach($rows as $r){foreach(['participants','sources','embedding'] as $k)$r[$k]=$r[$k]===null?null:json_decode($r[$k],true,512,JSON_THROW_ON_ERROR);
            if($participant!==null&&!in_array($participant,$r['participants'],true))continue;
            $out[]=$r;
        }
        return ['entries'=>$out,'candidate_complete'=>count($rows)<2002,'candidate_count'=>count($rows)];
    }
    public function byKeys(array $keys,int $cutoff):array
    {
        $out=[];foreach(array_slice(array_unique($keys),0,100) as $key){
            $r=$this->query("SELECT * FROM {$this->entries} WHERE bot_name=? AND chat_id=? AND entry_key=? AND active=1 AND source_max_id<?",[...$this->scope(),$key,$cutoff])->fetch(\PDO::FETCH_ASSOC);
            if(!$r)continue;foreach(['participants','sources','embedding'] as $k)$r[$k]=$r[$k]===null?null:json_decode($r[$k],true,512,JSON_THROW_ON_ERROR);$out[]=$r;
        }return $out;
    }
    public function auditVectors(int $limit=60):array
    {
        $lane='audit';$cursor=(int)$this->query("SELECT cursor_id FROM {$this->cursors} WHERE bot_name=? AND chat_id=? AND lane=?",[...$this->scope(),$lane])->fetchColumn();
        $rows=$this->query("SELECT id,entry_key FROM {$this->entries} WHERE bot_name=? AND chat_id=? AND active=1 AND id>? ORDER BY id LIMIT ".max(1,min(200,$limit)),[...$this->scope(),$cursor])->fetchAll(\PDO::FETCH_ASSOC);
        $entries=$this->byKeys(array_column($rows,'entry_key'),PHP_INT_MAX);$this->primeSources($entries);$invalid=0;
        foreach($entries as $e)if(!$this->valid($e,PHP_INT_MAX)){
            if(!$this->query("SELECT entry_key FROM {$this->deletes} WHERE bot_name=? AND chat_id=? AND entry_key=?",[...$this->scope(),$e['entry_key']])->fetchColumn())
                $this->query("INSERT INTO {$this->deletes} (bot_name,chat_id,entry_key) VALUES (?,?,?)",[...$this->scope(),$e['entry_key']]);
            $this->query("UPDATE {$this->entries} SET active=0 WHERE bot_name=? AND chat_id=? AND entry_key=?",[...$this->scope(),$e['entry_key']]);$invalid++;
        }
        $next=$rows?(int)end($rows)['id']:0;
        if(!$this->query("SELECT lane FROM {$this->cursors} WHERE bot_name=? AND chat_id=? AND lane=?",[...$this->scope(),$lane])->fetchColumn())
            $this->query("INSERT INTO {$this->cursors} (bot_name,chat_id,lane,cursor_id,updated_at) VALUES (?,?,?,?,?)",[...$this->scope(),$lane,$next,date('Y-m-d H:i:s')]);
        else $this->query("UPDATE {$this->cursors} SET cursor_id=?,updated_at=? WHERE bot_name=? AND chat_id=? AND lane=?",[$next,date('Y-m-d H:i:s'),...$this->scope(),$lane]);
        $this->resetCache();return ['checked'=>count($entries),'invalidated'=>$invalid];
    }
    public function syncVectors(MemoryVectorIndex $index):array
    {
        $deleted=$this->query("SELECT entry_key FROM {$this->deletes} WHERE bot_name=? AND chat_id=?",$this->scope())->fetchAll(\PDO::FETCH_COLUMN);
        $index->delete($this->bot,(string)$this->chat,$deleted);
        foreach($deleted as $key)$this->query("DELETE FROM {$this->deletes} WHERE bot_name=? AND chat_id=? AND entry_key=?",[...$this->scope(),$key]);
        $rows=$this->query("SELECT entry_key FROM {$this->entries} WHERE bot_name=? AND chat_id=? AND vector_indexed=0 AND embedding IS NOT NULL AND active=1 LIMIT 100",$this->scope())->fetchAll(\PDO::FETCH_COLUMN);
        $entries=$this->byKeys($rows,PHP_INT_MAX);$valid=[];
        foreach($entries as $e){if($this->valid($e,PHP_INT_MAX))$valid[]=$e;
            else { $index->delete($this->bot,(string)$this->chat,[$e['entry_key']]);
                $this->query("UPDATE {$this->entries} SET active=0 WHERE bot_name=? AND chat_id=? AND entry_key=?",[...$this->scope(),$e['entry_key']]);
            }
        }
        $index->upsert($this->bot,(string)$this->chat,$valid);
        foreach($valid as $e)$this->query("UPDATE {$this->entries} SET vector_indexed=1 WHERE bot_name=? AND chat_id=? AND entry_key=?",[...$this->scope(),$e['entry_key']]);
        return ['upserted'=>count($valid),'deleted'=>count($deleted)];
    }
    public function forgetEntry(string $user,string $key,int $cutoff):bool
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $key)) return false;
        $entries=$this->byKeys([$key],$cutoff);$e=$entries[0]??null;
        if(!$e||!in_array($user,$e['participants'],true))return false;
        $this->resetCache();
        $this->db->beginTransaction();try{
            foreach($e['sources'] as $source)if(!$this->query("SELECT message_id FROM {$this->suppressedSources} WHERE bot_name=? AND chat_id=? AND message_id=?",[...$this->scope(),$source['message_id']])->fetchColumn())
                $this->query("INSERT INTO {$this->suppressedSources} (bot_name,chat_id,message_id) VALUES (?,?,?)",[...$this->scope(),$source['message_id']]);
            foreach([$this->deletes,$this->suppressed] as $table)if(!$this->query("SELECT entry_key FROM $table WHERE bot_name=? AND chat_id=? AND entry_key=?",[...$this->scope(),$key])->fetchColumn())
                $this->query("INSERT INTO $table (bot_name,chat_id,entry_key) VALUES (?,?,?)",[...$this->scope(),$key]);
            $this->query("DELETE FROM {$this->entries} WHERE bot_name=? AND chat_id=? AND entry_key=?",[...$this->scope(),$key]);$this->db->commit();return true;
        }catch(\Throwable $error){$this->db->rollBack();throw $error;}
    }
    public function forget(string $user,int $cutoff):void
    {
        $this->resetCache();
        $this->db->beginTransaction();try{
            $this->query("SELECT lane FROM {$this->cursors} WHERE bot_name=? AND chat_id=?".($this->db->getAttribute(\PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':''),$this->scope())->fetchAll();
            $old=$this->query("SELECT before_message_id FROM {$this->forget} WHERE bot_name=? AND chat_id=? AND user_id=?",[...$this->scope(),$user])->fetchColumn();
            if($old===false)$this->query("INSERT INTO {$this->forget} (bot_name,chat_id,user_id,before_message_id,created_at) VALUES (?,?,?,?,?)",[...$this->scope(),$user,$cutoff,date('Y-m-d H:i:s')]);
            else $this->query("UPDATE {$this->forget} SET before_message_id=? WHERE bot_name=? AND chat_id=? AND user_id=?",[max((int)$old,$cutoff),...$this->scope(),$user]);
            // Rebuild derived maps on read; affected snapshots must actually be removed, not just hidden.
            $rows=$this->query("SELECT id,entry_key,participants,sources FROM {$this->entries} WHERE bot_name=? AND chat_id=?",$this->scope())->fetchAll(\PDO::FETCH_ASSOC);
            foreach($rows as $r){$people=json_decode($r['participants'],true);$sources=json_decode($r['sources'],true);
                if(in_array($user,$people,true)||in_array($user,array_column($sources,'user_id'),true)){
                    if(!$this->query("SELECT entry_key FROM {$this->deletes} WHERE bot_name=? AND chat_id=? AND entry_key=?",[...$this->scope(),$r['entry_key']])->fetchColumn())
                        $this->query("INSERT INTO {$this->deletes} (bot_name,chat_id,entry_key) VALUES (?,?,?)",[...$this->scope(),$r['entry_key']]);
                    $this->query("DELETE FROM {$this->entries} WHERE bot_name=? AND chat_id=? AND id=?",[...$this->scope(),$r['id']]);
                }
            }
            $this->db->commit();
        }catch(\Throwable $e){$this->db->rollBack();throw $e;}
    }
}
