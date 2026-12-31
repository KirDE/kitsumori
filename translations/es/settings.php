<?php

declare(strict_types=1);

return [
    'timezone' => '🕓 Zona horaria del chat — {zone}',
    'timezone_usage' => 'Usa una zona horaria IANA, por ejemplo <code>/chatsettings timezone Asia/Tokyo</code>. La IA usará la hora local en todos los temas del chat. Usa <code>/chatsettings timezone reset</code> para volver a la zona horaria del bot ({zone}).',
    'timezone_reset' => 'Usar la zona horaria del bot ({zone})',
    'timezone_invalid' => 'Zona horaria desconocida. El ajuste no ha cambiado.',
    'ai_chat' => '🤖 Chat con IA (/q, /c, Bot)',
    'mentions' => '💬 Cómo dirigirse al bot',
    'mentions_enabled' => 'Responder a menciones',
    'mentions_profile' => 'Nombres y patrones del perfil — <code>{names}</code>',
    'mentions_custom' => 'Nombres en este chat — <code>{names}</code>',
    'mentions_none' => 'ninguno',
    'mentions_clear' => 'Ignorar los nombres',
    'mentions_restore' => 'Restaurar nombres del perfil',
    'mentions_reset' => 'Restablecer todos los ajustes de menciones',
    'mentions_usage' => 'Para cambiar los nombres y alias, sepáralos con comas en <code>/chatsettings mentions names NOMBRE, ALIAS</code>.

El primer botón controla todas las menciones. El segundo activa las respuestas al @usuario del bot. Los comandos /q y /question funcionan independientemente de estos botones.',
    'mentions_invalid' => 'Revisa el comando. Usa hasta {count} nombres de {length} caracteres como máximo cada uno. Empieza con una letra o un número. Los ajustes no han cambiado.',
    'image_generation' => '🎨 Herramientas de imagen',
    'profanity_filter' => '🤬 Filtro de lenguaje ofensivo',

    'delete_join_messages' => '🧹 Borrar mensajes de entrada y salida',
    'join_missing_rights' => '⚠️ Para borrar mensajes de entrada y salida, Bot necesita ser administrador con permiso para borrar mensajes.',
    'welcome_enabled' => '👋 Dar la bienvenida',
    'welcome_editor' => '✏️ Texto de bienvenida',
    'welcome_usage' => 'Usa /setwelcome TEXTO (hasta 1000 caracteres). Inserta <code>{placeholder}</code> para el nombre. /setwelcome default restaura el texto original. Activa o desactiva la bienvenida en /chatsettings.',
    'welcome_default' => 'Bienvenida predeterminada',
    'welcome_current' => 'Texto actual:
<pre>{text}</pre>',
    'welcome_too_long' => 'La bienvenida no debe superar los 1000 caracteres.',
    'title' => '<b>Ajustes de este chat</b>',
    'intro' => 'Pulsa una función para activarla o desactivarla.
Los descargadores desactivados ignoran los enlaces. Los ajustes no cambian los permisos ni los límites personales.',
    'access_denied' => 'Solo los administradores de este chat y los superadministradores del bot pueden acceder a los ajustes.',
    'private_command' => 'El bot no es administrador del grupo. Para abrir el panel, elige el comando privado /chatsettings en tu menú personal del bot en ese grupo.',
    'load_failed' => 'No se pudieron cargar los ajustes. Inténtalo de nuevo.',
    'invalid_panel' => 'Panel de ajustes no válido.',
    'need_admin' => 'Debes ser administrador de este chat o superadministrador del bot.',
    'unknown' => 'Ajuste desconocido.',
    'updated' => 'Ajustes actualizados.',
    'stale' => 'Este panel está desactualizado. Se muestran los ajustes actuales; pulsa de nuevo.',
    'save_failed' => 'No se pudieron actualizar los ajustes. Actualiza el panel y comprueba el estado actual.',
    'missing_rights' => '⚠️ La protección está activada, pero no se ha podido confirmar que Bot tenga permiso para expulsar miembros.',
    'language' => '🌐 Idioma: {language}',
    'choose_language' => 'Elige el idioma de los mensajes del bot en este chat.',
    'bot_guard' => '🛡 Bloquear bots añadidos por no administradores',
    'media_spotify' => '🎵 Spotify',
    'media_instagram' => '📷 Instagram',
    'media_youtube' => '📺 YouTube',
    'media_tiktok' => '🎬 TikTok',
    'media_facebook' => '📘 Facebook',
    'media_twitter' => '𝕏 X / Twitter',
    'media_pinterest' => '📌 Pinterest',
    'media_threads' => '🧵 Threads',
    'permission_granted' => 'Se ha concedido a {name} permiso para usar {feature}.',
    'permission_revoked' => 'Se ha revocado a {name} el permiso para usar {feature}.',
    'user_unconfirmed' => 'No se pudo confirmar que {name} sea el nombre de usuario actual de alguien conocido por el bot. Usa el ID numérico de Telegram.',
    'user_permissions' => 'Permisos de {name}:

',
    'permissions' => 'Permisos por función

',
    'legacy_help' => 'Ajustes de este chat:
/settings_allow_c — activar /c y /chat
/settings_deny_c — desactivar /c y /chat
/settings_allow_image_edit — activar /ie, /iec, /ieg e /ieq
/settings_deny_image_edit — desactivar la edición de imágenes fuera de los chats autorizados

/settings_query_user
Mostrar todos los usuarios del bot.

/settings_query_permissions
Mostrar los permisos asignados a los usuarios.',
    'antispam' => '🚫 Antispam por reglas',
    'spam_fuzzy' => '🔎 Mensajes de spam similares',
];
