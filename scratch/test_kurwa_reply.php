<?php

$source = file_get_contents(__DIR__ . '/../ChatActions.php');

if (!preg_match(
    "/'keywords'\s*=>\s*\['kurwa', '\x{043A}\x{0443}\x{0440}\x{0432}\x{0430}'\],\s*'reply'\s*=>\s*'Bobr'/u",
    $source
)) {
    fwrite(STDERR, "The kurwa keyword reply must be Bobr.\n");
    exit(1);
}

if (str_contains($source, "'reply'    => 'Bober'")) {
    fwrite(STDERR, "The obsolete Bober spelling is still configured.\n");
    exit(1);
}

echo "Kurwa reply test passed.\n";
