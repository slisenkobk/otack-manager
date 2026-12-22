<?php
declare(strict_types=1);

// Two people editing one wiki page: the second save must not erase the first.

require_once __DIR__ . '/web_app_helpers.php';

function _kc_setup(): array
{
    $s = _crm_setup();
    $s['pages'] = new \App\Repository\KnowledgePageRepository($s['pdo']);
    $s['page_id'] = $s['pages']->create('Guide', 'v1', null, (int)$s['admin']['id']);
    $s['tag'] = $s['services']['tags']->create('knowledge_page', 'howto');
    return $s;
}

function _kc_save(array $s, array $user, array $post): string
{
    return _web_call($s, $user, 'Knowledge', 'update', ['slug' => 'guide'], [], [], $post + ['title' => 'Guide']);
}

/** Value of the hidden version field in the rendered editor. */
function _kc_version(string $html): string
{
    preg_match('/name="base_version" value="([^"]*)"/', $html, $m);
    return $m[1] ?? '';
}

it('a stale save changes nothing and returns the user text, the current version and a way to save', function () {
    $s = _kc_setup();
    try {
        $form = _web_call($s, $s['manager'], 'Knowledge', 'editForm', ['slug' => 'guide']);
        $opened = _kc_version($form);
        assert_eq($s['pages']->findById($s['page_id'])['updated_at'], $opened);
        assert_true(!str_contains($form, 'data-knowledge-conflict'), 'no warning on a normal edit');

        _kc_save($s, $s['admin'], ['body_md' => 'admin text', 'base_version' => $opened]);
        assert_eq('admin text', $s['pages']->findById($s['page_id'])['body_md']);

        $html = _kc_save($s, $s['manager'], ['title' => 'My title', 'body_md' => 'manager <b>text</b>', 'base_version' => $opened, 'tag_ids' => [$s['tag']]]);
        $now = $s['pages']->findById($s['page_id']);
        assert_eq(['Guide', 'admin text'], [$now['title'], $now['body_md']], 'the first save survived');
        assert_eq([], $s['services']['tags']->listForKnowledgePage($s['page_id']), 'tags untouched');
        assert_true(str_contains($html, 'data-knowledge-conflict'), 'warning');
        assert_true(str_contains($html, 'data-editor-source>manager &lt;b&gt;text&lt;/b&gt;</textarea>'), 'own text kept');
        assert_true(str_contains($html, 'value="My title"'), 'own title kept');
        assert_true(str_contains($html, 'readonly>admin text</textarea>'), 'current version shown');
        assert_true((bool)preg_match('/value="' . $s['tag'] . '"\s+checked/', $html), 'own tags kept');

        // Having seen the other version, the user saves again.
        _kc_save($s, $s['manager'], ['body_md' => 'merged', 'base_version' => _kc_version($html), 'tag_ids' => [$s['tag']]]);
        assert_eq('merged', $s['pages']->findById($s['page_id'])['body_md']);
        assert_eq(1, count($s['services']['tags']->listForKnowledgePage($s['page_id'])));
    } finally { _de_cleanup($s); }
});

it('a form without the version field is a conflict; a double submit is not', function () {
    $s = _kc_setup();
    try {
        assert_true(str_contains(_kc_save($s, $s['manager'], ['body_md' => 'blind']), 'data-knowledge-conflict'));
        $v = $s['pages']->findById($s['page_id'])['updated_at'];
        assert_eq('', _kc_save($s, $s['manager'], ['body_md' => 'v2', 'base_version' => $v]));
        assert_eq('', _kc_save($s, $s['manager'], ['body_md' => 'v2', 'base_version' => $v]), 'same text again');
    } finally { _de_cleanup($s); }
});
