<?php

$source = file_get_contents(__DIR__ . '/../ChatActions.php');

if (!preg_match(
    "/'keywords'\s*=>\s*\['pmc'\],\s*'reply'\s*=>\s*'https:\/\/t\.me\/babymetall\/4115'/",
    $source
)) {
    fwrite(STDERR, "The PMC keyword must reply with https://t.me/babymetall/4115.\n");
    exit(1);
}

if (str_contains($source, "'reply'    => 'https://t.me/babymetal/4115'")) {
    fwrite(STDERR, "The obsolete PMC link is still configured.\n");
    exit(1);
}

echo "PMC reply test passed.\n";
