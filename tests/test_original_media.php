<?php

declare(strict_types=1);

require_once __DIR__ . '/../Helpers/OriginalMediaRepository.php';
require_once __DIR__ . '/../Bot.php';
require_once __DIR__ . '/../IncomingMessage.php';
require_once __DIR__ . '/../Modules/Module.php';
require_once __DIR__ . '/../Modules/ImageFileModule.php';

use kirde\KobametalBot\Bot;
use kirde\KobametalBot\Helpers\OriginalMediaRepository;
use kirde\KobametalBot\IncomingMessage;
use kirde\KobametalBot\Modules\ImageFileModule;

final class OriginalMediaTestBot extends Bot
{
    public ?array $original = null;
    public array $documents = [];
    public array $messages = [];

    public function __construct()
    {
    }

    public function findOriginalImage(int $messageId): ?array
    {
        return $messageId === 42 ? $this->original : null;
    }

    public function sendDocument($path, $param = [])
    {
        $this->documents[] = [$path, $param];
        return ['ok' => true];
    }

    public function sendMessage($text, $param = [])
    {
        $this->messages[] = [$text, $param];
        return ['ok' => true];
    }
}

$root = sys_get_temp_dir() . '/koba-original-media-' . bin2hex(random_bytes(5));
$generated = $root . '/images/generated';
$downloaded = $root . '/images/downloaded/images';
mkdir($generated, 0770, true);
mkdir($downloaded, 0770, true);

$png = $generated . '/ai.png';
$jpg = $downloaded . '/ig.jpg';
file_put_contents($png, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='));
file_put_contents($jpg, base64_decode('/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////2wBDAf//////////////////////////////////////////////////////////////////////////////////////wAARCAABAAEDASIAAhEBAxEB/8QAFQABAQAAAAAAAAAAAAAAAAAAAAf/xAAUEAEAAAAAAAAAAAAAAAAAAAAA/9oADAMBAAIQAxAAAAF//8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABBQJ//8QAFBEBAAAAAAAAAAAAAAAAAAAAAP/aAAgBAwEBPwF//8QAFBEBAAAAAAAAAAAAAAAAAAAAAP/aAAgBAgEBPwF//8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQAGPwJ//8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPyF//9oADAMBAAIAAwAAABD/xAAUEQEAAAAAAAAAAAAAAAAAAAAA/9oACAEDAQE/EH//xAAUEQEAAAAAAAAAAAAAAAAAAAAA/9oACAECAQE/EH//xAAUEAEAAAAAAAAAAAAAAAAAAAAA/9oACAEBAAE/EH//2Q=='));

$pdo = (new ReflectionClass(PDO::class))->newInstanceWithoutConstructor();
$repository = new OriginalMediaRepository($pdo, '', $root);
$pngMetadata = $repository->metadata($png);
$jpgMetadata = $repository->metadata($jpg);
$basenameIndex = $repository->buildManagedImageBasenameIndex();
$relocatedPng = $repository->resolveBackfillPath($root . '/images/ai.png', $basenameIndex);
$directJpg = $repository->resolveBackfillPath($jpg, $basenameIndex);

$duplicatePng = $downloaded . '/ai.png';
copy($png, $duplicatePng);
$ambiguousIndex = $repository->buildManagedImageBasenameIndex();
$ambiguousPng = $repository->resolveBackfillPath($root . '/images/ai.png', $ambiguousIndex);

$bot = new OriginalMediaTestBot();
$bot->original = [
    'path' => $png,
    'original_name' => 'ai.png',
    'mime_type' => 'image/png',
    'file_size' => filesize($png),
    'sha256' => hash_file('sha256', $png),
    'source_kind' => 'ai_generated',
];
$incoming = (new ReflectionClass(IncomingMessage::class))->newInstanceWithoutConstructor();
$incoming->data = ['message' => ['reply_to_message' => ['message_id' => 42]]];
(new ImageFileModule($bot))->handle($incoming, []);

$assertions = [
    'generated PNG is accepted' =>
        $pngMetadata !== null &&
        $pngMetadata['source_path'] === 'images/generated/ai.png' &&
        $pngMetadata['mime_type'] === 'image/png',
    'downloaded JPG is accepted' =>
        $jpgMetadata !== null &&
        $jpgMetadata['source_path'] === 'images/downloaded/images/ig.jpg' &&
        $jpgMetadata['mime_type'] === 'image/jpeg',
    'files outside managed image storage are rejected' =>
        $repository->metadata(__FILE__) === null,
    'legacy path resolves to a unique relocated original' =>
        $relocatedPng['status'] === 'relocated' && $relocatedPng['path'] === $png,
    'existing managed path is resolved directly' =>
        $directJpg['status'] === 'direct' && $directJpg['path'] === $jpg,
    'ambiguous relocated basename is rejected' =>
        $ambiguousPng === ['status' => 'ambiguous', 'path' => null],
    'source kinds are inferred' =>
        OriginalMediaRepository::inferSourceKind($png) === 'ai_generated' &&
        OriginalMediaRepository::inferSourceKind($downloaded . '/post_0.jpg') === 'instagram' &&
        OriginalMediaRepository::inferSourceKind($generated . '/meme_1.png') === 'meme' &&
        OriginalMediaRepository::inferSourceKind($generated . '/1_edit_openai.png') === 'ai_edited',
    '/if command module is registered by convention' =>
        str_contains(file_get_contents(__DIR__ . '/../Modules/ImageFileModule.php'), "return ['/if'];"),
    'sendPhoto records Telegram response mapping' =>
        str_contains(file_get_contents(__DIR__ . '/../Bot.php'), '$this->rememberOriginalImage('),
    'sendDocument preserves original filename' =>
        str_contains(file_get_contents(__DIR__ . '/../Bot.php'), "\$param['filename'] ?? basename"),
    '/if sends the mapped original as a document replying to the image' =>
        $bot->documents === [[
            $png,
            [
                'reply_to_message_id' => 42,
                'filename' => 'ai.png',
                'mime_type' => 'image/png',
            ],
        ]] && $bot->messages === [],
];

foreach ($assertions as $description => $passed) {
    if (!$passed) {
        fwrite(STDERR, "FAIL: {$description}\n");
        exit(1);
    }
    echo "PASS: {$description}\n";
}

unlink($png);
unlink($jpg);
unlink($duplicatePng);
rmdir($generated);
rmdir($downloaded);
rmdir(dirname($downloaded));
rmdir(dirname(dirname($downloaded)));
rmdir($root);
