<?php

namespace kirde\KobametalBot\Modules;

use kirde\KobametalBot\Helpers\ImageError;
use kirde\KobametalBot\Helpers\ImageOrder;
use kirde\KobametalBot\IncomingMessage;
use kirde\KobametalBot\Helpers\BotProfile;
use kirde\KobametalBot\Helpers\ImageHelper;
use kirde\KobametalBot\Helpers\MediaStorage;
use kirde\KobametalBot\Helpers\StringsHelper;

class ImageEditModule extends Module
{
    private const MAX_IMAGE_BYTES = 10 * 1024 * 1024;
    private const MAX_TOTAL_BYTES = 30 * 1024 * 1024;

    public function getDescription(): string
    {
        return $this->bot->t('help.imageedit');
    }

    public function handle(IncomingMessage $message, array $params): void
    {
        $policy = $this->bot->chatAiPolicy();
        if (!$policy['images']) {
            $this->bot->sendMessage($this->bot->t('common.ai_images_disabled'), ['reply'=>true]);
            return;
        }
        if (!$this->requireActivation()) { return; }
        // Preserve the legacy edit scope until the chat explicitly opts in.
        if (empty($policy['image_access_granted'])) {
            $chatSettings = $this->bot->getSettings($this->bot->chatId);
            $enabledForChat = ($chatSettings['image_edit'] ?? 0) == 1;
            $isAdmin = in_array($this->bot->userId, $this->bot->adminIds)
                || $this->bot->checkPermissions('admin', $this->bot->userId);
            if (!$enabledForChat && !$isAdmin && $this->bot->chatRestriction(false)) {
                $this->bot->sendMessage($this->bot->t('images.edit_disabled'), ['reply' => true]);
                return;
            }
        }

        $costMilli = 15000;
        if (!ImageOrder::affordable($this->bot, $costMilli)) { return; }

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
            if (empty($reply['photo']) && ($reply['document']['file_size'] ?? 0) > self::MAX_IMAGE_BYTES) {
                $this->sendTooLarge();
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
        $totalBytes = 0;
        foreach ($photoIds as $photoId) {
            $bytes = $this->bot->downloadImage($photoId, self::MAX_IMAGE_BYTES);
            if ($bytes === false || $bytes === null || $bytes === '') {
                // In a caption command, skipping an image changes the meaning
                // of every ordinal reference that follows it.
                if ($fromAlbumCaption || $images === []) {
                    $this->bot->sendMessage($this->bot->t('images.fetch_failed'), ['reply' => true]);
                    return;
                }
                continue;
            }
            $totalBytes += strlen($bytes);
            if ($totalBytes > self::MAX_TOTAL_BYTES) {
                $this->sendTooLarge();
                return;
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

        $profile = $this->bot->themeProfile();
        $request = trim(implode(' ', $params));
        if ($request === '') {
            $request = BotProfile::choice($profile, 'image_edit_default', 'Adjust the lighting and contrast in this image.');
        }
        $fixed = BotProfile::choice($profile, 'image_edit',
            'Make an image editing prompt that follows the request. For translations or text changes, '
            . 'instruct the editor to draw the new text on the image. Preserve unrelated details. '
            . 'Output only the image editing prompt.');

        // Pay first: parallel requests must not share one balance check.
        $order = ImageOrder::open($this->bot, $message, $costMilli, 'IMAGE_EDIT', ['prompt' => implode(' ', $params)]);
        if ($order === null) { return; }

        $ai = $this->bot->getModule('ai');
        $prompt = $ai->query($request, $fixed);
        
        if (count($images) > 1) {
            $prompt = 'Use the first supplied image as the primary image to edit. Use all following images from the same album as additional visual references. ' . $prompt;
        }
        if (!$this->bot->allowsProviderFallback()) $forcedProvider = AiModule::CHATGPT;
        $providers = $forcedProvider !== null
            ? [$forcedProvider]
            : [AiModule::CHATGPT, AiModule::GEMINI, AiModule::QWEN];
        $imageResponse = ['error' => 'No image provider succeeded'];
        $usedProvider = $providers[0];
        foreach ($providers as $provider) {
            $usedProvider = $provider;
            try {
                $imageResponse = $ai->imageEdit($images, $prompt, $provider);
            } catch (\kirde\KobametalBot\Helpers\AiUsageLimit $limit) {
                $order->cancel();
                throw $limit;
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
            $order->complete();
            $localPath = MediaStorage::storeGeneratedImage(
                time() . '_edit_' . $usedProvider . '_' . bin2hex(random_bytes(4)) . '.png',
                base64_decode($imageResponse['data'])
            );
            ImageHelper::addWatermark($localPath);
            $this->bot->sendPhoto($localPath, ['reply' => true, 'source_kind' => 'ai_edited']);
        } else {
            $order->cancel();
            $this->bot->sendMessage(ImageError::notice($this->bot, $imageResponse, $usedProvider), ['reply' => true]);
        }
    }

    private function sendTooLarge(): void
    {
        $this->bot->sendMessage($this->bot->t('images.too_large', [
            'each' => intdiv(self::MAX_IMAGE_BYTES, 1024 * 1024),
            'total' => intdiv(self::MAX_TOTAL_BYTES, 1024 * 1024),
        ]), ['reply' => true]);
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
