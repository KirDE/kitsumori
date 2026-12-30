<?php

declare(strict_types=1);

use kirde\KobametalBot\Helpers\{MusicCatalogue, MusicCatalogueSync};

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__).'/vendor/autoload.php';

function checkScan(bool $pass, string $test): void
{
    if (!$pass) throw new RuntimeException($test);
}

function silence(string $path): void
{
    $format = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    $process = proc_open(['ffmpeg','-nostdin','-loglevel','error','-f','lavfi','-i','anullsrc=r=44100:cl=stereo',
        '-t','1','-c:a',$format === 'mp3' ? 'libmp3lame' : 'flac','-f',$format,$path], [], $pipes);
    checkScan(is_resource($process) && proc_close($process) === 0, 'Cannot create silent audio fixture');
}

$dir = sys_get_temp_dir().'/sync-'.bin2hex(random_bytes(6));
$root = $dir.'/songs';
$previous = getenv('BOT_PLATFORM_CONFIG_FILE');
$now = time();
try {
    mkdir($root.'/Live/Evening/CD2',0700,true);
    mkdir($root.'/.staging',0700);
    mkdir($dir.'/outside',0700);
    file_put_contents($dir.'/registry.php', '<?php return '.var_export(['runtimeRoot'=>$dir],true).';');
    putenv('BOT_PLATFORM_CONFIG_FILE='.$dir.'/registry.php');
    silence($root.'/01. Dawn.MP3');
    silence($root.'/Live/Evening/CD2/02. Dawn.FLAC');
    foreach (['Curated.mp3', '03. dawn.mp3', '04. 空_色.mp3', '05. Белая_ночь.mp3', '.hidden.mp3', '.staging/secret.mp3',
        'Pending.mp3','not-a-track.txt','WrongFormat.flac','../outside/Other.mp3'] as $name) {
        copy($root.'/01. Dawn.MP3', $root.'/'.$name);
    }
    file_put_contents($root.'/Broken.mp3', 'invalid');
    touch($root.'/Empty.flac');
    if (PHP_OS_FAMILY !== 'Windows') {
        symlink($dir.'/outside',$root.'/linked');
        symlink($dir.'/outside/Other.mp3',$root.'/link.mp3');
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS)) as $file) {
        if (!$file->isLink()) touch($file->getPathname(), $now - 120);
    }
    touch($dir.'/outside/Other.mp3',$now-120);
    touch($root.'/Pending.mp3',$now-15);
    $firstId = 't-'.substr(hash('sha256','01. Dawn.MP3'),0,12);
    $existing = [
        ['id'=>$firstId, 'asset'=>'Curated.mp3', 'title'=>'Curated name'],
        ['id'=>'absent', 'asset'=>'Missing.mp3', 'title'=>'Kept for later'],
    ];
    $new = MusicCatalogueSync::additions($dir,$existing,$now);
    checkScan(array_column($new,'asset') === ['01. Dawn.MP3','03. dawn.mp3','04. 空_色.mp3','05. Белая_ночь.mp3','Live/Evening/CD2/02. Dawn.FLAC'],
        'Import settled MP3 and FLAC only, including subdirectories and Unicode');
    checkScan($new[0]['title']==='Dawn' && $new[0]['id']!==$firstId && $new[2]['title']==='空 色'
        && $new[3]['title']==='Белая ночь' && str_contains($new[4]['title'],'Evening') && str_contains($new[4]['title'],'CD2'),
        'Clean track numbers, retain live versions, avoid operator ID collisions');
    $songs = array_merge($existing, $new);
    $catalogue = MusicCatalogue::resolve(['songs'=>$songs]);
    checkScan(count($catalogue->candidates())===6 && $catalogue->choose('Curated name')['id']===$firstId,
        'Manual titles survive and unavailable files stay out of playback');
    foreach ($new as $song) {
        checkScan($catalogue->choose($song['title']) === $catalogue->byId($song['id'])
            && $catalogue->byId($song['id'])['path']===$root.'/'.$song['asset'], 'Each title selects its own file');
    }
    checkScan(MusicCatalogueSync::additions($dir,$songs,$now)===[], 'Unchanged catalogue produces no edits');
    $later = MusicCatalogueSync::additions($dir,$songs,$now+60);
    checkScan(array_column($later,'asset')===['Pending.mp3'], 'Next scan picks up the completed upload');
    checkScan(!MusicCatalogueSync::structured(['Title only']), 'Reject implicit conversion of legacy titles');
    echo "music_catalogue_sync=passed\n";
} finally {
    putenv($previous === false ? 'BOT_PLATFORM_CONFIG_FILE' : 'BOT_PLATFORM_CONFIG_FILE='.$previous);
    if (is_dir($dir)) {
        $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir,FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            if ($item->isLink() || !$item->isDir()) unlink($item->getPathname());
            else rmdir($item->getPathname());
        }
        rmdir($dir);
    }
}
