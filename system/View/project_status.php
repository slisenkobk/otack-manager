<?php
declare(strict_types=1);

/**
 * Allowed values of projects.status, in tab order. Centralized so the
 * controllers, the API, the views and the queries agree.
 *
 * `on_hold` here is the project's own status ("On hold" tab, auto-archived
 * after ProjectAutoArchive::MONTHS). It is unrelated to crm_stages.phase
 * `on_hold`, which is a pipeline column: neither changes the other.
 *
 * @return list<string>
 */
function project_status_codes(): array
{
    return ['active', 'planning', 'under_review', 'on_hold', 'archived'];
}

/**
 * Returns the list of project statuses as `code => translated label`.
 * The keys are the underlying values stored in the DB; the labels are
 * resolved via the i18n catalog so they follow the active locale.
 */
function project_statuses(): array
{
    $out = [];
    foreach (project_status_codes() as $code) $out[$code] = t('status.project.' . $code);
    return $out;
}

function project_status_label(?string $status): string
{
    $code = (string)$status;
    if ($code === '') return '';
    $label = t('status.project.' . $code);
    return $label !== 'status.project.' . $code ? $label : ucfirst($code);
}
