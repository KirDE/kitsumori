<?php
declare(strict_types=1);

namespace kirde\KobametalBot\Helpers;

require_once __DIR__.'/AiModelCatalogue.php';

/** Destination-chat policy, never sender authority or mutable provider-global state. */
final class ChatAiPolicy
{
    public const ASTRA = AiModelCatalogue::PRIMARY;
    public const LUNA = AiModelCatalogue::STANDARD;

    public static function resolve(array $config, int $chatId): array
    {
        require_once __DIR__.'/RuntimePolicy.php';
        $config=RuntimePolicy::forChat($config,$chatId);
        $models = new AiModelCatalogue($config);
        if(isset($config['runtimeSettings']['ai'])) {
            $ai = $models->constrain($config['runtimeSettings']['ai']);
            return array_replace($ai,['active'=>true,'enabled'=>$chatId!==0&&$ai['enabled'],'images'=>$ai['enabled']&&$ai['images'],'image_analysis'=>$ai['enabled']&&$ai['image_analysis']]);
        }
        if (!array_key_exists('chatAiPolicy', $config)) {
            return $models->constrain(['active'=>false, 'enabled'=>false, 'model'=>$models->preferred(), 'web_search'=>true, 'images'=>true, 'image_analysis'=>true]);
        }
        $policy = $config['chatAiPolicy'];
        if (!is_array($policy) || ($policy['version']??null)!==1 || ($policy['enabled']??null)!==true
            || !is_array($policy['sol_chat_ids']??null) || !array_is_list($policy['sol_chat_ids'])) {
            throw new \RuntimeException('Invalid chat AI policy');
        }
        foreach ($policy['sol_chat_ids'] as $id) {
            if (!is_int($id) || $id===0) { throw new \RuntimeException('Invalid premium chat ID'); }
        }
        $astra = $chatId!==0 && in_array($chatId, $policy['sol_chat_ids'], true);
        return $models->constrain(['active'=>true, 'enabled'=>$chatId!==0, 'model'=>$models->preferred(!$astra),
            'web_search'=>$astra, 'images'=>$astra, 'image_analysis'=>true]);
    }

    /** Audio transcription / plain-text documents are not image processing. */
    public static function permitsMedia(array $policy, array $media): bool
    {
        if ($policy['image_analysis']) { return true; }
        if (($media['kind']??'')==='audio') { return true; }
        return ($media['kind']??'')==='document' && in_array(strtolower($media['mime_type']??''), [
            'text/plain','text/csv','text/markdown','application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        ], true);
    }
}
