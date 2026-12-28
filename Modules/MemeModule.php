<?php

namespace kirde\KobametalBot\Modules;

use kirde\KobametalBot\IncomingMessage;

class MemeModule extends Module
{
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
            $this->handleAiMode($commandText, $userId);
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
            // For 3 parts, map to Panel 1, 2, and 4 (standard Anakin & Padme format)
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
    private function handleAiMode(string $commandText, int $userId): void
    {
        $aiModule = $this->bot->getModule('ai');
        if (!$aiModule) {
            $this->bot->sendMessage($this->bot->t('common.ai_unavailable'), ['reply' => true]);
            return;
        }

        if ($commandText === '') {
            $themes = [
                'покупка мерча BABYMETAL на все сбережения',
                'попытка объяснить родителям или друзьям, почему японский бэби-метал — это крутой жанр',
                'поведение фанатов в слэме или мошпите на рок-концерте',
                'изучение японского языка только ради того, чтобы подпевать песням BABYMETAL',
                'прослушивание тяжелого металла или BABYMETAL на учебе или скучной работе в наушниках',
                'попытка повторить хореографию BABYMETAL дома перед зеркалом',
                'настройка гитары прямо во время выступления на сцене',
                'ожидание в очереди на концерт BABYMETAL с 6 утра',
                'попытка доказать в интернете, что BABYMETAL — это настоящий тяжелый метал',
                'барабанщик случайно сломал палочки во время выступления',
                'покупка новой дорогой гитары втайне от семьи',
                'попытка сыграть песню BABYMETAL на акустической гитаре у костра',
                'попытка объяснить бабушке, кто такие Kami Band и почему у них белые маски',
                'сложный выбор между покупкой билета на концерт любимой группы и покупкой еды на неделю',
                'прослушивание BABYMETAL на полной громкости в машине с открытыми окнами',
                'потеря медиатора через секунду после того, как взял его в руки',
                'попытка объяснить коллегам, зачем ехать в другую страну ради одного концерта',
                'басист пытается доказать группе, что его инструмент реально слышно в финальном миксе',
                'покупка виниловой пластинки любимой группы при отсутствии дома винилового проигрывателя',
                'попытка подпевать японский текст песни, просто издавая похожие забавные звуки',
                'вокалист забыл слова песни и делает вид, что направляет микрофон в толпу для хорового пения',
                'гитарист купил педаль эффектов за кучу денег ради одного трехсекундного звука',
                'попытка пронести воду в фан-зону сквозь строгую охрану на входе',
                'осознание, что твоя любимая песня BABYMETAL вышла больше десяти лет назад',
                'попытка познакомить друзей с тяжелой музыкой, начав сразу с экстремального дэт-метала',
                'наутро после концерта: шея не разгибается, голос пропал, но ты абсолютно счастлив',
                'попытка объяснить людям, почему Moametal — лучшая девочка в мире',
                'выбор идеального места в зале: поближе к сцене или подальше от опасного слэма',
                'попытка настроить звук на репетиции, когда вся группа начинает играть одновременно свои партии',
                'потеря любимого кроссовка в самом центре бушующего мошпита',
                'покупка футболки с мерчем на два размера больше, потому что твой размер закончился',
                'попытка сохранить серьезное суровое лицо в общественном транспорте под веселый припев Megitsune',
                'звукорежиссер заснул за пультом во время выступления группы на разогреве',
                'попытка аккуратно разгладить и сохранить бумажный билет на концерт как семейную реликвию',
                'друг обещал пойти с тобой в слэм, но растворился в толпе в первую же секунду',
                'случайная встреча человека в футболке BABYMETAL на улице в не-рок среде',
                'жаркий спор с друзьями о том, какой альбом BABYMETAL — самый лучший и каноничный',
                'попытка объяснить далеким от рока людям, что слэм — это дружелюбное и веселое занятие',
                'попытка играть соло на воображаемой барабанной установке во время поездки в автобусе',
                'гитарист перепутал кнопки на педалборде во время исполнения важного соло',
                'попытка уговорить друга пойти на концерт группы, название которой он слышит впервые в жизни',
                'попытка записать весь концерт на телефон трясущимися руками, зная, что никогда не будешь это пересматривать'
            ];
            $selectedTheme = $themes[array_rand($themes)];
            $prompt = "Придумай случайный, смешной и жизненный мем. Обязательно используй конкретную тему: \"" . $selectedTheme . "\". Придумай оригинальный сюжет. Важно: не используй шутки про ранний сон после концерта.";
        } else {
            $prompt = "Тема для мема: " . $commandText;
        }

        $systemPrompt = "Ты — генератор текстов для популярного шаблона мема 'Anakin & Padme' (в нашей версии слева Anakin, а справа 2 панели с Moa-metal из BABYMETAL).
Этот мем состоит из 4 панелей:
1. Панель 1 (Anakin говорит утверждение / делится планом)
2. Панель 2 (Moa отвечает радостно / с надеждой, задавая вопрос)
3. Панель 3 (Anakin улыбается в тишине — текст не нужен)
4. Панель 4 (Moa повторяет вопрос с сомнением и тревогой: '..., верно?' или '..., да?')

Придумай смешные, короткие и точные тексты для Панелей 1, 2 и 4 на тему, которую указал пользователь.
Если пользователь просит придумать случайный мем (или тема пустая/случайная), придумай интересную тему самостоятельно. Она должна быть связана с рок/металл музыкой, BABYMETAL или жизненными ситуациями музыкантов.
Соблюдай язык пользователя (если запрос на русском — пиши на русском).
Ответ должен быть строго в формате JSON, без лишнего текста и форматирования.
Формат JSON:
{
  \"panel1\": \"текст первой панели\",
  \"panel2\": \"текст второй панели\",
  \"panel4\": \"текст четвертой панели\"
}";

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

        $this->bot->setState("meme_pending_" . $userId, json_encode([
            'userId' => $userId,
            'panel1' => $p1,
            'panel2' => $p2,
            'panel4' => $p4,
            'originalPrompt' => $commandText,
            'timestamp' => time()
        ]));

        $previewTitle = $commandText === '' ? $this->bot->t('meme.random') : $this->bot->t('meme.suggested');
        $previewText = $previewTitle . "\n\n" .
                       $this->bot->t('meme.panel1') . htmlspecialchars($p1) . "\n" .
                       $this->bot->t('meme.panel2') . htmlspecialchars($p2) . "\n" .
                       $this->bot->t('meme.panel4') . htmlspecialchars($p4) . "\n\n" .
                       $this->bot->t('meme.hint');

        $keyboard = [
            'inline_keyboard' => [
                [
                    ['text' => $this->bot->t('meme.create'), 'callback_data' => 'meme_ai_gen|' . $userId],
                    ['text' => $this->bot->t('meme.another'), 'callback_data' => 'meme_ai_regen|' . $userId]
                ],
                [
                    ['text' => $this->bot->t('meme.cancel'), 'callback_data' => 'meme_cancel|' . $userId]
                ]
            ]
        ];

        $this->bot->sendMessage($previewText, [
            'reply' => true,
            'parse_mode' => 'html',
            'reply_markup' => json_encode($keyboard)
        ]);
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
        $requestUserId = (int)($parts[1] ?? 0);
        $clickUserId = (int)($callbackQuery['from']['id'] ?? 0);

        if ($clickUserId !== $requestUserId) {
            $this->bot->answerCallbackQuery($callbackQuery['id'], $this->bot->t('meme.owner_only'), true);
            return true;
        }

        $message = $callbackQuery['message'] ?? [];
        $msgId = $message['message_id'] ?? null;
        $chatId = $message['chat']['id'] ?? $this->bot->chatId;

        if ($action !== 'meme_cancel' && !$this->bot->chatAiPolicy($chatId)['images']) {
            $this->bot->answerCallbackQuery($callbackQuery['id'], $this->bot->t('common.ai_images_disabled', [], $chatId), true);
            return true;
        }

        if ($action === 'meme_cancel') {
            $this->bot->db->delete("bot_state", [
                "AND" => [
                    "bot_name" => $this->bot->botName,
                    "state" => "meme_pending_" . $requestUserId
                ]
            ]);
            $this->bot->editMessageText($chatId, $msgId, $this->bot->t('meme.cancelled'));
            return true;
        }

        $value = $this->bot->getState("meme_pending_" . $requestUserId);
        if (!$value) {
            $this->bot->editMessageText($chatId, $msgId, $this->bot->t('meme.expired'));
            return true;
        }

        $data = json_decode($value, true);
        $timestamp = $data['timestamp'] ?? 0;

        // Expire after 7 days (7 * 24 * 3600 = 604800 seconds)
        if (time() - $timestamp > 604800) {
            $this->bot->db->delete("bot_state", [
                "AND" => [
                    "bot_name" => $this->bot->botName,
                    "state" => "meme_pending_" . $requestUserId
                ]
            ]);
            $this->bot->editMessageText($chatId, $msgId, $this->bot->t('meme.too_old'));
            return true;
        }

        if ($action === 'meme_ai_regen') {
            $this->bot->editMessageText($chatId, $msgId, $this->bot->t('meme.generating'));
            $originalPrompt = $data['originalPrompt'] ?? '';
            
            // Re-call handleAiMode internally
            $this->bot->messageId = $callbackQuery['message']['reply_to_message']['message_id'] ?? $this->bot->messageId;
            $this->handleAiMode($originalPrompt, $requestUserId);
            
            // Delete old message
            $this->bot->deleteMessage($chatId, $msgId);
            return true;
        }

        if ($action === 'meme_ai_gen') {
            $this->bot->editMessageText($chatId, $msgId, $this->bot->t('meme.drawing'));
            
            $p1 = $data['panel1'] ?? '';
            $p2 = $data['panel2'] ?? '';
            $p4 = $data['panel4'] ?? '';

            // Use original reply message context if available
            if (isset($callbackQuery['message']['reply_to_message']['message_id'])) {
                $this->bot->messageId = $callbackQuery['message']['reply_to_message']['message_id'];
            }

            $this->renderAndSendMeme($p1, $p2, '', $p4);

            $this->bot->deleteMessage($chatId, $msgId);
            $this->bot->db->delete("bot_state", [
                "AND" => [
                    "bot_name" => $this->bot->botName,
                    "state" => "meme_pending_" . $requestUserId
                ]
            ]);
            return true;
        }

        return false;
    }

    /**
     * Load image template, draw panels, save and send photo.
     */
    private function renderAndSendMeme(string $p1, string $p2, string $p3, string $p4): void
    {
        if (!$this->ensureFontExists()) {
            $this->bot->sendMessage($this->bot->t('meme.font_failed'), ['reply' => true]);
            return;
        }

        $templatePath = __DIR__ . '/../assets/anakin-padme.png';
        $fontPath = __DIR__ . '/../assets/Roboto-Bold.ttf';

        if (!file_exists($templatePath)) {
            $this->bot->sendMessage($this->bot->t('meme.template_missing'), ['reply' => true]);
            return;
        }

        $image = @imagecreatefrompng($templatePath);
        if (!$image) {
            $this->bot->sendMessage($this->bot->t('meme.template_failed'), ['reply' => true]);
            return;
        }

        // Draw panels (Anakin/Padme positions mapping)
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
