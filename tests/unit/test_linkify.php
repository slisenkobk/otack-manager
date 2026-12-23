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

it('linkify_named gives a link its own text and still links bare addresses', function () {
    $a = fn(string $url, string $text) => '<a href="' . $url . '" target="_blank" rel="noopener nofollow">' . $text . '</a>';
    assert_eq(
        'Чи знаєте ви про ' . $a('https://studio.a.test', 'Otack Studio') . '? Див. ' . linkify_a('https://b.test') . '.',
        linkify_named('Чи знаєте ви про [Otack Studio](https://studio.a.test)? Див. https://b.test.')
    );
    assert_eq(
        $a('https://a.test/?a=1&amp;b=2', 'A &amp; &lt;b&gt;') . $a('http://b.test', 'B'),
        linkify_named('[A & <b>](https://a.test/?a=1&b=2)[B](http://b.test)')
    );
});

it('linkify_named makes no link from another scheme, a quote or an empty text', function () {
    foreach (['[x](javascript:alert(1))', '[x](//a.test)', '[x](data:text/html,x)', '[x]', '[x] (y)'] as $s) {
        assert_eq($s, linkify_named($s), $s);
    }
    assert_true(!str_contains(linkify_named('[x](https://a.test/"onclick="alert(1))'), '"onclick'), 'quote stays escaped');
    assert_true(!str_contains(linkify_named('[ ](https://a.test)'), '> </a>'), 'no invisible link');
    assert_eq(e("[x](https://a.test)\xC3"), linkify_named("[x](https://a.test)\xC3"));
});

it('unlink_named leaves the text only', function () {
    assert_eq('А про Otack Pages? Це [ні] конструктор', unlink_named('А про [Otack Pages](https://a.test/x)? Це [ні] конструктор'));
    assert_eq('[x](javascript:alert(1))', unlink_named('[x](javascript:alert(1))'));
});

it('answers and the task body show a question without link markup', function () {
    $fields = [['key' => 'q', 'type' => 'text', 'label' => 'Про [Otack Studio](https://a.test)?']];
    assert_eq('Про Otack Studio?', \App\Service\FormSubmissionValidator::answers($fields, ['q' => 'так'])[0]['label']);
    $body = \App\Service\FormTemplate::renderTaskBody(['title' => 'F'], $fields, ['q' => 'так'], 1);
    assert_true(str_contains($body, '<strong>Про Otack Studio?:</strong>'), $body);
});

it('link markup is matched in linear time on a long text', function () {
    $long = '[' . str_repeat('a', 120000);
    $t = microtime(true);
    assert_eq($long, unlink_named($long));
    assert_eq($long, linkify_named($long));
    assert_true(microtime(true) - $t < 1.0, 'took ' . round(microtime(true) - $t, 2) . ' s');
});
