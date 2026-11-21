<?php
return [
    'part' => 'Parte {current}/{total}',
    'help' => 'Letras de LRCLIB: /lyrics (/l) Artista | Título [| Álbum | Segundos], /lyrics_id_123 o responde a un audio.',
    'usage' => 'Búsqueda exacta: /lyrics Artista | Título
Precisar: /lyrics Artista | Título | Álbum | Segundos
Elegir registro: /lyrics_id_123
Sin argumentos, responde a un audio con artista y título.',
    'choose' => 'Se encontraron registros posibles. Elige uno con su comando:',
    'refine' => 'Hay más versiones. Especifica el álbum o la duración.',
    'not_found' => 'No se encontró un registro coincidente en LRCLIB. Comprueba artista/título o precisa la versión.',
    'needs_query' => 'Se necesitan el artista y el título.',
    'invalid_query' => 'Comprueba los parámetros: /lyrics Artista | Título',
    'unavailable' => 'LRCLIB no está disponible temporalmente. Inténtalo más tarde.',
    'authentication_failed' => 'LRCLIB rechazó el acceso. Hay que revisar la clave API configurada.',
    'rate_limited' => 'LRCLIB está limitando las solicitudes. Inténtalo más tarde.',
    'invalid_response' => 'LRCLIB devolvió una respuesta no válida. Inténtalo más tarde.',
    'retry' => 'Reintenta después de {seconds} segundos como mínimo.',
    'instrumental' => 'Este registro está marcado como instrumental.',
    'lyrics_missing' => 'El registro existe, pero no contiene letras.',
];
