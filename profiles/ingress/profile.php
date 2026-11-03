<?php
return [
    'title'=>'PMN-I2 «Помощник»',
    'passive_private'=>true, 'mention_pattern'=>'PMN[-_ ]?I2|ПМН[- ]?И2',
    'group_prompt'=>'group.txt', 'chat_prompt'=>'group.txt',
    'translations'=>[
        'help.title'=>'pmn.help_title','help.intro'=>'pmn.help_intro','help.links'=>'pmn.help_links',
        'help.question'=>'pmn.help_question','settings.ai_chat'=>'pmn.settings_feature_ai_chat',
        'settings.join_missing_rights'=>'pmn.join_missing_rights','settings.missing_rights'=>'pmn.missing_rights',
        'settings.legacy_help'=>'pmn.legacy_help',
    ],
    'modules'=>['ai','chat','bottle','chat_settings','code','help','instagram','question','settings','spam'],
    'legacy_reactions'=>false, 'activation_required'=>true, 'passive_activated'=>true,
    'features'=>['profanity_filter'=>false,'welcome_enabled'=>false,'delete_join_messages'=>false,
        'bot_guard'=>false,'antispam'=>true,'spam_fuzzy'=>false,'media_spotify'=>false,
        'media_instagram'=>true,'media_youtube'=>true,'media_tiktok'=>false,'media_facebook'=>false],
];
