<?php

declare(strict_types=1);

return [
    'timezone' => '🕓 Часовой пояс чата — {zone}',
    'timezone_usage' => 'Укажи название часового пояса IANA, например <code>/chatsettings timezone Asia/Tokyo</code>. ИИ будет учитывать местное время во всех темах чата. Чтобы вернуть часовой пояс бота ({zone}), используй <code>/chatsettings timezone reset</code>.',
    'timezone_reset' => 'Вернуть часовой пояс бота ({zone})',
    'timezone_invalid' => 'Неизвестный часовой пояс. Настройка не изменилась.',
    'ai_chat' => '🤖 ИИ-чат (/q, /c, Бот)',
    'mentions' => '💬 Обращения к боту',
    'mentions_enabled' => 'Отвечать на обращения',
    'mentions_profile' => 'Имена и шаблоны из профиля — <code>{names}</code>',
    'mentions_custom' => 'Имена в этом чате — <code>{names}</code>',
    'mentions_none' => 'нет',
    'mentions_clear' => 'Не реагировать на имена',
    'mentions_restore' => 'Вернуть имена из профиля',
    'mentions_reset' => 'Сбросить все настройки обращений',
    'mentions_usage' => 'Чтобы заменить имена и псевдонимы, перечисли их через запятую в команде <code>/chatsettings mentions names ИМЯ, ПСЕВДОНИМ</code>.

Первый переключатель управляет всеми обращениями. Второй включает ответы на @имя бота. Команды /q и /question работают независимо от этих переключателей.',
    'mentions_invalid' => 'Проверь команду. Можно задать до {count} имён длиной до {length} символов каждое. Начинай с буквы или цифры. Настройки не изменились.',
    'image_generation' => '🎨 Работа с изображениями',
    'profanity_filter' => '🤬 Фильтр мата',

    'delete_join_messages' => '🧹 Удалять сообщения о вступлении и выходе',
    'join_missing_rights' => '⚠️ Для удаления сообщений о вступлении и выходе боту нужны права администратора на удаление сообщений.',
    'welcome_enabled' => '👋 Приветствие новых участников',
    'welcome_editor' => '✏️ Текст приветствия',
    'welcome_usage' => 'Используй /setwelcome ТЕКСТ (до 1000 символов). Для имени участника вставь <code>{placeholder}</code>. /setwelcome default — вернуть стандартный текст. Включение и выключение — в /chatsettings.',
    'welcome_default' => 'Стандартное приветствие',
    'welcome_current' => 'Текущий текст:
<pre>{text}</pre>',
    'welcome_too_long' => 'Текст приветствия должен быть не длиннее 1000 символов.',
    'title' => '<b>Настройки текущего чата</b>',
    'intro' => 'Нажми на функцию, чтобы включить или выключить её.
Отключённые загрузчики не отвечают на ссылки. Настройки не меняют личные права и лимиты.',
    'access_denied' => 'Настройки доступны только администраторам этого чата и суперадминам бота.',
    'private_command' => 'У бота нет прав администратора в группе. Чтобы открыть панель, выбери приватную команду /chatsettings в персональном меню бота в этой группе.',
    'load_failed' => 'Не удалось загрузить настройки. Попробуй ещё раз.',
    'invalid_panel' => 'Некорректная панель настроек.',
    'need_admin' => 'Нужны права администратора этого чата или суперадмина бота.',
    'unknown' => 'Неизвестная настройка.',
    'updated' => 'Настройки обновлены.',
    'stale' => 'Панель устарела. Показаны текущие настройки — нажми ещё раз.',
    'save_failed' => 'Не удалось обновить настройки. Обнови панель и проверь текущее состояние.',
    'missing_rights' => '⚠️ Защита включена в настройках, но у бота нет подтверждённого права блокировки участников.',
    'language' => '🌐 Язык: {language}',
    'choose_language' => 'Выбери язык сообщений бота в этом чате.',
    'bot_guard' => '🛡 Блокировка ботов от неадминов',
    'media_spotify' => '🎵 Spotify',
    'media_instagram' => '📷 Instagram',
    'media_youtube' => '📺 YouTube',
    'media_tiktok' => '🎬 TikTok',
    'media_facebook' => '📘 Facebook',
    'media_twitter' => '𝕏 X / Twitter',
    'media_pinterest' => '📌 Pinterest',
    'media_threads' => '🧵 Threads',
    'permission_granted' => 'Права для {name} на функцию {feature} были предоставлены.',
    'permission_revoked' => 'Права для {name} на функцию {feature} были отозваны.',
    'user_unconfirmed' => 'Не удалось подтвердить, что {name} — текущее имя известного боту пользователя. Укажите числовой Telegram ID.',
    'user_permissions' => 'Права для {name}:

',
    'permissions' => 'Права по функциям

',
    'legacy_help' => 'Настройки текущего чата:
/settings_allow_c — включить /c и /chat
/settings_deny_c — выключить /c и /chat
/settings_allow_image_edit — включить /ie, /iec, /ieg и /ieq
/settings_deny_image_edit — выключить редактирование за пределами разрешённых чатов

/settings_query_user
Обзор всех пользователей бота.

/settings_query_permissions
Запрос назначенных прав пользователей.',
    'antispam' => '🚫 Антиспам по правилам',
    'spam_fuzzy' => '🔎 Похожие спам-сообщения',
];
