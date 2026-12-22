<?php
declare(strict_types=1);

use App\Database\Schema\Blueprint;
use App\Database\Schema\Schema;

// Quizzes and step-by-step forms.
//   kind        — form | quiz (a quiz is always staged and ends with contacts)
//   steps_json  — NULL = one-page form; otherwise the ordered list of steps.
//                 Fields stay a flat list in fields_json and point to a step.
//   promo_code / promo_label — shown on the thank-you screen only.
return function (Schema $schema): void {
    $columns = [
        'kind'        => fn(Blueprint $t) => $t->string('kind', 16)->default('form'),
        'steps_json'  => fn(Blueprint $t) => $t->text('steps_json')->nullable(),
        'promo_code'  => fn(Blueprint $t) => $t->string('promo_code', 64)->nullable(),
        'promo_label' => fn(Blueprint $t) => $t->string('promo_label', 200)->nullable(),
    ];
    foreach ($columns as $name => $add) {
        if ($schema->hasColumn('forms', $name)) continue;
        $schema->alterTable('forms', $add);
    }
};
