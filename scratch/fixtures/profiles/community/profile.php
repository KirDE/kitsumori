<?php
return [
    'title'=>'Example community — сообщество Example Artist',
    'passive_private'=>true, 'mention_pattern'=>'сообщество|community(?:bot)?|лосось',
    'group_prompt'=>'question.txt', 'chat_prompt'=>'question.txt',
    'translations'=>[
        'help.title'=>'community.help_title','help.intro'=>'community.help_intro','help.links'=>'community.help_links',
        'help.question'=>'community.help_question','settings.ai_chat'=>'community.ai_chat',
        'settings.join_missing_rights'=>'community.join_missing_rights','settings.missing_rights'=>'community.missing_rights',
        'settings.legacy_help'=>'community.legacy_help','spam.help'=>'community.spam_help',
        'spam.protected'=>'community.spam_protected','spam.missing_rights'=>'community.spam_missing_rights',
    ],
    'welcome_key'=>'community.welcome',
    'modules'=>['ai','chat','chat_settings','help','question','settings','spam','summary','translate','welcome'],
    'legacy_reactions'=>false, 'activation_required'=>false, 'passive_activated'=>false,
    'features'=>['ai_chat'=>true,'profanity_filter'=>false,'welcome_enabled'=>false,'delete_join_messages'=>false,
        'bot_guard'=>false,'antispam'=>false,'spam_fuzzy'=>true],
];
