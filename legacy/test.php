<?php
require __DIR__ . '/vendor/autoload.php';

use Symfony\Component\String\UnicodeString;

$chars = [
'⏰',
'🕰️',
'⏲️',
'🕖',
'🕙',
'🕕',
'🕘',
'🕒',
'🕗',
'🕑',
'🕛',
'🕐',
'🕓',
'🕔',
'🕚',
'🕢',
'🕡',
'🕠',
'🕜',
'🕟',
'',
];

foreach ($chars as $c) {
    echo $c,
        "\t", new Symfony\Component\String\UnicodeString($c)->codePointsAt(0)[0],
        "\t", preg_replace_callback('/[\x{80}-\x{10FFFF}]/u', static fn($m) => sprintf("&#x%s;", strtoupper(ltrim(bin2hex(iconv('UTF-8', 'UCS-4', $m[0])), "0"))), $c),
        "\n"
    ;
}

$code = 61463;

for ($i = $code-5; $i <= $code+5; ++$i) {
    $s = UnicodeString::fromCodePoints($i);
    $c = $s->toString();
    echo $c,
        "\t", new Symfony\Component\String\UnicodeString($c)->codePointsAt(0)[0],
        "\t", preg_replace_callback('/[\x{80}-\x{10FFFF}]/u', static fn($m) => sprintf("&#x%s;", strtoupper(ltrim(bin2hex(iconv('UTF-8', 'UCS-4', $m[0])), "0"))), $c),
        "\n"
    ;
}
