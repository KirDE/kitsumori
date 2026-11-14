<?php
return [
    'title'=>'Example assistant «Помощник»',
    'passive_private'=>true, 'mention_pattern'=>'Example assistant',
    'group_prompt'=>'group.txt', 'chat_prompt'=>'group.txt',
    'translations'=>[
        'help.title'=>'activation.help_title','help.intro'=>'activation.help_intro','help.links'=>'activation.help_links',
        'help.question'=>'activation.help_question','settings.ai_chat'=>'activation.settings_feature_ai_chat',
        'settings.join_missing_rights'=>'activation.join_missing_rights','settings.missing_rights'=>'activation.missing_rights',
        'settings.legacy_help'=>'activation.legacy_help',
    ],
    'modules'=>['ai','chat','bottle','chat_settings','code','help','question','settings','spam'],
    'legacy_reactions'=>false, 'activation_required'=>true, 'passive_activated'=>true,
    'features'=>['profanity_filter'=>false,'welcome_enabled'=>false,'delete_join_messages'=>false,
        'bot_guard'=>false,'antispam'=>true,'spam_fuzzy'=>false],
];
