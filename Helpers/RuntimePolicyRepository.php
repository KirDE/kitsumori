<?php
declare(strict_types=1);
namespace kirde\KobametalBot\Helpers;
require_once __DIR__.'/RuntimePolicy.php';

/** Bot scope uses chat_id=0; destination scope overrides only explicit fields. */
final class RuntimePolicyRepository
{
    private array $catalogue;
    private ?int $platformRevision;
    public function __construct(private \PDO $pdo,private string $prefix,private string $botName,#[\SensitiveParameter] array $config = [])
    {
        $this->catalogue = array_intersect_key($config, array_flip(['aiModelCatalogue','allowedAiModels','aiDefaultModel','aiStandardModel']));
        $this->platformRevision = $config['_platformRevision'] ?? null;
        if(!preg_match('/^[A-Za-z0-9_]*$/',$prefix))throw new \InvalidArgumentException('Invalid prefix');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE,\PDO::ERRMODE_EXCEPTION);
    }
    private function table(string $suffix):string {return '`'.$this->prefix.'bot_runtime_settings'.$suffix.'`';}
    private function query(string $sql,array $args=[]):\PDOStatement {$q=$this->pdo->prepare($sql);$q->execute($args);return $q;}
    public function get(int $chatId):?array
    {
        $row = $this->readRow($chatId);
        if ($row) RuntimePolicy::validate($row['settings'], $chatId === 0, $this->catalogue);
        return $row;
    }

    /** A retired choice can be replaced without admitting it to live policy resolution. */
    public function setModel(int $chatId, string $model, int $actor, int $revision): bool
    {
        $settings = $this->readRow($chatId)['settings'] ?? [];
        $settings['ai']['model'] = (new AiModelCatalogue($this->catalogue))->select($model);
        return $this->write($chatId, $settings, $actor, $revision);
    }

    private function readRow(int $chatId): ?array
    {
        $row=$this->query('SELECT config_json,revision FROM '.$this->table('').' WHERE bot_name=? AND chat_id=?',[$this->botName,$chatId])->fetch(\PDO::FETCH_ASSOC);
        if(!$row)return null;
        $settings=json_decode($row['config_json'],true,32,JSON_THROW_ON_ERROR);
        if(!is_array($settings))throw new \RuntimeException('Invalid database policy');
        return ['settings'=>$settings,'revision'=>(int)$row['revision']];
    }
    public function all():array
    {
        $rows=$this->query('SELECT chat_id FROM '.$this->table('').' WHERE bot_name=?',[$this->botName])->fetchAll(\PDO::FETCH_COLUMN);$out=[];
        foreach($rows as $id){$out[(int)$id]=$this->get((int)$id)['settings'];}
        if(!isset($out[0]))throw new \RuntimeException('Database runtime policy has not been initialized');
        foreach($out as $id=>$settings){RuntimePolicy::validate(RuntimePolicy::merge($out[0],$settings),true,$this->catalogue);}
        return $out;
    }
    public function write(int $chatId,array $settings,int $actorId,int $revision):bool
    {
        // Only the first bot-wide policy can be seeded by the platform. The
        // locked revision check below also fences two simultaneous first loads.
        $systemSeed=$actorId===0 && $chatId===0 && $revision===0;
        if(($actorId<=0&&!$systemSeed)||$revision<0)throw new \InvalidArgumentException('Invalid policy writer');
        RuntimePolicy::validate($settings,$chatId===0,$this->catalogue);
        $mysql=$this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME)==='mysql';
        $this->pdo->beginTransaction();
        try {
            // Use the same lock order as catalogue retirement. A stale snapshot
            // must never publish an override after its model has been removed.
            if ($this->platformRevision !== null) {
                require_once __DIR__.'/PlatformSettingsStore.php';
                if (!PlatformSettingsStore::lockRevision($this->pdo, $this->prefix, $this->platformRevision)) {
                    $this->pdo->rollBack();
                    return false;
                }
            }
            // Serialize all scope changes on the default row to validate the merged policy atomically.
            $suffix=$mysql?' ON DUPLICATE KEY UPDATE bot_name=bot_name':' ON CONFLICT DO NOTHING';
            $this->query('INSERT INTO '.$this->table('')." (bot_name,chat_id,config_json) VALUES (?,0,'{}')".$suffix,[$this->botName]);
            $this->query('SELECT revision FROM '.$this->table('').' WHERE bot_name=? AND chat_id=0'.($mysql?' FOR UPDATE':''),[$this->botName]);
            $row=$this->query('SELECT config_json,revision FROM '.$this->table('').' WHERE bot_name=? AND chat_id=?',[$this->botName,$chatId])->fetch(\PDO::FETCH_ASSOC);
            $old=$row?json_decode($row['config_json'],true,32,JSON_THROW_ON_ERROR):[];
            if((int)($row['revision']??0)!==$revision){$this->pdo->rollBack();return false;}
            $base=$chatId===0?$settings:$this->get(0)['settings'];
            RuntimePolicy::validate(RuntimePolicy::merge($base,$settings),true,$this->catalogue);
            if($chatId===0){
                $others=$this->query('SELECT config_json FROM '.$this->table('').' WHERE bot_name=? AND chat_id<>0',[$this->botName])->fetchAll(\PDO::FETCH_COLUMN);
                foreach($others as $json){RuntimePolicy::validate(RuntimePolicy::merge($settings,json_decode($json,true,32,JSON_THROW_ON_ERROR)),true,$this->catalogue);}
            }
            $json=json_encode($settings,JSON_THROW_ON_ERROR);$now=time();
            if(!$row){$this->query('INSERT INTO '.$this->table('')." (bot_name,chat_id,config_json) VALUES (?,?,'{}')",[$this->botName,$chatId]);}
            $q=$this->query('UPDATE '.$this->table('').' SET config_json=?,revision=revision+1,updated_by=?,updated_at=? WHERE bot_name=? AND chat_id=? AND revision=?',[$json,$actorId,$now,$this->botName,$chatId,$revision]);
            if($q->rowCount()!==1)throw new \RuntimeException('Concurrent policy change');
            $this->query('INSERT INTO '.$this->table('_audit').' (bot_name,chat_id,revision,old_json,new_json,actor_id,changed_at) VALUES (?,?,?,?,?,?,?)',[$this->botName,$chatId,$revision+1,json_encode($old,JSON_THROW_ON_ERROR),$json,$actorId,$now]);
            $this->pdo->commit();return true;
        }catch(\Throwable $e){if($this->pdo->inTransaction())$this->pdo->rollBack();throw $e;}
    }
}
