<?php
declare(strict_types=1);
namespace kirde\KobametalBot\Helpers;

/** One-off import into the original common tables; the application never uses source prefixes. */
final class SharedTableMerger
{
    private string $driver;
    private array $userIds=[];
    private array $idMaps=[];
    private const NATURAL_KEYS=['bot_users'=>['bot_name','user_id'],'bot_settings'=>['bot_name','user_id','setting'],'bot_state'=>['bot_name','state']];
    public function __construct(private \PDO $db){$db->setAttribute(\PDO::ATTR_ERRMODE,\PDO::ERRMODE_EXCEPTION);$this->driver=$db->getAttribute(\PDO::ATTR_DRIVER_NAME);}
    private function ident(string $s):string {if(!preg_match('/^[A-Za-z0-9_]+$/D',$s))throw new \InvalidArgumentException('Invalid table identifier');return '`'.$s.'`';}
    public function schema(string $table):array
    {
        if($this->driver==='mysql'){
            $cols=$this->db->query('SHOW COLUMNS FROM '.$this->ident($table))->fetchAll(\PDO::FETCH_ASSOC);$auto=null;$names=[];
            foreach($cols as $c){$names[]=$c['Field'];if(str_contains($c['Extra'],'auto_increment'))$auto=$c['Field'];}
            $keys=[];foreach($this->db->query('SHOW INDEX FROM '.$this->ident($table))->fetchAll(\PDO::FETCH_ASSOC) as $k)if(!$k['Non_unique'])$keys[$k['Key_name']][(int)$k['Seq_in_index']]=$k['Column_name'];
            foreach($keys as &$key){ksort($key);$key=array_values($key);}unset($key);
        }else{
            $cols=$this->db->query('PRAGMA table_info('.$this->ident($table).')')->fetchAll(\PDO::FETCH_ASSOC);$names=array_column($cols,'name');$auto=null;$keys=[];
            foreach($cols as $c)if($c['pk']){$keys['PRIMARY'][$c['pk']]=$c['name'];if(count(array_filter($cols,fn($x)=>(bool)$x['pk']))===1&&strtoupper($c['type'])==='INTEGER')$auto=$c['name'];}
            if(isset($keys['PRIMARY'])){$keys['PRIMARY']=array_values($keys['PRIMARY']);}
            foreach($this->db->query('PRAGMA index_list('.$this->ident($table).')')->fetchAll(\PDO::FETCH_ASSOC) as $k)if($k['unique'])$keys[$k['name']]=array_column($this->db->query('PRAGMA index_info('.$this->ident($k['name']).')')->fetchAll(\PDO::FETCH_ASSOC),'name');
        }
        return ['columns'=>$names,'auto'=>$auto,'keys'=>$keys];
    }
    private function key(string $suffix,array $schema):array
    {
        if(isset(self::NATURAL_KEYS[$suffix]))return self::NATURAL_KEYS[$suffix];
        $keys=array_filter($schema['keys'],fn($k)=>$k!==[$schema['auto']]);
        foreach($keys as $key)if(in_array('bot_name',$key,true))return $key;
        foreach($keys as $key)return $key;
        return array_values(array_diff($schema['columns'],array_filter([$schema['auto']])));
    }
    private function matching(string $table,array $row,array $key):array
    {
        $op=$this->driver==='mysql'?'<=>':'IS';$where=implode(' AND ',array_map(fn($k)=>$this->ident($k).' '.$op.' ?',$key));
        $q=$this->db->prepare('SELECT * FROM '.$this->ident($table).' WHERE '.$where);$q->execute(array_map(fn($k)=>$row[$k],$key));return $q->fetchAll(\PDO::FETCH_ASSOC);
    }
    private function comparable(array $row,array $cols):array {$r=[];foreach($cols as $c)$r[$c]=$row[$c]===null?null:(string)$row[$c];return $r;}
    /** Caller must fence application writers before applying. Existing auto IDs never change. */
    public function merge(string $targetPrefix,array $sources,array $tables):array
    {
        $this->ident($targetPrefix.'bot_messages');$own=!$this->db->inTransaction();if($own)$this->db->beginTransaction();$result=[];
        // Alerts reference users.id, so users always precede dependent imports.
        $priority=['bot_users'=>0,'bot_messages'=>1,'bot_ai_dialogs'=>2];
        usort($tables,fn($a,$b)=>(($priority[$a]??3)<=>($priority[$b]??3))?:strcmp($a,$b));
        try{
            foreach($sources as $source){
                $prefix=$source['prefix'];$owner=$source['bot_name'];if($prefix===$targetPrefix)continue;
                $this->ident($prefix.'bot_messages');$this->userIds[$prefix]=[];$this->idMaps[$prefix]=[];
                foreach($tables as $suffix){
                    $src=$prefix.$suffix;$dest=$targetPrefix.$suffix;$schema=$this->schema($dest);$old=$this->schema($src);
                    $missing=array_diff($old['columns'],$schema['columns']);if($missing)throw new \RuntimeException('Incompatible source columns');
                    $cols=array_values(array_diff($schema['columns'],array_filter([$schema['auto']])));$key=$this->key($suffix,$schema);$stats=['source_rows'=>0,'inserted'=>0,'updated'=>0,'identical'=>0,'verified'=>0];
                    // Side namespaces are small. Fetching before updates also permits source == target validation.
                    $rows=$this->db->query('SELECT * FROM '.$this->ident($src).($old['auto']!==null?' ORDER BY '.$this->ident($old['auto']):''))->fetchAll(\PDO::FETCH_ASSOC);
                    foreach($rows as $input){
                        $stats['source_rows']++;
                        if($suffix==='bot_schema_migrations'){
                            $target=$this->matching($dest,$input,['version']);
                            if(count($target)!==1 || $target[0]['version']!==$input['version'] ||
                                !MigrationChecksums::historiesMatch($input['version'],$target[0]['checksum'],$input['checksum'])){
                                throw new \RuntimeException('Migration history mismatch');
                            }
                            $stats['identical']++;$stats['verified']++;continue;
                        }
                        $row=$input;if(!array_key_exists('bot_name',$row)&&in_array('bot_name',$cols,true))$row['bot_name']=$owner;
                        if(isset($row['bot_name'])&&$row['bot_name']!==$owner)throw new \RuntimeException('Unexpected source bot identity');
                        if($suffix==='bot_alerts'){
                            $oldId=$row['bot_user_id'];if(!isset($this->userIds[$prefix][$oldId]))throw new \RuntimeException('Unmapped alert user');$row['bot_user_id']=$this->userIds[$prefix][$oldId];
                        }
                        if ($suffix === 'bot_memory_cursors' && in_array('row_cursor', $cols, true)) {
                            $row['row_cursor'] = $row['row_cursor'] ?? null;
                            if (in_array($row['lane'], ['backfill', 'live'], true)) {
                                // The new archive assigns its own insertion IDs. Only the boundary
                                // between consumed and pending rows must be preserved.
                                $map = $this->idMaps[$prefix]['bot_messages'] ?? [];
                                $floor = 0;
                                $ceiling = PHP_INT_MAX;
                                foreach ($map as $sourceId => $targetId) {
                                    if ($row['row_cursor'] === null || $sourceId <= $row['row_cursor']) {
                                        $floor = max($floor, (int)$targetId);
                                    } else {
                                        $ceiling = min($ceiling, (int)$targetId);
                                    }
                                }
                                if ($floor >= $ceiling) throw new \RuntimeException('Memory insertion order requires reconciliation');
                                $row['row_cursor'] = $floor;
                            }
                        }
                        if($suffix==='bot_ai_conversations'&&!empty($row['summarized_through_id'])){
                            $map=$this->idMaps[$prefix]['bot_ai_dialogs']??[];$cutoff=(int)$row['summarized_through_id'];$floor=[];$ceiling=[];
                            $last=-1;foreach($map as $mapped){if($mapped<=$last)throw new \RuntimeException('Dialog ordering requires explicit reconciliation');$last=$mapped;}
                            foreach($map as $prior=>$mapped){if($prior<=$cutoff)$floor[]=$mapped;else $ceiling[]=$mapped;}
                            $row['summarized_through_id']=$floor?max($floor):($ceiling?min($ceiling)-1:(int)$this->db->query('SELECT COALESCE(MAX(id),0) FROM '.$this->ident($targetPrefix.'bot_ai_dialogs'))->fetchColumn());
                        }
                        if($suffix==='bot_token_ledger'&&isset($row['reason'],$row['ref_id'])&&in_array($row['reason'],['CHAT_REWARD','REACTION_RECEIVED'],true)){
                            $map=$this->idMaps[$prefix]['bot_messages']??[];
                            if(isset($map[$row['ref_id']]))$row['ref_id']=$map[$row['ref_id']];
                            elseif($row['ref_id']!==null)throw new \RuntimeException('Unmapped ledger message reference');
                        }
                        foreach($cols as $c)if(!array_key_exists($c,$row))throw new \RuntimeException('Unmapped target column');
                        $matches=$this->matching($dest,$row,$key);$expected=$this->comparable($row,$cols);
                        if($matches){
                            foreach($matches as $match)if(isset($match['bot_name'])&&$match['bot_name']!==$owner)throw new \RuntimeException('Cross-bot unique-key collision');
                            $same=true;foreach($matches as $match)if($this->comparable($match,$cols)!==$expected)$same=false;
                            if($same)$stats['identical']++;
                            else{
                                if($suffix==='bot_token_ledger'){
                                    foreach($matches as $match){$a=$this->comparable($match,$cols);$b=$expected;unset($a['ref_id'],$b['ref_id']);if($a!==$b)throw new \RuntimeException('Conflicting immutable ledger event');}
                                }
                                $op=$this->driver==='mysql'?'<=>':'IS';$where=implode(' AND ',array_map(fn($k)=>$this->ident($k).' '.$op.' ?',$key));
                                $q=$this->db->prepare('UPDATE '.$this->ident($dest).' SET '.implode(',',array_map(fn($c)=>$this->ident($c).'=?',$cols)).' WHERE '.$where);
                                $q->execute(array_merge(array_map(fn($c)=>$row[$c],$cols),array_map(fn($c)=>$row[$c],$key)));$stats['updated']++;
                            }
                        }else{
                            $q=$this->db->prepare('INSERT INTO '.$this->ident($dest).' ('.implode(',',array_map(fn($c)=>$this->ident($c),$cols)).') VALUES ('.implode(',',array_fill(0,count($cols),'?')).')');$q->execute(array_map(fn($c)=>$row[$c],$cols));$stats['inserted']++;
                        }
                        $check=$this->matching($dest,$row,$key);if(!$check)throw new \RuntimeException('Imported row missing');
                        foreach($check as $match)if($this->comparable($match,$cols)!==$expected)throw new \RuntimeException('Imported row differs');
                        if($schema['auto']!==null){
                            $mapped=min(array_column($check,$schema['auto']));$this->idMaps[$prefix][$suffix][$input[$old['auto']]]=$mapped;
                            if($suffix==='bot_users')$this->userIds[$prefix][$input['id']]=$mapped;
                        }
                        $stats['verified']++;
                    }
                    $result[$prefix][$suffix]=$stats;
                }
            }
            if($own)$this->db->commit();return $result;
        }catch(\Throwable $e){if($own&&$this->db->inTransaction())$this->db->rollBack();throw $e;}
    }
}
