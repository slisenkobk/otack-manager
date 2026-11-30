<?php
declare(strict_types=1);

// Default pipeline stages and project types (#88), read by the
// 20260830_003_seed_crm_defaults migration. Names are localized once, at
// seeding time, in the installation's language; afterwards admins rename
// them in Settings → Pipeline. Order = board order; «On hold» and «Lost»
// sit last (collapsed on the right of the board).
return [
    // [phase, color, en, uk, pl]
    'stages' => [
        ['lead',    '#8B7C68', 'First contact',          'Перший контакт',         'Pierwszy kontakt'],
        ['lead',    '#7A8B99', 'Brief received',         'ТЗ отримано',            'Brief otrzymany'],
        ['lead',    '#6B7FA8', 'Mockup',                 'Макет',                  'Makieta'],
        ['lead',    '#5A6E9C', 'Offer sent',             'Оферту надіслано',       'Oferta wysłana'],
        ['active',  '#C2410C', 'Offer approved',         'Оферту погоджено',       'Oferta zaakceptowana'],
        ['active',  '#B45309', 'Prepayment',             'Передоплата',            'Przedpłata'],
        ['active',  '#A16207', 'In development',         'У розробці',             'W realizacji'],
        ['active',  '#8A6A1F', 'In review',              'На погодженні',          'Do akceptacji'],
        ['active',  '#6B7A2E', 'Delivered',              'Здано',                  'Oddany'],
        ['won',     '#4D6840', 'Final payment / closed', 'Фінальна оплата / закрито', 'Płatność końcowa / zamknięte'],
        ['on_hold', '#9CA3AF', 'On hold',                'Заморожено',             'Wstrzymany'],
        ['lost',    '#9F1239', 'Lost',                   'Відмова',                'Odmowa'],
    ],
    // [en, uk, pl]
    'types' => [
        ['Landing Page',       'Лендинг',                 'Landing page'],
        ['Corporate Website',  'Корпоративний сайт',      'Strona firmowa'],
        ['E-commerce',         'Інтернет-магазин',        'Sklep internetowy'],
        ['Custom Development', 'Індивідуальна розробка',  'Rozwiązanie na zamówienie'],
        ['Migration',          'Міграція',                'Migracja'],
        ['Other',              'Інше',                    'Inne'],
    ],
    'locales' => ['en', 'uk', 'pl'],
];
