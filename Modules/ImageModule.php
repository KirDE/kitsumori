<?php

namespace kirde\KobametalBot\Modules;

use kirde\KobametalBot\Helpers\MediaStorage;
use kirde\KobametalBot\Helpers\QuestionMedia;
use kirde\KobametalBot\Helpers\ImageError;
use kirde\KobametalBot\IncomingMessage;
use kirde\KobametalBot\Helpers\ImageHelper;
use kirde\KobametalBot\Bot;
use kirde\KobametalBot\Modules\AiModule;

class ImageModule extends Module
{

    public function getName(): string
    {
        return 'image';
    }

    public function getCommands(): array
    {
        return ['/image', '/i', '/ic', '/ig', '/iq'];
    }

    public function getDescription(): string
    {
        return $this->bot->t('help.image');
    }

    public function handle(IncomingMessage $message, array $params): void
    {
        if (!$this->bot->chatAiPolicy()['images']) {
            $this->bot->sendMessage($this->bot->t('common.ai_images_disabled'), ['reply'=>true]);
            return;
        }
        if (!$this->bot->chatFeatureEnabled('image_generation')) {
            $this->bot->sendMessage($this->bot->t('common.image_generation_disabled'), ['reply'=>true]);
            return;
        }
        // Chat restriction check
        if ($this->bot->chatRestriction()) return;

        $costMilli = 10000; // 10.0 tokens per image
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

        $command = $message->data['message']['text'] ?? '';
        $forcedProvider = null;
        
        // Determine provider based on command
        if (stripos($command, '/ic') === 0) {
            $forcedProvider = AiModule::CHATGPT;
        } elseif (stripos($command, '/ig') === 0) {
            $forcedProvider = AiModule::GEMINI;
        } elseif (stripos($command, '/iq') === 0) {
            $forcedProvider = AiModule::QWEN;
        }

        $request = !empty($params) ? implode(' ', $params) : 'Случайная картинка о BABYMETAL';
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

        $fixed = \kirde\KobametalBot\Helpers\BotProfile::prompt($this->bot->themeProfile(), 'image');
        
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
        
        $providers = $forcedProvider !== null
            ? [$forcedProvider]
            : [AiModule::CHATGPT, AiModule::GEMINI, AiModule::QWEN];
        $image = ['error' => 'No image provider succeeded'];
        $usedProvider = $providers[0];
        foreach ($providers as $provider) {
            $usedProvider = $provider;
            try {
                $image = $ai->imageCreate($prompt, $provider);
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
            if ($walletModule) {
                $orderId = (int)$message->data['message']['message_id'];
                $walletModule->spendTokens(
                    $this->bot->botName, 
                    $this->bot->chatId, 
                    $this->bot->userId, 
                    $orderId, 
                    $costMilli,
                    'IMAGE_GEN',
                    'ORDER', 
                    ['prompt' => implode(' ', $params)]
                );
            }

            $localPath = MediaStorage::storeGeneratedImage(
                time() . '_' . $usedProvider . '_' . bin2hex(random_bytes(4)) . '.png',
                base64_decode($image['data'])
            );
            ImageHelper::addWatermark($localPath);
            $this->bot->sendPhoto($localPath, ['reply' => true, 'source_kind' => 'ai_generated']);
        } else {
            $this->bot->sendMessage(ImageError::notice($this->bot, $image, $usedProvider), ['reply' => true]);
        }
    }
}
