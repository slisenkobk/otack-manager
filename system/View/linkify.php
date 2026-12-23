<?php
declare(strict_types=1);

/**
 * Escape plain user text and turn http(s) URLs in it into links that open in a
 * new tab. Returns HTML: for element content only — never for <title> or an
 * attribute. Trailing punctuation and a closing bracket stay outside the link.
 * Inside a <label> a click on the link does not activate the control (the HTML
 * spec excludes interactive descendants), so options need no extra script.
 */
function linkify(string $text): string
{
    // Odd parts are URLs, even parts are the text between them.
    $parts = preg_split('~\b(https?://[^\s<>"\'«»“”„]+)~iu', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
    if ($parts === false) return e($text); // invalid UTF-8

    $out  = '';
    $tail = '';
    foreach ($parts as $i => $part) {
        if ($i % 2 === 0) {
            $out .= e($tail . $part);
            $tail = '';
            continue;
        }
        $url  = preg_replace('~[.,;:!?…—–)\]}’]+$~u', '', $part);
        $tail = substr($part, strlen($url));
        if (preg_match('~^https?://$~i', $url)) { // nothing but the scheme
            $out .= e($url);
            continue;
        }
        $out .= '<a href="' . e($url) . '" target="_blank" rel="noopener nofollow">' . e($url) . '</a>';
    }
    return $out;
}

/** `[text](https://…)`: a link with its own text, in question labels, step titles and notes.
    The lookahead refuses a blank text and keeps the match linear on long input. */
const NAMED_LINK = '~\[(?=[^\S\r\n]*[^\[\]\s])([^\[\]\r\n]+)\]\((https?://[^\s<>"\'()]+)\)~iu';

/** linkify() that also understands NAMED_LINK. Returns HTML, same rules of use. */
function linkify_named(string $text): string
{
    // Text, link text, URL, text, link text, URL, …
    $parts = preg_split(NAMED_LINK, $text, -1, PREG_SPLIT_DELIM_CAPTURE);
    if ($parts === false) return e($text); // invalid UTF-8

    $out = '';
    for ($i = 0, $n = count($parts); $i < $n; $i += 3) {
        $out .= linkify($parts[$i]);
        if (isset($parts[$i + 2])) {
            $out .= '<a href="' . e($parts[$i + 2]) . '" target="_blank" rel="noopener nofollow">' . e($parts[$i + 1]) . '</a>';
        }
    }
    return $out;
}

/** The same text without link markup, for places that show it as plain text. Not escaped. */
function unlink_named(string $text): string
{
    return preg_replace(NAMED_LINK, '$1', $text) ?? $text;
}
