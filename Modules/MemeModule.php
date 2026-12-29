<?php

namespace kirde\KobametalBot\Modules;

use kirde\KobametalBot\IncomingMessage;
use kirde\KobametalBot\Helpers\BotProfile;

class MemeModule extends Module
{
    private const DRAFT_PREFIX = 'meme_pending_v2_';
    private const DRAFT_TTL = 7 * 86400;

    public function getName(): string
    {
        return 'meme';
    }

    public function getCommands(): array
    {
        return ['/meme'];
    }

    public function getDescription(): string
    {
        return $this->bot->t('help.meme');
    }

    public function shouldHandle(IncomingMessage $message): bool
    {
        // No step-by-step wizard wizard is implemented per user's feedback.
        return false;
    }

    public function handle(IncomingMessage $message, array $params): void
    {
        if (!$this->bot->chatAiPolicy()['images']) {
            $this->bot->sendMessage($this->bot->t('common.ai_images_disabled'), ['reply'=>true]);
            return;
        }
        $userId = $message->data['message']['from']['id'] ?? null;
        if (!$userId) {
            return;
        }

        $text = trim($message->data['message']['text'] ?? $message->data['message']['caption'] ?? '');
        $commandText = '';
        if (preg_match('/^\/\w+(?:@\w+)?\s*(.*)$/is', $text, $matches)) {
            $commandText = trim($matches[1]);
        }

        // Detect if user supplied separators (Direct Mode)
        if ($commandText !== '' && (strpos($commandText, '|') !== false || strpos($commandText, "\n") !== false)) {
            $this->handleDirectMode($commandText);
        } elseif ($this->requireAiText()) {
            $this->handleAiMode($commandText, $userId, $message->data['message']);
        }
    }

    /**
     * Parse separators and render the meme directly.
     */
    private function handleDirectMode(string $commandText): void
    {
        $parts = [];
        if (strpos($commandText, '|') !== false) {
            $parts = array_map('trim', explode('|', $commandText));
        } else {
            $parts = array_map('trim', explode("\n", $commandText));
        }

        $p1 = $parts[0] ?? '';
        $p2 = $parts[1] ?? '';
        $p3 = '';
        $p4 = '';

        if (count($parts) === 3) {
            // With three lines the third panel is silent.
            $p4 = $parts[2];
        } elseif (count($parts) >= 4) {
            $p3 = $parts[2];
            $p4 = $parts[3];
        }

        $this->renderAndSendMeme($p1, $p2, $p3, $p4);
    }

    /**
     * Call AI to draft meme text based on prompt.
     */
    private function handleAiMode(string $commandText, int $userId, array $message): void
    {
        $aiModule = $this->bot->getModule('ai');
        if (!$aiModule) {
            $this->bot->sendMessage($this->bot->t('common.ai_unavailable'), ['reply' => true]);
            return;
        }

        $profile = $this->bot->themeProfile();
        $prompt = $commandText !== '' ? $commandText
            : BotProfile::choice($profile, 'meme_default', 'Invent a funny everyday misunderstanding.');
        $systemPrompt = BotProfile::choice($profile, 'meme',
            'Write a short four-panel meme in the language of the request. The first speaker shares a plan, '
            . 'the second asks a hopeful question, the first is silent, and the second repeats the question with doubt.');
        $systemPrompt .= ' Output only JSON with string fields "panel1", "panel2" and "panel4".';

        $response = $aiModule->query($prompt, $systemPrompt);
        $cleanResponse = trim($response);
        if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/is', $cleanResponse, $m)) {
            $cleanResponse = $m[1];
        }
        $data = json_decode($cleanResponse, true);

        if (!$data || empty($data['panel1'])) {
            $this->bot->sendMessage($this->bot->t('meme.failed'), ['reply' => true, 'parse_mode' => 'html']);
            return;
        }

        $p1 = $data['panel1'];
        $p2 = $data['panel2'] ?? '';
        $p4 = $data['panel4'] ?? '';

        if ($commandText === '') {
            $this->renderAndSendMeme($p1, $p2, '', $p4);
            return;
        }

        // A timestamp first lets us prune abandoned drafts using the (bot_name, state) index.
        $now = time();
        $this->bot->db->delete('bot_state', [
            'bot_name' => $this->bot->botName,
            'state[<>]' => [self::DRAFT_PREFIX, self::DRAFT_PREFIX . ($now - self::DRAFT_TTL)],
        ]);
        $draftId = $now . '-' . bin2hex(random_bytes(8));
        $this->bot->setState(self::draftKey($draftId, $userId, $message), json_encode([
            'panel1' => $p1,
            'panel2' => $p2,
            'panel4' => $p4,
            'originalPrompt' => $commandText,
        ], JSON_THROW_ON_ERROR));

        $previewTitle = $commandText === '' ? $this->bot->t('meme.random') : $this->bot->t('meme.suggested');
        $previewText = $previewTitle . "\n\n" .
                       $this->bot->t('meme.panel1') . htmlspecialchars($p1) . "\n" .
                       $this->bot->t('meme.panel2') . htmlspecialchars($p2) . "\n" .
                       $this->bot->t('meme.panel4') . htmlspecialchars($p4) . "\n\n" .
                       $this->bot->t('meme.hint');

        $target = $userId . '|' . $draftId;
        $keyboard = [
            'inline_keyboard' => [
                [
                    ['text' => $this->bot->t('meme.create'), 'callback_data' => 'meme_ai_gen|' . $target],
                    ['text' => $this->bot->t('meme.another'), 'callback_data' => 'meme_ai_regen|' . $target]
                ],
                [
                    ['text' => $this->bot->t('meme.cancel'), 'callback_data' => 'meme_cancel|' . $target]
                ]
            ]
        ];

        $this->bot->sendMessage($previewText, [
            'reply' => true,
            'parse_mode' => 'html',
            'reply_markup' => json_encode($keyboard)
        ]);
    }

    private static function draftKey(string $draftId, int $userId, array $message): string
    {
        $topic = !empty($message['is_topic_message']) ? (int)($message['message_thread_id'] ?? 0) : 0;
        return self::DRAFT_PREFIX . $draftId . '_' . $userId . '_' . (int)$message['chat']['id'] . '_' . $topic;
    }

    /**
     * Handle callback queries from inline buttons.
     */
    public function handleCallback(string $callbackData, array $callbackQuery): bool
    {
        if (strpos($callbackData, 'meme_ai_gen|') !== 0 &&
            strpos($callbackData, 'meme_ai_regen|') !== 0 &&
            strpos($callbackData, 'meme_cancel|') !== 0) {
            return false;
        }

        $parts = explode('|', $callbackData);
        $action = $parts[0];
        $userId = (int)($callbackQuery['from']['id'] ?? 0);

        if ($userId <= 0 || (string)$userId !== ($parts[1] ?? '')) {
            $this->bot->answerCallbackQuery($callbackQuery['id'], $this->bot->t('meme.owner_only'), true);
            return true;
        }

        $message = $callbackQuery['message'] ?? [];
        $msgId = $message['message_id'] ?? null;
        $chatId = (int)($message['chat']['id'] ?? 0);

        if ($action !== 'meme_cancel' && !$this->bot->chatAiPolicy($chatId)['images']) {
            $this->bot->answerCallbackQuery($callbackQuery['id'], $this->bot->t('common.ai_images_disabled', [], $chatId), true);
            return true;
        }

        // A legacy user-only button cannot identify the preview it belongs to.
        $draftId = $parts[2] ?? '';
        if (!$msgId || !$chatId || $chatId !== (int)$this->bot->chatId || count($parts) !== 3
            || !preg_match('/^([0-9]{10})-[a-f0-9]{16}$/D', $draftId, $matches)) {
            $this->bot->answerCallbackQuery($callbackQuery['id'], $this->bot->t('meme.expired'), true);
            return true;
        }

        $state = self::draftKey($draftId, $userId, $message);
        $expired = (int)$matches[1] < time() - self::DRAFT_TTL;
        $data = ($expired || $action === 'meme_cancel') ? [] : json_decode((string)$this->bot->getState($state), true);
        // Only the winner of concurrent clicks may draw, cancel or regenerate the draft.
        $deleted = $this->bot->db->delete('bot_state', ['bot_name' => $this->bot->botName, 'state' => $state]);
        if ($expired || !is_array($data) || !$deleted || $deleted->rowCount() !== 1) {
            $this->bot->answerCallbackQuery($callbackQuery['id'], $this->bot->t($expired ? 'meme.too_old' : 'meme.expired'), true);
            return true;
        }

        $this->bot->answerCallbackQuery($callbackQuery['id']);
        if ($action === 'meme_cancel') {
            $this->bot->editMessageText($chatId, $msgId, $this->bot->t('meme.cancelled'));
            return true;
        }

        $this->bot->messageId = $message['reply_to_message']['message_id'] ?? $this->bot->messageId;
        if ($action === 'meme_ai_regen') {
            $this->bot->editMessageText($chatId, $msgId, $this->bot->t('meme.generating'));
            $this->handleAiMode($data['originalPrompt'], $userId, $message);
        } else {
            $this->bot->editMessageText($chatId, $msgId, $this->bot->t('meme.drawing'));
            $this->renderAndSendMeme($data['panel1'], $data['panel2'], '', $data['panel4']);
        }
        $this->bot->deleteMessage($chatId, $msgId);
        return true;
    }

    /**
     * Load image template, draw panels, save and send photo.
     */
    protected function renderAndSendMeme(string $p1, string $p2, string $p3, string $p4): void
    {
        if (!$this->ensureFontExists()) {
            $this->bot->sendMessage($this->bot->t('meme.font_failed'), ['reply' => true]);
            return;
        }

        $fontPath = __DIR__ . '/../assets/Roboto-Bold.ttf';
        $image = !empty($this->bot->themeProfile()['legacy_meme_template'])
            ? @imagecreatefrompng(__DIR__ . '/../assets/anakin-padme.png')
            : self::neutralTemplate();
        if (!$image) {
            $this->bot->sendMessage($this->bot->t('meme.template_failed'), ['reply' => true]);
            return;
        }

        // Both templates use the same four caption regions.
        $this->drawTextWithOutline($image, $p1, 36, 421, 760, $fontPath, 800, 200);
        $this->drawTextWithOutline($image, $p2, 36, 1263, 760, $fontPath, 800, 200);
        $this->drawTextWithOutline($image, $p3, 36, 421, 1590, $fontPath, 800, 200);
        $this->drawTextWithOutline($image, $p4, 36, 1263, 1590, $fontPath, 800, 200);

        $tempPath = tempnam(\kirde\KobametalBot\Helpers\RuntimeConfig::path('temp',sys_get_temp_dir()), 'koba-meme-');
        if ($tempPath === false) {
            $this->bot->sendMessage($this->bot->t('meme.temp_failed'), ['reply' => true]);
            imagedestroy($image);
            return;
        }

        imagepng($image, $tempPath);
        imagedestroy($image);

        if (class_exists('kirde\\KobametalBot\\Helpers\\ImageHelper')) {
            \kirde\KobametalBot\Helpers\ImageHelper::addWatermark($tempPath);
        }

        $storedPath = \kirde\KobametalBot\Helpers\MediaStorage::storeGeneratedImage(
            'meme_' . time() . '_' . bin2hex(random_bytes(4)) . '.png',
            (string)file_get_contents($tempPath)
        );
        @unlink($tempPath);
        $this->bot->sendPhoto($storedPath, ['reply' => true, 'source_kind' => 'meme']);
    }

    /** Two speakers. Repeat the scene with a grin and a worried expression. */
    private static function neutralTemplate(): \GdImage
    {
        $image = imagecreatetruecolor(1684, 1660);
        $ink = 0x142034;
        imagefill($image, 0, 0, $ink);
        imageantialias($image, true);
        imagesetthickness($image, 16);
        for ($panel = 0; $panel < 4; ++$panel) {
            $right = $panel % 2;
            $x = 421 + $right * 842;
            $y = 290 + intdiv($panel, 2) * 830;
            imagefilledrectangle($image, $x - 414, $y - 283, $x + 414, $y + 533, $right ? 0x543d67 : 0x244657);
            imagefilledellipse($image, $x, $y, 410, 410, $right ? 0xffb5ba : 0xffcf73);
            $x += $right ? -45 : 45;
            foreach ([-58, 58] as $offset) {
                imagefilledellipse($image, $x + $offset, $y - 30, 32, 54, $ink);
            }
            if ($panel === 3) {
                imagearc($image, $x, $y + 105, 150, 100, 195, 345, $ink);
            } elseif ($panel === 1) {
                imagefilledellipse($image, $x, $y + 70, 50, 64, $ink);
            } else {
                imagearc($image, $x, $y + 30, $panel === 2 ? 200 : 120, 110, 10, 170, $ink);
            }
        }
        return $image;
    }

    /**
     * Draw wrapped, auto-shrunk white text with 2px black outline.
     */
    private function drawTextWithOutline($image, string $text, int $fontSize, int $centerX, int $bottomY, string $fontFile, int $maxWidth, int $maxHeight): void
    {
        if ($text === '') {
            return;
        }

        $white = imagecolorallocate($image, 255, 255, 255);
        $black = imagecolorallocate($image, 0, 0, 0);

        // Adaptive font size reduction to fit constraints
        while ($fontSize > 16) {
            $words = explode(' ', $text);
            $lines = [];
            $currentLine = '';

            foreach ($words as $word) {
                $testLine = $currentLine === '' ? $word : $currentLine . ' ' . $word;
                $bbox = imagettfbbox($fontSize, 0, $fontFile, $testLine);
                $width = abs($bbox[2] - $bbox[0]);
                if ($width > $maxWidth && $currentLine !== '') {
                    $lines[] = $currentLine;
                    $currentLine = $word;
                } else {
                    $currentLine = $testLine;
                }
            }
            if ($currentLine !== '') {
                $lines[] = $currentLine;
            }

            $testBbox = imagettfbbox($fontSize, 0, $fontFile, 'Ay');
            $lineHeight = abs($testBbox[5] - $testBbox[1]) + 10;
            $totalHeight = count($lines) * $lineHeight;

            if ($totalHeight <= $maxHeight) {
                break;
            }
            $fontSize -= 4; // shrink font size
        }

        $startY = $bottomY - $totalHeight + $lineHeight;

        foreach ($lines as $i => $line) {
            $bbox = imagettfbbox($fontSize, 0, $fontFile, $line);
            $lineWidth = abs($bbox[2] - $bbox[0]);
            $x = (int)($centerX - ($lineWidth / 2));
            $y = (int)($startY + ($i * $lineHeight));

            // Draw outline in 8 directions
            for ($dx = -2; $dx <= 2; $dx++) {
                for ($dy = -2; $dy <= 2; $dy++) {
                    if ($dx === 0 && $dy === 0) continue;
                    imagettftext($image, $fontSize, 0, $x + $dx, $y + $dy, $black, $fontFile, $line);
                }
            }
            // Draw main text in white
            imagettftext($image, $fontSize, 0, $x, $y, $white, $fontFile, $line);
        }
    }

    /**
     * Download the font if it does not exist.
     */
    private function ensureFontExists(): bool
    {
        $fontPath = __DIR__ . '/../assets/Roboto-Bold.ttf';
        if (file_exists($fontPath)) {
            return true;
        }

        $fontUrl = 'https://github.com/googlefonts/roboto/raw/main/src/hinted/Roboto-Bold.ttf';
        $ch = curl_init($fontUrl);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
        curl_setopt($ch, CURLOPT_USERAGENT, 'Mozilla/5.0');
        $fontData = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($fontData && $httpCode == 200) {
            if (!is_dir(dirname($fontPath))) {
                mkdir(dirname($fontPath), 0777, true);
            }
            file_put_contents($fontPath, $fontData);
            return true;
        }
        return false;
    }
}
