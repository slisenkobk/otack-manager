<?php
declare(strict_types=1);

function linkify_a(string $url): string
{
    return '<a href="' . $url . '" target="_blank" rel="noopener nofollow">' . $url . '</a>';
}

it('linkify escapes markup around and inside a link', function () {
    assert_eq('&lt;script&gt;alert(1)&lt;/script&gt;', linkify('<script>alert(1)</script>'));
    assert_eq(
        '&lt;b&gt;' . linkify_a('https://a.test/x') . '&lt;/b&gt;',
        linkify('<b>https://a.test/x</b>')
    );
    assert_eq(linkify_a('https://a.test/?a=1&amp;b=2'), linkify('https://a.test/?a=1&b=2'));
});

it('linkify keeps quotes out of the href', function () {
    assert_eq(
        linkify_a('https://a.test/') . '&quot; onmouseover=&quot;alert(1)',
        linkify('https://a.test/" onmouseover="alert(1)')
    );
    assert_eq('&#039;' . linkify_a('https://a.test') . '&#039;', linkify("'https://a.test'"));
    assert_eq('«' . linkify_a('https://a.test') . '»', linkify('«https://a.test»'));
});

it('linkify ignores every scheme except http and https', function () {
    foreach (['javascript:alert(1)', 'data:text/html,x', 'ftp://a.test', 'mailto:a@a.test', '//a.test', 'www.a.test', 'https://'] as $s) {
        assert_eq($s, linkify($s), $s);
    }
    assert_eq(linkify_a('HTTP://A.TEST'), linkify('HTTP://A.TEST'));
});

it('linkify leaves trailing punctuation and closing brackets outside the link', function () {
    foreach (['.', ',', ';', ':', '!', '?', ')', ']', '}', '…', '?!', ').'] as $p) {
        assert_eq(linkify_a('https://a.test/p') . $p, linkify('https://a.test/p' . $p), $p);
    }
    assert_eq('(' . linkify_a('https://a.test/') . ')', linkify('(https://a.test/)'));
});

it('linkify handles Cyrillic around and inside a link', function () {
    assert_eq(
        'Дивіться ' . linkify_a('https://a.test/сторінка') . ', будь ласка',
        linkify('Дивіться https://a.test/сторінка, будь ласка')
    );
    assert_eq('Тут:' . linkify_a('https://a.test') . ' — опис', linkify('Тут:https://a.test — опис'));
});

it('linkify turns several links into several anchors', function () {
    assert_eq(
        linkify_a('https://a.test') . ' і ' . linkify_a('http://b.test/x') . '.' . "\n" . linkify_a('https://c.test'),
        linkify("https://a.test і http://b.test/x.\nhttps://c.test")
    );
});
