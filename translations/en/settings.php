<?php

declare(strict_types=1);

return [
    'timezone' => '🕓 Chat time zone — {zone}',
    'timezone_usage' => 'Use an IANA time zone name, for example <code>/chatsettings timezone Asia/Tokyo</code>. AI uses local time across all chat topics. Use <code>/chatsettings timezone reset</code> to restore the bot default ({zone}).',
    'timezone_reset' => 'Use bot default ({zone})',
    'timezone_invalid' => 'Unknown time zone. The setting is unchanged.',
    'ai_chat' => '🤖 AI chat (/q, /c, Bot)',
    'mentions' => '💬 How to address the bot',
    'mentions_enabled' => 'Respond to mentions',
    'mentions_profile' => 'Profile names and patterns — <code>{names}</code>',
    'mentions_custom' => 'Names in this chat — <code>{names}</code>',
    'mentions_none' => 'none',
    'mentions_clear' => 'Ignore names',
    'mentions_restore' => 'Restore profile names',
    'mentions_reset' => 'Reset all mention settings',
    'mentions_usage' => 'Replace the names and aliases with a comma-separated list using <code>/chatsettings mentions names NAME, ALIAS</code>.

The first switch controls all mentions. The second enables replies to the bot’s @username. The /q and /question commands work independently of these switches.',
    'mentions_invalid' => 'Check the command. Use up to {count} names of at most {length} characters each. Start with a letter or digit. Settings are unchanged.',
    'image_generation' => '🎨 Image tools',
    'profanity_filter' => '🤬 Profanity filter',

    'delete_join_messages' => '🧹 Delete join and leave messages',
    'join_missing_rights' => '⚠️ Deleting join and leave messages requires Bot to be an administrator with permission to delete messages.',
    'welcome_enabled' => '👋 Welcome new members',
    'welcome_editor' => '✏️ Welcome message text',
    'welcome_usage' => 'Use /setwelcome TEXT (up to 1000 characters). Insert <code>{placeholder}</code> for the member’s name. /setwelcome default restores the default text. Enable or disable it in /chatsettings.',
    'welcome_default' => 'Default welcome message',
    'welcome_current' => 'Current text:
<pre>{text}</pre>',
    'welcome_too_long' => 'The welcome message must not exceed 1000 characters.',
    'title' => '<b>Current chat settings</b>',
    'intro' => 'Tap a feature to turn it on or off.
Disabled downloaders ignore links. Settings do not change personal permissions or limits.',
    'access_denied' => 'Settings are available only to this chat’s administrators and the bot’s superadmins.',
    'private_command' => 'The bot is not a group administrator. To open the panel, choose the private /chatsettings command from your bot menu in that group.',
    'load_failed' => 'Could not load settings. Please try again.',
    'invalid_panel' => 'Invalid settings panel.',
    'need_admin' => 'You must be an administrator of this chat or a bot superadmin.',
    'unknown' => 'Unknown setting.',
    'updated' => 'Settings updated.',
    'stale' => 'This panel is outdated. Current settings are shown — please tap again.',
    'save_failed' => 'Could not update settings. Refresh the panel and check the current state.',
    'missing_rights' => '⚠️ Protection is enabled, but Bot’s permission to ban members could not be confirmed.',
    'language' => '🌐 Language: {language}',
    'choose_language' => 'Choose the language of bot messages in this chat.',
    'bot_guard' => '🛡 Block bots added by non-admins',
    'media_spotify' => '🎵 Spotify',
    'media_instagram' => '📷 Instagram',
    'media_youtube' => '📺 YouTube',
    'media_tiktok' => '🎬 TikTok',
    'media_facebook' => '📘 Facebook',
    'media_twitter' => '𝕏 X / Twitter',
    'media_pinterest' => '📌 Pinterest',
    'media_threads' => '🧵 Threads',
    'permission_granted' => 'Permission for {name} to use {feature} was granted.',
    'permission_revoked' => 'Permission for {name} to use {feature} was revoked.',
    'user_unconfirmed' => 'Could not confirm that {name} is the current username of a user known to the bot. Use the numeric Telegram ID.',
    'user_permissions' => 'Permissions for {name}:

',
    'permissions' => 'Permissions by feature

',
    'legacy_help' => 'Current chat settings:
/settings_allow_c — enable /c and /chat
/settings_deny_c — disable /c and /chat
/settings_allow_image_edit — enable /ie, /iec, /ieg and /ieq
/settings_deny_image_edit — disable image editing outside approved chats

/settings_query_user
List all bot users.

/settings_query_permissions
List assigned user permissions.',
    'antispam' => '🚫 Learned antispam',
    'spam_fuzzy' => '🔎 Similar spam messages',
];
