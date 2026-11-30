<?php
declare(strict_types=1);

// Task participants: Telegram listener text and cleanup when a member leaves a project.

require_once __DIR__ . '/domain_events_helpers.php';

use App\Events\TelegramListeners;
use App\Repository\NotificationLogRepository;
use App\Service\{EventBus, NotificationLogger, TelegramNotifier};

it('telegram: task.participants_changed lists added/removed names, escaped, with the task url', function () {
    $s = _de_setup();
    try {
        $bus = new EventBus();
        $logger = new NotificationLogger(new TelegramNotifier('', ''), new NotificationLogRepository($s['pdo']));
        (new TelegramListeners($logger))->register($bus);
        $bus->fire('task.participants_changed', [
            'task_id' => 7, 'title' => 'A <b> & B', 'participant_ids' => [2], 'participant_names' => ['Bob'],
            'added' => [2, 3], 'removed' => [4],
            'added_names' => ['Bob', 'Ann & Co'], 'removed_names' => ['Carl'],
            'actor_name' => 'Own<er>', 'url' => 'https://x.test/tasks/7',
        ]);
        $q = new ReflectionProperty($logger, 'queue');
        $q->setAccessible(true);
        $items = $q->getValue($logger);
        assert_eq(1, count($items));
        assert_eq('task.participants_changed', $items[0]['event']);
        assert_eq('[TASK] <b>Own&lt;er&gt;</b> changed participants of "A &lt;b&gt; &amp; B": added Bob, Ann &amp; Co; removed Carl', $items[0]['text']);
        assert_eq('https://x.test/tasks/7', $items[0]['url']);
        $q->setValue($logger, []);
    } finally { _de_cleanup($s); }
});

it('POST participants payload carries added_names / removed_names', function () {
    $s = _de_setup();
    try {
        $x = $s['services'];
        $x['members']->add($s['pid'], $s['bobId'], 'member');
        $x['task_participants']->set($s['taskId'], [$s['bobId']]);
        $c = new App\Controller\TaskParticipantController(_de_view(), $s['admin'],
            $x['tasks'], $x['members'], $x['task_participants'], $s['de']);
        _de_with_body(['user_ids' => []], fn() => $c->set(_de_req('POST', '/api/tasks/x/participants'), ['id' => $s['taskId']]));
        $fired = _de_fired($s, 'task.participants_changed');
        assert_eq(['Bob'], $fired[0]['removed_names']);
        assert_eq([], $fired[0]['added_names']);
    } finally { _de_cleanup($s); }
});

it('removing a member drops their participation in that project only', function () {
    $s = _de_setup();
    try {
        $x = $s['services'];
        $bob = $s['bobId'];
        $adminId = (int)$s['admin']['id'];
        $x['members']->add($s['pid'], $bob, 'member');
        $other = $x['projects']->create('Other', null, $adminId);
        $x['members']->add($other, $adminId, 'owner');
        $x['members']->add($other, $bob, 'member');
        $x['columns']->seedDefaults($other);
        $col = (int)$x['columns']->listForProject($other)[0]['id'];
        $t2 = $x['tasks']->create($other, $col, 'Elsewhere', $adminId);
        $x['task_participants']->set($s['taskId'], [$bob]);
        $x['task_participants']->set($t2, [$bob]);

        $x['members']->remove($s['pid'], $bob);
        assert_eq([], $x['task_participants']->userIds($s['taskId']), 'removed from this project tasks');
        assert_eq([$bob], $x['task_participants']->userIds($t2), 'other project untouched');
    } finally { _de_cleanup($s); }
});

it('web PATCH making a participant the assignee drops them from participants', function () {
    $s = _de_setup();
    try {
        $x = $s['services'];
        $bob = $s['bobId'];
        $x['members']->add($s['pid'], $bob, 'member');
        $x['task_participants']->set($s['taskId'], [$bob]);
        _de_with_body(['assignee_id' => $bob],
            fn() => _de_web_task($s)->update(_de_req('PATCH', '/tasks/x'), ['id' => $s['taskId']]));
        assert_eq([], $x['task_participants']->userIds($s['taskId']));
    } finally { _de_cleanup($s); }
});
