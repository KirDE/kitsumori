<?php

require_once dirname(__DIR__) . '/Helpers/StringsHelper.php';

use kirde\KobametalBot\Helpers\StringsHelper;

$stats = "📊 <b>За последние сутки:</b>\n\n💬 <b>Текстовые сообщения:</b> User — 72 шт.\n📷 <b>Фотографии:</b> User — 25 шт.";
$expectedStats = "📊 <b>За последние сутки:</b><br><br>💬 <b>Текстовые сообщения:</b> User — 72 шт.<br>📷 <b>Фотографии:</b> User — 25 шт.";

$eva = "Ева скрывается среди них:\n\n<a href=\"tg://user?id=1\">Первая</a>\n<a href=\"tg://user?id=2\">Вторая</a>";
$expectedEva = "Ева скрывается среди них:<br><br><a href=\"tg://user?id=1\">Первая</a><br><a href=\"tg://user?id=2\">Вторая</a>";

$blocks = "<p>Первый абзац</p>\n<p>Второй абзац</p>";
$pre = "<pre>line 1\nline 2</pre>\n<p>После кода</p>";

$cases = [
    [$stats, $expectedStats],
    [$eva, $expectedEva],
    [$blocks, $blocks],
    [$pre, $pre],
];

foreach ($cases as [$input, $expected]) {
    $actual = StringsHelper::preserveHtmlLineBreaksForRichMessage($input);
    if ($actual !== $expected) {
        fwrite(STDERR, "Expected:\n$expected\nActual:\n$actual\n");
        exit(1);
    }
}

echo "Rich HTML line-break tests passed.\n";
