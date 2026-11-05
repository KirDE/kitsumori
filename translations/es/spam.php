<?php

declare(strict_types=1);

return [
    'help' => 'Responde /spam al spam para borrar el mensaje y guardar una regla. El autor solo se expulsa si el bot lo conoce desde hace menos de 24 horas. /unspam ID desactiva la regla.',
    'admin_only' => 'Solo los administradores de este chat y los superadministradores del bot pueden usar este comando.',
    'unspam_usage' => 'Usa /unspam ID: el ID de la regla aparece en la confirmación y en los ajustes antispam.',
    'rule_disabled' => 'Regla {id} desactivada; acciones pendientes canceladas. No se readmite automáticamente a los miembros expulsados.',
    'rule_missing' => 'No se encontró la regla en este chat.',
    'disabled' => 'El antispam está desactivado. Actívalo en /chatsettings antes de usar /spam.',
    'reply_required' => 'Responde /spam a un mensaje de un miembro de este chat. No se admiten mensajes enviados como canales o remitentes anónimos.',
    'roles_unknown' => 'No se pudo verificar el rol del autor. No se ha expulsado a nadie; inténtalo de nuevo.',
    'protected' => 'Este comando no expulsa a administradores, superadministradores ni al propio el bot.',
    'missing_rights' => '⚠️ El antispam necesita permisos confirmados para que el bot expulse miembros y borre mensajes.',
    'trained' => 'Autor expulsado y mensaje borrado. Regla: <code>{id}</code>. Desactivar: /unspam {id}',
    'trained_no_ban' => 'Mensaje borrado y regla guardada. Autor no expulsado: conocido desde hace al menos 24 horas o se desconoce la fecha. Regla: <code>{id}</code>. Desactivar: /unspam {id}',
    'recorded' => 'La acción se ha registrado, pero no se ha completado. Consulta el estado y los reintentos de la regla <code>{id}</code> en /chatsettings.',
    'sample_inactive' => 'La regla {id} está inactiva: el ejemplo contiene una cita, no tiene una huella distinguible o se ha alcanzado el límite de reglas activas. No bloqueará mensajes nuevos.',
    'rules_button' => '🚫 Reglas antispam',
    'rules_title' => '<b>Reglas antispam de este chat: {count}</b>',
    'no_rules' => 'Todavía no hay reglas. Un administrador puede responder /spam a un mensaje de spam.',
    'back_settings' => '← Ajustes del chat',
    'enabled' => 'Activada',
    'inactive' => 'Desactivada',
    'enable_rule' => '✅ Activar regla',
    'disable_rule' => '⛔ Desactivar regla',
    'rule_details' => '<b>Regla {id}</b> — {status}

<pre>{sample}</pre>

Completadas: {done}; pendientes: {pending}; fallidas: {failed}.
Desactivar una regla no readmite automáticamente a los miembros.',
    'anonymous_admin' => 'No puedo verificar la identidad de un remitente anónimo. Envía el comando con tu identidad personal.',
];
