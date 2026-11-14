<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require __DIR__.'/vendor/autoload.php';
$p=kirde\KobametalBot\Helpers\PlatformDeployment::read();if($p['version']!==2)throw new RuntimeException('Unified configuration required');
$marker='# bot-engine-platform';
$command='* * * * * BOT_PLATFORM_CONFIG_FILE='.escapeshellarg($p['_registryFile']).' '.escapeshellarg(PHP_BINARY).' '.escapeshellarg(__DIR__.'/cli_platform.php').' --tick >> '.escapeshellarg($p['shared']['runtimeRoot'].'/logs/platform-tick.log').' 2>&1 '.$marker;
exec('crontab -l 2>/dev/null',$lines,$status);if(!in_array($status,[0,1],true))throw new RuntimeException('Cannot read cron');
$lines=array_values(array_filter($lines,fn($line)=>!str_ends_with(trim($line),$marker)));$lines[]=$command;$body=implode(PHP_EOL,$lines).PHP_EOL;
$proc=proc_open(['crontab','-'],[['pipe','r'],['pipe','w'],['pipe','w']],$pipes);if(!is_resource($proc))throw new RuntimeException('Cannot write cron');fwrite($pipes[0],$body);fclose($pipes[0]);fclose($pipes[1]);fclose($pipes[2]);if(proc_close($proc)!==0)throw new RuntimeException('Cron failed');
exec('crontab -l',$after,$rc);if($rc!==0||implode(PHP_EOL,$after).PHP_EOL!==$body)throw new RuntimeException('Cron verification failed');echo 'platform_cron=verified'.PHP_EOL;
