<?php
declare(strict_types=1);

namespace kirde\KobametalBot\Helpers;

/** Explicit CLI activation after deployment. Never modifies legacy permissions. */
final class ChatAiConfig
{
    public static function install(string $path, array $solIds, string $backupDirectory, string $expectedFingerprint): string
    {
        $handle = fopen($path.'.chat-ai.lock','c');
        if ($handle===false || !flock($handle, LOCK_EX)) { throw new \RuntimeException('Cannot lock configuration'); }
        @chmod($path.'.chat-ai.lock',0600);
        try {
            $config = include $path;
            if (!is_array($config)) { throw new \RuntimeException('Invalid configuration'); }
            $policy = ['version'=>1,'enabled'=>true,'sol_chat_ids'=>array_values($solIds)];
            ChatAiPolicy::resolve(['chatAiPolicy'=>$policy],1);
            if (isset($config['chatAiPolicy'])) {
                if ($config['chatAiPolicy']!==$policy) { throw new \RuntimeException('Existing policy differs; refusing to reclassify chats'); }
                return 'already_configured';
            }
            if (hash('sha256',serialize($config))!==$expectedFingerprint) { throw new \RuntimeException('Configuration changed since snapshot'); }
            $source=file_get_contents($path);$offset=0;$return=false;$insertion=null;
            foreach(token_get_all($source) as $token){
                $text=is_array($token)?$token[1]:$token;
                if(is_array($token)&&$token[0]===T_RETURN){$return=true;}
                elseif($return && !(is_array($token)&&in_array($token[0],[T_WHITESPACE,T_COMMENT,T_DOC_COMMENT],true))){
                    if($token!=='['){throw new \RuntimeException('Expected literal config array');}
                    $insertion=$offset+1;break;
                }
                $offset+=strlen($text);
            }
            if($insertion===null){throw new \RuntimeException('Configuration return not found');}
            $updated=substr($source,0,$insertion)."\n    'chatAiPolicy' => ".var_export($policy,true).",\n".substr($source,$insertion);
            if(!is_dir($backupDirectory)&&!mkdir($backupDirectory,0700,true)){throw new \RuntimeException('Cannot create backup directory');}
            chmod($backupDirectory,0700);
            $backup=$backupDirectory.'/config-'.hash('sha256',$source).'.php';
            $temporary=$path.'.'.bin2hex(random_bytes(8)).'.php';$mask=umask(0077);
            try{
                if(!is_file($backup)&&file_put_contents($backup,$source,LOCK_EX)===false){throw new \RuntimeException('Cannot back up config');}
                chmod($backup,0600);
                if(file_put_contents($temporary,$updated,LOCK_EX)===false){throw new \RuntimeException('Cannot stage config');}
                chmod($temporary,0600);$candidate=include $temporary;
                if($candidate!==['chatAiPolicy'=>$policy]+$config){throw new \RuntimeException('Unrelated configuration changed');}
                if(file_get_contents($path)!==$source){throw new \RuntimeException('Concurrent configuration change');}
                if(!rename($temporary,$path)){throw new \RuntimeException('Cannot publish config');}
                if(function_exists('opcache_invalidate')){opcache_invalidate($path,true);}
            }finally{if(is_file($temporary)){unlink($temporary);}umask($mask);}
            return 'configured';
        }finally{flock($handle,LOCK_UN);fclose($handle);}
    }
}
