<?php

declare(strict_types=1);

return [
    'file_reply' => 'Responde con /if a una imagen enviada por Bot.',
    'original_missing' => 'No se encontró el archivo original de esta imagen o ya no está disponible.',
    'send_failed' => 'No se pudo enviar el archivo original. Inténtalo de nuevo.',
    'edit_disabled' => 'La edición de imágenes está desactivada en este chat. Un administrador del bot puede activarla con /settings_allow_image_edit.',
    'reply_required' => 'Responde a la imagen que quieres editar o pon el comando en el pie de un álbum de imágenes.',
    'album_unavailable' => 'No se pudieron reunir las imágenes del álbum. Vuelve a intentarlo respondiendo a una imagen del álbum con el comando.',
    'no_image' => 'El mensaje al que respondes no contiene ninguna imagen.',
    'fetch_failed' => 'No se pudo obtener la imagen. Inténtalo de nuevo.',
    'too_large' => 'Las imágenes son demasiado grandes. El máximo es {each} MB por archivo y {total} MB en total.',
    'payment_failed' => 'No se pudieron cobrar {currency}, así que no se creó ninguna imagen. Inténtalo más tarde.',
    'wallet_missing' => 'Todavía no tienes una cartera. ¡Escribe algo en el chat para ganar {currency}!',
    'insufficient' => 'No tienes suficientes {currency}. {emoji} Coste: <b>{cost}</b> {currency}.
Saldo: <b>{balance}</b>',
    'error_safety' => '{provider} rechazó la solicitud mediante su filtro de seguridad{reason}. No se creó ninguna imagen ni se cobraron {currency}.',
    'error_quota' => 'Se agotó la cuota o el saldo de API de {provider}. No se creó ninguna imagen ni se cobraron {currency}. Un administrador debe revisar la facturación y los límites.',
    'error_authentication' => '{provider} rechazó la autenticación de API. No se cobraron {currency}. Un administrador debe revisar la clave y los permisos.',
    'error_rate_limit' => '{provider} limitó temporalmente la frecuencia de solicitudes. Inténtalo más tarde. No se cobraron {currency}.',
    'error_transport' => 'La conexión con {provider} falló o agotó el tiempo de espera. No se recibió ninguna imagen ni se cobraron {currency}. Inténtalo más tarde.',
    'error_temporary' => 'Error temporal del servicio {provider}. No se creó ninguna imagen ni se cobraron {currency}. Inténtalo más tarde.',
    'error_input' => '{provider} rechazó la imagen o los parámetros de entrada. Revisa el formato y el tamaño del archivo. No se cobraron {currency}.',
    'error_provider' => '{provider} no devolvió una imagen en el formato esperado. No se cobraron {currency}. El fallo se registró para su diagnóstico.',
];
