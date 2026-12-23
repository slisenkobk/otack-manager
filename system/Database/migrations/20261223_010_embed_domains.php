<?php
declare(strict_types=1);

use App\Database\Schema\Blueprint;
use App\Database\Schema\Schema;

// Sites that may show a form / quiz / poll in an iframe: JSON array of hosts,
// see App\Http\FrameEmbed. Until now one list in the code served all of them;
// rows that exist at this moment take it over, so nothing embedded today breaks.
//
// Re-runnable: NULL means "older than this column". The app always writes an
// array ('[]' for an empty list), so a second run cannot fill in a new row.
return function (Schema $schema): void {
    $current = json_encode(['neoweblab.eu', 'shop.otack.com.ua', 'shop.otack.eu']);
    foreach (['forms', 'polls'] as $table) {
        if (!$schema->hasColumn($table, 'embed_domains')) {
            $schema->alterTable($table, fn(Blueprint $t) => $t->text('embed_domains')->nullable());
        }
        $schema->pdo()->prepare("UPDATE $table SET embed_domains = ? WHERE embed_domains IS NULL")->execute([$current]);
    }
};
