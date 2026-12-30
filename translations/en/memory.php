<?php
return [
    'saved' => "Here is what I remember about you.\n{memory}",
    'entries' => 'Selected entries with sources. Search the chat history for more.',
    'entry' => '{kind}/{modality} {date} — {title} — {content} [memory ID {id}, sources {sources}]',
    'empty' => 'I have no long-term memories about you yet.',
    'usage' => 'To delete one entry, send /q forget ID using the 64-character hexadecimal ID from /q memory. To delete all your memories, send /q forget.',
    'removed' => 'I deleted that memory.',
    'missing' => 'I found no entry you can delete with that ID.',
    'cleared' => 'I deleted your long-term memories. The original chat messages remain in the archive.',
];
