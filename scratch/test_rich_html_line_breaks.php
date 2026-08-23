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

$twentyLines = implode("\n", array_fill(0, 20, 'line'));
$twentyOneLines = $twentyLines . "\nline";
if (StringsHelper::shouldCollapseLongResponse($twentyLines)) {
    fwrite(STDERR, "A 20-line Rich Message was collapsed too early.\n");
    exit(1);
}
if (!StringsHelper::shouldCollapseLongResponse($twentyOneLines)) {
    fwrite(STDERR, "A 21-line Rich Message was not collapsed.\n");
    exit(1);
}

$reportedQuestionResponse = implode("\n", array_fill(0, 25, 'answer line'));
if (!StringsHelper::shouldCollapseLongResponse($reportedQuestionResponse)) {
    fwrite(STDERR, "The 25-line /q response was not collapsed.\n");
    exit(1);
}
$reportedExpandable = StringsHelper::collapseMarkdownResponse($reportedQuestionResponse);
if (str_starts_with($reportedExpandable, '<details>')) {
    fwrite(STDERR, "The reported /q response hides its first page.\n");
    exit(1);
}
if (!str_contains($reportedExpandable, '<details><summary>Читать далее</summary>')) {
    fwrite(STDERR, "The reported /q response has no expandable continuation.\n");
    exit(1);
}
if (substr_count($reportedExpandable, 'answer line') !== 25) {
    fwrite(STDERR, "The expandable /q response lost visible or hidden content.\n");
    exit(1);
}
if (StringsHelper::shouldPaginateLongResponse(str_repeat('a', 60000))) {
    fwrite(STDERR, "A 60000-character Rich Message was paginated too early.\n");
    exit(1);
}
if (!StringsHelper::shouldPaginateLongResponse(str_repeat('a', 60001))) {
    fwrite(STDERR, "A Rich Message over 60000 characters was not paginated.\n");
    exit(1);
}

echo "Rich HTML line-break tests passed.\n";
