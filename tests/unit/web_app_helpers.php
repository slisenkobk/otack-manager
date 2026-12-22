<?php
declare(strict_types=1);

// Shared harness for web controller tests that render whole pages: on top of
// _crm_setup() it wires the DI container to the test DB for one callback.

require_once __DIR__ . '/crm_helpers.php';

use App\App;
use App\Bootstrap\Container;
use App\Http\Request;

/**
 * Run $fn with php://input = json($body) and the container signed in as $user;
 * returns what was echoed. The container's previous state comes back after.
 */
function _web_run(array $s, ?array $user, callable $fn, array $body = []): string
{
    $state = [];
    foreach ((new ReflectionClass(App::class))->getProperties(ReflectionProperty::IS_STATIC) as $p) $state[] = [$p, $p->getValue()];
    App::reset();
    i18n_reset_cache();
    try {
        $store = $user ? ['user_id' => (int)$user['id']] : [];
        Container::registerCore();
        Container::registerHttp($store, new \App\Http\Csrf($store), new \App\Auth\SessionManager());
        App::singleton('db', fn() => $s['pdo']);
        return _de_with_body($body, $fn)[1];
    } finally {
        foreach ($state as [$p, $v]) $p->setValue(null, $v);
        i18n_reset_cache();
    }
}

/** Dispatch to a controller action as $user, the way public/index.php does. */
function _web_call(array $s, array $user, string $controller, string $action, array $params = [], array $body = [], array $query = [], array $post = []): string
{
    return _web_run($s, $user, function () use ($user, $controller, $action, $params, $query, $post) {
        $ctrl = \App\Controller\Factory::make($controller, App::make('view'), $user);
        $ctrl->$action(new Request('POST', '/', $query, $post, [], [], []), $params);
    }, $body);
}

/** _web_call() decoded from JSON. */
function _web_json(array $s, array $user, string $controller, string $action, array $params = [], array $body = []): array
{
    return json_decode(_web_call($s, $user, $controller, $action, $params, $body), true) ?? [];
}

/** API handler acting as $user (_de_api is always the admin). */
function _api_as(array $s, array $user, string $class): object
{
    $fq = 'App\\Api\\V1\\Handlers\\' . $class;
    return new $fq($s['pdo'], $s['services'], ['user' => $user, 'token' => ['id' => 1]]);
}

function _api_body(array $response): array
{
    return json_decode((string)$response['body'], true) ?? [];
}

/** A project owned by $owner with default columns; returns [id, columns keyed todo/done/backlog]. */
function _web_project(array $s, array $owner, string $name, string $ownerRole = 'owner'): array
{
    $x = $s['services'];
    $pid = $x['projects']->create($name, null, (int)$owner['id']);
    $x['members']->add($pid, (int)$owner['id'], $ownerRole);
    $x['columns']->seedDefaults($pid);
    $cols = [];
    foreach ($x['columns']->listForProject($pid) as $c) {
        $key = !empty($c['is_done']) ? 'done' : (!empty($c['is_backlog']) ? 'backlog' : (isset($cols['todo']) ? 'next' : 'todo'));
        $cols[$key] = $c;
    }
    return [$pid, $cols];
}
