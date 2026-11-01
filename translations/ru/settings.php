<?php

declare(strict_types=1);

return [
    'title' => '<b>Настройки текущего чата</b>',
    'intro' => 'Нажми на функцию, чтобы включить или выключить её.
Отключённые загрузчики не отвечают на ссылки. Настройки не меняют личные права и лимиты.',
    'access_denied' => 'Настройки доступны только администраторам этого чата и суперадминам бота.',
    'load_failed' => 'Не удалось загрузить настройки. Попробуй ещё раз.',
    'invalid_panel' => 'Некорректная панель настроек.',
    'need_admin' => 'Нужны права администратора этого чата или суперадмина бота.',
    'unknown' => 'Неизвестная настройка.',
    'updated' => 'Настройки обновлены.',
    'stale' => 'Панель устарела. Показаны текущие настройки — нажми ещё раз.',
    'save_failed' => 'Не удалось обновить настройки. Обнови панель и проверь текущее состояние.',
    'missing_rights' => '⚠️ Защита включена в настройках, но у Кобы нет подтверждённого права блокировки участников.',
    'language' => '🌐 Язык: {language}',
    'choose_language' => 'Выбери язык сообщений бота в этом чате.',
    'bot_guard' => '🛡 Блокировка ботов от неадминов',
    'media_spotify' => '🎵 Spotify',
    'media_instagram' => '📷 Instagram',
    'media_youtube' => '📺 YouTube',
    'media_tiktok' => '🎬 TikTok',
    'media_facebook' => '📘 Facebook',
    'permission_granted' => 'Права для {name} на функцию {feature} были предоставлены.',
    'permission_revoked' => 'Права для {name} на функцию {feature} были отозваны.',
    'user_permissions' => 'Права для {name}:

',
    'permissions' => 'Права по функциям

',
    'legacy_help' => 'Настройки текущего чата:
/settings_allow_c — включить /c и /chat
/settings_deny_c — выключить /c и /chat
/settings_allow_image_edit — включить /ie, /iec, /ieg и /ieq
/settings_deny_image_edit — выключить редактирование изображений вне исходных BABYMETAL-чатов

/settings_query_user
Обзор всех пользователей бота.

/settings_query_permissions
Запрос назначенных прав пользователей.',
    'antispam' => '🚫 Антиспам по правилам',
    'spam_fuzzy' => '🔎 Похожие спам-сообщения',
];
