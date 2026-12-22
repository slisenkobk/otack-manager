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
