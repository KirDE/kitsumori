<?php
return [
    'title'=>'ProLosos — сообщество Романа Рябцева',
    'passive_private'=>true, 'mention_pattern'=>'пролосос|prolosos(?:bot)?|лосось',
    'group_prompt'=>'question.txt', 'chat_prompt'=>'question.txt',
    'translations'=>[
        'help.title'=>'prolosos.help_title','help.intro'=>'prolosos.help_intro','help.links'=>'prolosos.help_links',
        'help.question'=>'prolosos.help_question','settings.ai_chat'=>'prolosos.ai_chat',
        'settings.join_missing_rights'=>'prolosos.join_missing_rights','settings.missing_rights'=>'prolosos.missing_rights',
        'settings.legacy_help'=>'prolosos.legacy_help','spam.help'=>'prolosos.spam_help',
        'spam.protected'=>'prolosos.spam_protected','spam.missing_rights'=>'prolosos.spam_missing_rights',
    ],
    'welcome_key'=>'prolosos.welcome',
    'modules'=>['ai','chat','chat_settings','help','question','settings','spam','summary','translate','welcome'],
    'legacy_reactions'=>false, 'activation_required'=>false, 'passive_activated'=>false,
    'features'=>['ai_chat'=>true,'profanity_filter'=>false,'welcome_enabled'=>false,'delete_join_messages'=>false,
        'bot_guard'=>false,'antispam'=>false,'spam_fuzzy'=>true,'media_spotify'=>false,
        'media_instagram'=>false,'media_youtube'=>false,'media_tiktok'=>false,'media_facebook'=>false],
];
