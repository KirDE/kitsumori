<?php

namespace kirde\KobametalBot\Modules;

use kirde\KobametalBot\Helpers\MediaStorage;
use kirde\KobametalBot\Helpers\BotProfile;
use kirde\KobametalBot\Helpers\QuestionMedia;
use kirde\KobametalBot\Helpers\ImageError;
use kirde\KobametalBot\Helpers\ImageOrder;
use kirde\KobametalBot\IncomingMessage;
use kirde\KobametalBot\Helpers\ImageHelper;
use kirde\KobametalBot\Bot;
use kirde\KobametalBot\Modules\AiModule;

class ImageModule extends Module
{

    public function getDescription(): string
    {
        return $this->bot->t('help.image');
    }

    public function handle(IncomingMessage $message, array $params): void
    {
        $policy = $this->bot->chatAiPolicy();
        if (!$policy['images']) {
            $this->bot->sendMessage($this->bot->t('common.ai_images_disabled'), ['reply'=>true]);
            return;
        }
        if (!$this->requireActivation()) { return; }
        if (empty($policy['image_access_granted']) && $this->bot->chatRestriction()) { return; }

        $costMilli = 10000; // 10.0 tokens per image
        if (!ImageOrder::affordable($this->bot, $costMilli)) { return; }

        $command = $message->data['message']['text'] ?? $message->data['message']['caption'] ?? '';
        $forcedProvider = null;
        
        // Determine provider based on command
        if (stripos($command, '/ic') === 0) {
            $forcedProvider = AiModule::CHATGPT;
        } elseif (stripos($command, '/ig') === 0) {
            $forcedProvider = AiModule::GEMINI;
        } elseif (stripos($command, '/iq') === 0) {
            $forcedProvider = AiModule::QWEN;
        }

        $profile = $this->bot->themeProfile();
        $request = trim(implode(' ', $params));
        if ($request === '') {
            $request = BotProfile::choice($profile, 'image_default', 'Illustrate a peaceful landscape at sunrise.');
        }
        $reply = $message->data['message']['reply_to_message'] ?? null;
        $replyText = is_array($reply)
            ? trim((string)($reply['text'] ?? $reply['caption'] ?? ''))
            : '';
        if ($replyText !== '') {
            $request .= "\n\nReplied-to message context:\n" . $replyText;
        }

        $currentMedia = QuestionMedia::detect($message->data['message']);
        $replyMedia = is_array($reply) ? QuestionMedia::detect($reply) : null;
        $questionMedia = $currentMedia ?? $replyMedia;
        $isCurrentMessageMedia = $currentMedia !== null;
        $preparedMedia = null;
        if ($questionMedia) {
            $reason = QuestionMedia::unavailableReason($questionMedia);
            if ($reason !== null) {
                $request .= "\n\n" . QuestionMedia::unavailableNote(
                    $questionMedia,
                    $reason,
                    $isCurrentMessageMedia
                );
            } elseif ($questionMedia['file_id'] !== '') {
                if (in_array($questionMedia['kind'], ['gif', 'video'], true)) {
                    $temporaryMediaPath = tempnam(\kirde\KobametalBot\Helpers\RuntimeConfig::path('temp',sys_get_temp_dir()), 'engine_i_media_');
                    $downloadLimit = $questionMedia['kind'] === 'gif'
                        ? QuestionMedia::GIF_MAX_BYTES
                        : QuestionMedia::VIDEO_MAX_BYTES;
                    try {
                        $preparedMedia = $temporaryMediaPath !== false &&
                            $this->bot->downloadFileToPath(
                                $questionMedia['file_id'],
                                $temporaryMediaPath,
                                $downloadLimit
                            )
                            ? QuestionMedia::prepareFile($questionMedia, $temporaryMediaPath, $isCurrentMessageMedia)
                            : ['note' => QuestionMedia::unavailableNote(
                                $questionMedia,
                                'it could not be downloaded',
                                $isCurrentMessageMedia
                            )];
                    } finally {
                        if (is_string($temporaryMediaPath)) {
                            @unlink($temporaryMediaPath);
                        }
                    }
                } else {
                    $downloadedBytes = $this->bot->downloadImage($questionMedia['file_id']);
                    $preparedMedia = $downloadedBytes
                        ? QuestionMedia::prepare($questionMedia, $downloadedBytes, $isCurrentMessageMedia)
                        : ['note' => QuestionMedia::unavailableNote(
                            $questionMedia,
                            'it could not be downloaded',
                            $isCurrentMessageMedia
                        )];
                }
                if (!empty($preparedMedia['note'])) {
                    $request .= "\n\n" . $preparedMedia['note'];
                }
            }
        }

        $fixed = BotProfile::prompt($profile, 'image');
        if ($fixed === '') {
            $fixed = 'Write only an image generation prompt that follows the request.';
        }
        
        // Pay first: parallel requests must not share one balance check.
        $order = ImageOrder::open($this->bot, $message, $costMilli, 'IMAGE_GEN', ['prompt' => implode(' ', $params)]);
        if ($order === null) { return; }

        $ai = $this->bot->getModule('ai');
        $prompt = !empty($preparedMedia['bytes'])
            ? $ai->uploadMedia(
                $preparedMedia['bytes'],
                (string)$preparedMedia['mime_type'],
                (string)$preparedMedia['file_name'],
                $request,
                $fixed
            )
            : $ai->query($request, $fixed);
        
        if (!$this->bot->allowsProviderFallback()) $forcedProvider = AiModule::CHATGPT;
        $providers = $forcedProvider !== null
            ? [$forcedProvider]
            : [AiModule::CHATGPT, AiModule::GEMINI, AiModule::QWEN];
        $image = ['error' => 'No image provider succeeded'];
        $usedProvider = $providers[0];
        foreach ($providers as $provider) {
            $usedProvider = $provider;
            try {
                $image = $ai->imageCreate($prompt, $provider);
            } catch (\kirde\KobametalBot\Helpers\AiUsageLimit $limit) {
                $order->cancel();
                throw $limit;
            } catch (\Throwable $e) {
                $image = ['error' => 'Provider exception: ' . $e->getMessage()];
            }
            if (!empty($image['data'])) {
                $this->bot->log("ImageModule: image generation succeeded with {$provider}");
                break;
            }
            ImageError::log($this->bot, $image, $provider);
            // A safety refusal is terminal, not a transport outage to route around.
            if (ImageError::classify($image) === 'safety') { break; }
        }

        if (!empty($image['data'])) {
            $order->complete();
            $localPath = MediaStorage::storeGeneratedImage(
                time() . '_' . $usedProvider . '_' . bin2hex(random_bytes(4)) . '.png',
                base64_decode($image['data'])
            );
            ImageHelper::addWatermark($localPath);
            $this->bot->sendPhoto($localPath, ['reply' => true, 'source_kind' => 'ai_generated']);
        } else {
            $order->cancel();
            $this->bot->sendMessage(ImageError::notice($this->bot, $image, $usedProvider), ['reply' => true]);
        }
    }
}
