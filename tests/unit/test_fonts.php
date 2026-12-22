<?php
declare(strict_types=1);

/**
 * The vendored fonts must exist and together cover the scripts the UI ships in.
 * The first set of files was Cyrillic-only, so digits and Latin silently fell
 * back to a system font.
 */

/** @return list<array{family:string, file:string, range:string}> */
function font_faces(): array
{
    $root = dirname(__DIR__, 2);
    $css  = (string)file_get_contents($root . '/public/assets/css/base.css');
    preg_match_all('/@font-face\s*\{([^}]*)\}/', $css, $m);
    $faces = [];
    foreach ($m[1] as $body) {
        preg_match("/font-family:\s*'([^']+)'/", $body, $family);
        preg_match("/url\('([^']+)'\)/", $body, $url);
        preg_match('/unicode-range:\s*([^;]+)/', $body, $range);
        $faces[] = [
            'family' => $family[1] ?? '',
            'file'   => $root . '/public' . ($url[1] ?? ''),
            'range'  => trim($range[1] ?? ''),
        ];
    }
    return $faces;
}

function font_range_has(string $range, int $cp): bool
{
    foreach (explode(',', $range) as $part) {
        $b = explode('-', substr(trim($part), 2));
        if ($cp >= hexdec($b[0]) && $cp <= hexdec($b[1] ?? $b[0])) return true;
    }
    return false;
}

it('every font url() in base.css exists', function () {
    $faces = font_faces();
    assert_true($faces !== [], 'no @font-face rules found');
    foreach ($faces as $f) {
        assert_true(is_file($f['file']), 'missing font file ' . $f['file']);
        assert_eq('wOF2', (string)file_get_contents($f['file'], false, null, 0, 4), basename($f['file']) . ' is not woff2');
    }
});

it('each font family covers digits, Latin, Polish and Ukrainian glyphs by unicode-range', function () {
    $chars = mb_str_split('0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyząćęłńóśźżіїєґЯ');
    $ranges = [];
    foreach (font_faces() as $f) {
        $ranges[$f['family']] = ltrim(($ranges[$f['family']] ?? '') . ',' . $f['range'], ',');
    }
    assert_eq(['Manrope', 'JetBrains Mono'], array_keys($ranges));
    foreach ($ranges as $family => $range) {
        foreach ($chars as $c) {
            assert_true(font_range_has($range, mb_ord($c)), "$family: no unicode-range for '$c'");
        }
    }
});
