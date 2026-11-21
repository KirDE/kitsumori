<?php
return [
    'part' => 'Part {current}/{total}',
    'help' => 'LRCLIB lyrics: /lyrics (/l) Artist | Title [| Album | Seconds], /lyrics_id_123, or reply to audio.',
    'usage' => 'Exact search: /lyrics Artist | Title
Refine: /lyrics Artist | Title | Album | Seconds
Select a record: /lyrics_id_123
Without arguments, reply to audio containing artist and title.',
    'choose' => 'Candidate records found. Select one using its command below:',
    'refine' => 'More versions exist. Specify an album or duration.',
    'not_found' => 'No matching LRCLIB record found. Check artist/title or refine the version.',
    'needs_query' => 'Artist and song title are required.',
    'invalid_query' => 'Check the search parameters: /lyrics Artist | Title',
    'unavailable' => 'LRCLIB is temporarily unavailable. Try again later.',
    'authentication_failed' => 'LRCLIB rejected access. The configured API key needs checking.',
    'rate_limited' => 'LRCLIB is rate limiting requests. Try again later.',
    'invalid_response' => 'LRCLIB returned an invalid response. Try again later.',
    'retry' => 'Retry no earlier than in {seconds} seconds.',
    'instrumental' => 'This record is marked as instrumental.',
    'lyrics_missing' => 'The record exists but has no lyrics.',
];
