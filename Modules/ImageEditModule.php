<?php

namespace kirde\KobametalBot\Modules;

use kirde\KobametalBot\Helpers\ImageError;
use kirde\KobametalBot\IncomingMessage;
use kirde\KobametalBot\Helpers\ImageHelper;
use kirde\KobametalBot\Helpers\MediaStorage;
use kirde\KobametalBot\Helpers\StringsHelper;

class ImageEditModule extends Module
{
    public function getName(): string
    {
        return 'image_edit';
    }

    public function getCommands(): array
    {
        return ['/ie', '/imageedit', '/ieg', '/iec', '/ieq'];
    }

    public function getDescription(): string
    {
        return $this->bot->t('help.imageedit');
    }

    public function handle(IncomingMessage $message, array $params): void
    {
        if (!$this->bot->chatAiPolicy()['images']) {
            $this->bot->sendMessage($this->bot->t('common.ai_images_disabled'), ['reply'=>true]);
            return;
        }
        // Preserve access in the original BABYMETAL chats; /settings can enable
        // image editing in another chat using its image_edit permission.
        $chatSettings = $this->bot->getSettings($this->bot->chatId);
        $enabledForChat = ($chatSettings['image_edit'] ?? 0) == 1;
        $isAdmin = in_array($this->bot->userId, $this->bot->adminIds)
            || $this->bot->checkPermissions('admin', $this->bot->userId);
        if (!$enabledForChat && !$isAdmin && $this->bot->chatRestriction(false)) {
            $this->bot->sendMessage(
                $this->bot->t('images.edit_disabled'),
                ['reply' => true]
            );
            return;
        }

        $costMilli = 15000;
        $walletModule = $this->bot->getModule('wallet');

        if ($walletModule) {
            $currentBalanceMilli = (int)$this->bot->db->get("bot_wallets", "balance_milli", [
                "AND" => [
                    "bot_name" => $this->bot->botName,
                    "chat_id" => $this->bot->chatId,
                    "user_id" => $this->bot->userId
                ]
            ]);

            if ($currentBalanceMilli < $costMilli) {
                $spendEmoji = "<tg-emoji emoji-id=\"5474251756546331691\">💸</tg-emoji>";
                if ($currentBalanceMilli === 0 && !$this->bot->db->has("bot_wallets", ["AND" => ["bot_name" => $this->bot->botName, "user_id" => $this->bot->userId]])) {
                    $error = $this->bot->t('images.wallet_missing');
                } else {
                    $error = $this->bot->t('images.insufficient', ['emoji' => $spendEmoji, 'cost' => $costMilli / 1000, 'balance' => number_format($currentBalanceMilli / 1000, 2, '.', ' ')]);
                }
                $this->bot->sendMessage($error, ['reply' => true]);
                return;
            }
        }

        $source = $message->data['message'];
        $mediaGroupId = (string)($source['media_group_id'] ?? '');
        $fromAlbumCaption = $mediaGroupId !== '' && isset($source['caption']) && !isset($source['text']);
        if ($fromAlbumCaption && $message->type === 'edited_message') {
            return;
        }

        if ($fromAlbumCaption) {
            $photoIds = $this->waitForAlbumImages($mediaGroupId);
            if (count($photoIds) < 2) {
                $this->bot->sendMessage($this->bot->t('images.album_unavailable'), ['reply' => true]);
                return;
            }
        } else {
            $reply = $source['reply_to_message'] ?? null;
            if ($reply === null) {
                $this->bot->sendMessage($this->bot->t('images.reply_required'), ['reply' => true]);
                return;
            }
            $photoId = self::imageFileId($reply);
            if ($photoId === null) {
                $this->bot->sendMessage($this->bot->t('images.no_image'), ['reply' => true]);
                return;
            }

            // Reply commands still use the explicitly selected image first.
            $photoIds = [$photoId];
            $replyGroupId = (string)($reply['media_group_id'] ?? '');
            if ($replyGroupId !== '') {
                $photoIds = array_unique(array_merge($photoIds, $this->albumImages($replyGroupId, false)));
            }
        }

        $images = [];
        foreach ($photoIds as $photoId) {
            $bytes = $this->bot->downloadImage($photoId);
            if ($bytes === false || $bytes === null || $bytes === '') {
                // In a caption command, skipping an image changes the meaning
                // of every ordinal reference that follows it.
                if ($fromAlbumCaption || $images === []) {
                    $this->bot->sendMessage($this->bot->t('images.fetch_failed'), ['reply' => true]);
                    return;
                }
                continue;
            }
            $images[] = $bytes;
        }

        $command = $source['text'] ?? $source['caption'] ?? '';
        $forcedProvider = null;
        
        if (stripos($command, '/iec') === 0) {
            $forcedProvider = AiModule::CHATGPT;
        } elseif (stripos($command, '/ieg') === 0) {
            $forcedProvider = AiModule::GEMINI;
        } elseif (stripos($command, '/ieq') === 0) {
            $forcedProvider = AiModule::QWEN;
        }

        $defaultPrompts = [
            'Изменить картинку на тему BABYMETAL в стиле киберпанк или неоновом футуризме.',
            'Изменить картинку на тему BABYMETAL в милом каваий стиле (яркие цвета, милые детали, блестки).',
            'Изменить картинку на тему BABYMETAL в атмосферном готическом стиле (цепи, темный металл, мрачная эстетика).',
            'Изменить картинку на тему BABYMETAL на фоне космоса, звезд или других планет.',
            'Изменить картинку на тему BABYMETAL с визуальными элементами японской мифологии и традиционной культуры.',
            'Изменить картинку на тему BABYMETAL в стиле винтажного аниме 90-х или ретро поп-арта.',
            'Изменить картинку на тему BABYMETAL в эпическом фэнтези стиле (магия, свечение, древние руины).',
            'Изменить картинку на тему BABYMETAL в непринужденном повседневном стиле уличной фотографии.',
            'Изменить картинку на тему BABYMETAL в эстетике стимпанк (бронза, шестеренки, паровые механизмы).',
            'Изменить картинку на тему BABYMETAL в виде классической масляной живописи эпохи Возрождения.',
            'Изменить картинку на тему BABYMETAL на фоне постапокалиптических пустошей в духе Безумного Макса.',
            'Изменить картинку на тему BABYMETAL в окружении множества волшебных светящихся лис (кицунэ).',
            'Изменить картинку на тему BABYMETAL в виде 8-битной ретро-игры или пиксель-арта.',
            'Изменить картинку на тему BABYMETAL на неоновых улицах ночного Токио под дождем.',
            'Изменить картинку на тему BABYMETAL в стиле нуар-детектива: черно-белые тона, резкие тени.',
            'Изменить картинку на тему BABYMETAL в виде персонажей мрачной сказки братьев Гримм.',
            'Изменить картинку на тему BABYMETAL под водой, на фоне светящихся кораллов и затонувшего города.',
            'Изменить картинку на тему BABYMETAL в стилистике Дикого Запада, как ковбоев в прериях.',
            'Изменить картинку на тему BABYMETAL в мире гигантских роботов-меха (Mecha аниме).',
            'Изменить картинку на тему BABYMETAL в виде сюрреалистической картины в духе Сальвадора Дали.',
            'Изменить картинку на тему BABYMETAL, где все вокруг состоит из конфет, мармелада и сладостей.',
            'Изменить картинку на тему BABYMETAL в стиле диско 80-х: зеркальные шары, ролики, яркий неон.',
            'Изменить картинку на тему BABYMETAL в эстетике vaporwave: розово-голубые тона, пальмы, статуи.',
            'Изменить картинку на тему BABYMETAL в виде витража в гигантском готическом соборе.',
            'Изменить картинку на тему BABYMETAL в древнеегипетском стиле: пирамиды, золото, фараоны.',
            'Изменить картинку на тему BABYMETAL в антураже летнего японского фестиваля мацури с фейерверками.',
            'Изменить картинку на тему BABYMETAL в стиле лего, где все состоит из пластиковых деталей.',
            'Изменить картинку на тему BABYMETAL внутри огромного часового механизма.',
            'Изменить картинку на тему BABYMETAL в стиле стрит-арта и уличных граффити.',
            'Изменить картинку на тему BABYMETAL в виде бумажного оригами в японском саду.',
            'Изменить картинку на тему BABYMETAL на пиратском корабле посреди шторма.',
            'Изменить картинку на тему BABYMETAL в зимней сказке со снегом, льдом и северным сиянием.',
            'Изменить картинку на тему BABYMETAL в гиперреалистичном 3D стиле на движке Unreal Engine 5.',
            'Изменить картинку на тему BABYMETAL в стиле глитч-арта с цифровыми искажениями.',
            'Изменить картинку на тему BABYMETAL в виде биомеханических существ (чужие миры).',
            'Изменить картинку на тему BABYMETAL в стиле акварельной иллюстрации из детской книги.',
            'Изменить картинку на тему BABYMETAL в эстетике ревущих 20-х (джаз, ретро-автомобили, мафия).',
            'Изменить картинку на тему BABYMETAL в стиле мексиканского Дня мертвых с красивым гримом-черепом.',
            'Изменить картинку на тему BABYMETAL в школьном аниме-антураже (класс, доска, школьная форма).',
            'Изменить картинку на тему BABYMETAL на Луне, в стильных футуристических скафандрах.',
            'Изменить картинку на тему BABYMETAL в виде оживших каменных статуй, поросших зеленым мхом.',
            'Изменить картинку на тему BABYMETAL в стиле Лоу-поли (Low-poly 3D) с рублеными гранями.',
            'Изменить картинку на тему BABYMETAL в стиле кибер-самураев с неоновыми катанами.',
            'Изменить картинку на тему BABYMETAL в виде гигантских кайдзю, возвышающихся над Токио.',
            'Изменить картинку на тему BABYMETAL в стиле традиционных японских гравюр укиё-э.',
            'Изменить картинку на тему BABYMETAL в виде духов в закрытом синтоистском храме.',
            'Изменить картинку на тему BABYMETAL в атмосфере уютного lo-fi hip hop эстетики, отдыхая в своей комнате.',
            'Изменить картинку на тему BABYMETAL в стиле традиционных олдскульных татуировок.',
            'Изменить картинку на тему BABYMETAL в стиле советского ретро-футуризма.',
            'Изменить картинку на тему BABYMETAL на огромном стадионе, пылающем огнем, перед миллионной толпой.'
        ];
        $request = !empty($params) ? implode(' ', $params) : $defaultPrompts[array_rand($defaultPrompts)];
        $fixed = 'Create a prompt for an image generator to edit an image, somehow related to BABYMETAL, taking the user request into account.
        If the user asks for a translation, text change, or similar, instruct the image generator to visually draw/overlay that text.
        Try to minimize changes to the original intent. Output ONLY the image generation prompt without any conversational text. Avoid any prohibited words.';
        
        $ai = $this->bot->getModule('ai');
        $prompt = $ai->query($request, $fixed);
        
        if (count($images) > 1) {
            $prompt = 'Use the first supplied image as the primary image to edit. Use all following images from the same album as additional visual references. ' . $prompt;
        }
        $providers = $forcedProvider !== null
            ? [$forcedProvider]
            : [AiModule::CHATGPT, AiModule::GEMINI, AiModule::QWEN];
        $imageResponse = ['error' => 'No image provider succeeded'];
        $usedProvider = $providers[0];
        foreach ($providers as $provider) {
            $usedProvider = $provider;
            try {
                $imageResponse = $ai->imageEdit($images, $prompt, $provider);
            } catch (\Throwable $e) {
                $imageResponse = ['error' => 'Provider exception: ' . $e->getMessage()];
            }
            if (!empty($imageResponse['data'])) {
                $this->bot->log("ImageEditModule: image editing succeeded with {$provider}");
                break;
            }
            ImageError::log($this->bot, $imageResponse, $provider);
            // A safety refusal is terminal, not a transport outage to route around.
            if (ImageError::classify($imageResponse) === 'safety') { break; }
        }

        if (!empty($imageResponse['data'])) {
            if ($walletModule) {
                $orderId = (int)$message->data['message']['message_id'];
                $walletModule->spendTokens(
                    $this->bot->botName, 
                    $this->bot->chatId, 
                    $this->bot->userId, 
                    $orderId, 
                    $costMilli,
                    'IMAGE_EDIT',
                    'ORDER', 
                    ['prompt' => implode(' ', $params)]
                );
            }

            $localPath = MediaStorage::storeGeneratedImage(
                time() . '_edit_' . $usedProvider . '_' . bin2hex(random_bytes(4)) . '.png',
                base64_decode($imageResponse['data'])
            );
            ImageHelper::addWatermark($localPath);
            $this->bot->sendPhoto($localPath, ['reply' => true, 'source_kind' => 'ai_edited']);
        } else {
            $this->bot->sendMessage(ImageError::notice($this->bot, $imageResponse, $usedProvider), ['reply' => true]);
        }
    }

    private static function imageFileId(array $message): ?string
    {
        if (is_array($message['photo'] ?? null)) {
            $photos = $message['photo'];
            $best = end($photos);
            $fileId = $best['file_id'] ?? null;
        } elseif (str_starts_with($message['document']['mime_type'] ?? '', 'image/')) {
            $fileId = $message['document']['file_id'] ?? null;
        }
        return is_string($fileId ?? null) && $fileId !== '' ? $fileId : null;
    }

    /** @return array<int, string> Ordered by Telegram message ID, not delivery order. */
    private function albumImages(string $mediaGroupId, bool $includeDocuments): array
    {
        $rows = $this->bot->db->select('bot_messages', ['message_id', 'type', 'message'], [
            'AND' => [
                'bot_name' => $this->bot->botName,
                'chat_id' => $this->bot->chatId,
                'media_group_id' => $mediaGroupId,
                'type' => $includeDocuments ? ['photo', 'document'] : 'photo',
            ],
            'ORDER' => ['message_id' => 'ASC'],
        ]) ?: [];

        $images = [];
        foreach ($rows as $row) {
            $stored = (string)$row['message'];
            $fileId = $row['type'] === 'document'
                ? self::imageFileId(json_decode($stored, true)['media'] ?? [])
                : StringsHelper::extractStoredFileId($stored);
            if ($fileId !== null) {
                $images[(int)$row['message_id']] = $fileId;
            }
        }
        return $images;
    }

    private function waitForAlbumImages(string $mediaGroupId): array
    {
        // Telegram sends one webhook per album item and no completion event.
        // Work after the webhook acknowledgement; give sibling updates a quiet
        // window to populate bot_messages, bounded even if arrivals are slow.
        $images = [];
        $start = $lastChange = hrtime(true);
        do {
            $current = $this->albumImages($mediaGroupId, true);
            $now = hrtime(true);
            if ($current !== $images) {
                $images = $current;
                $lastChange = $now;
            }
            if (count($images) === 10 || (count($images) >= 2 && $now - $lastChange >= 2_000_000_000)) {
                return $images;
            }
            if ($now - $start >= 5_000_000_000) {
                return [];
            }
            usleep(250_000);
        } while (true);
    }
}
