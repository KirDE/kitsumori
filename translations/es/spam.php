<?php

declare(strict_types=1);

return [
    'help' => 'Responde /spam al spam para borrar el mensaje y guardar una regla. Se expulsa al autor si el bot lo conoce desde hace menos de 24 horas o ha recibido menos de 20 mensajes suyos. /unspam ID desactiva la regla.',
    'admin_only' => 'Solo los administradores de este chat y los superadministradores del bot pueden usar este comando.',
    'unspam_usage' => 'Usa /unspam ID: el ID de la regla aparece en la confirmación y en los ajustes antispam.',
    'rule_disabled' => 'Regla {id} desactivada; acciones pendientes canceladas. No se readmite automáticamente a los miembros expulsados.',
    'rule_missing' => 'No se encontró la regla en este chat.',
    'disabled' => 'El antispam está desactivado. Actívalo en /chatsettings antes de usar /spam.',
    'reply_required' => 'Responde /spam a un mensaje de un miembro de este chat. No se admiten mensajes enviados como canales o remitentes anónimos.',
    'roles_unknown' => 'No se pudo verificar el rol del autor. No se ha expulsado a nadie; inténtalo de nuevo.',
    'protected' => 'Este comando no expulsa a administradores, superadministradores ni al propio el bot.',
    'missing_rights' => '⚠️ El antispam necesita permisos confirmados para que el bot expulse miembros y borre mensajes.',
    'trained' => 'Autor expulsado y mensaje borrado. {reason} Regla: <code>{id}</code>. Desactivar: /unspam {id}',
    'trained_no_ban' => 'Mensaje borrado y regla guardada sin una nueva expulsión. {reason} Regla: <code>{id}</code>. Desactivar: /unspam {id}',
    'ban_reason_recent_acquaintance' => 'El bot conoce al autor desde hace menos de 24 horas.',
    'ban_reason_few_messages' => 'El autor ha enviado menos de 20 mensajes.',
    'ban_reason_established' => 'El autor ha enviado al menos 20 mensajes y no cumple la condición de menos de 24 horas.',
    'ban_reason_duplicate' => 'Se borró una copia del mensaje señalado con /spam.',
    'ban_reason_already_banned' => 'El autor ya estaba expulsado.',
    'ban_reason_unavailable' => 'No se registró el motivo.',
    'debug_banned' => '🚫 Expulsión por spam',
    'debug_deleted' => '🗑 Spam borrado sin una nueva expulsión',
    'debug_notice' => "{outcome} · {bot}\nChat: {source} [{chat}]\nAutor: {author} [id {user}]\nComprobación: {method}\nMotivo: {reason}\nMensaje borrado:",
    'debug_profile_evidence' => 'Evidencia del perfil: {evidence}',
    'undo_ban' => 'Anular expulsión',
    'ban_undone' => 'Expulsión anulada.',
    'undo_failed' => 'No se pudo anular la expulsión. Inténtalo de nuevo.',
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
