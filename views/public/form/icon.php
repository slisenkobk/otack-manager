<?php
// Inline SVG icons of the public pages: $icon = require __DIR__ . '/icon.php';
return static function (string $name): string {
    static $paths = [
        'next' => '<path d="M4 10h12m-5-5 5 5-5 5"/>',
        'back' => '<path d="M16 10H4m5-5-5 5 5 5"/>',
        'ok'   => '<path d="m4 10.5 4 4 8-9"/>',
        'err'  => '<circle cx="10" cy="10" r="8"/><path d="M10 6v5m0 3v.01"/>',
        'copy' => '<rect x="7" y="7" width="10" height="10" rx="2"/><path d="M13 7V5a2 2 0 0 0-2-2H5a2 2 0 0 0-2 2v6a2 2 0 0 0 2 2h2"/>',
    ];
    return '<svg class="pf-i-' . $name . '" viewBox="0 0 20 20" aria-hidden="true">' . $paths[$name] . '</svg>';
};
