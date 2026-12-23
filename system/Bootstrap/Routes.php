<?php
declare(strict_types=1);

namespace App\Bootstrap;

use App\App;
use App\Routing\Router;

/**
 * Web Router definitions.
 *
 * NOTE: /api/v1/* is intentionally NOT registered here — those requests are
 * handed off to ApiKernel directly from public/index.php before this router
 * is consulted.
 */
final class Routes
{
    public static function build(): Router
    {
        $router = new Router();

        $router->get('/', 'Dashboard@index');
        $router->get('/api/activity', 'Dashboard@moreActivity');
        $router->get('/api/my-tasks', 'Dashboard@moreTasks');
        $router->get('/api/crm-reminders', 'Dashboard@moreReminders');

        if (App::env('APP_DEBUG') === 'true') {
            $router->get('/ui-sandbox', 'Smoke@uiSandbox');
        }

        // Install wizard (TODO #10). Gated by InstallGate in public/index.php
        // when INSTALL_GATE_ENABLED=true and no admin yet; per-action 404s
        // in InstallController also defend against direct hits after the
        // wizard has finished.
        $router->get ('/install',              'Install@welcome');
        $router->post('/install/start',        'Install@start');
        $router->get ('/install/db',           'Install@db');
        $router->post('/install/db',           'Install@dbSubmit');
        $router->get ('/install/admin',        'Install@admin');
        $router->post('/install/admin',        'Install@adminSubmit');
        $router->get ('/install/security',     'Install@security');
        $router->post('/install/security',     'Install@securitySubmit');
        $router->get ('/install/integrations', 'Install@integrations');
        $router->post('/install/integrations', 'Install@integrationsSubmit');
        $router->get ('/install/done',         'Install@done');

        $router->get('/login',    'Auth@loginForm');
        $router->post('/login',   'Auth@login');
        $router->get('/register', 'Auth@registerForm');
        $router->post('/register','Auth@register');
        $router->get('/pending',  'Auth@pending');
        $router->post('/logout',  'Auth@logout');

        $router->get('/users', 'User@index');
        $router->post('/users', 'User@create');
        $router->get('/users/{id}', 'User@show');
        $router->post('/users/{id}', 'User@update');
        $router->post('/users/{id}/approve', 'User@approve');
        $router->post('/users/{id}/block', 'User@block');
        $router->post('/users/{id}/role', 'User@setRole');
        $router->post('/users/{id}/delete', 'User@delete');
        $router->post('/users/{id}/avatar', 'User@updateAvatar');
        $router->post('/users/{id}/avatar/delete', 'User@removeAvatar');
        $router->post('/users/{id}/tokens', 'User@createToken');
        $router->post('/users/{id}/tokens/{tid}/revoke', 'User@revokeToken');
        $router->post('/users/{id}/tokens/revoke-all', 'User@revokeAllTokens');

        $router->get('/profile', 'Profile@show');
        $router->post('/profile', 'Profile@update');
        $router->post('/profile/password', 'Profile@updatePassword');
        $router->post('/profile/avatar', 'Profile@updateAvatar');
        $router->post('/profile/avatar/delete', 'Profile@removeAvatar');
        $router->post('/profile/locale', 'Profile@updateLocale');
        $router->post('/profile/theme', 'Profile@updateTheme');
        $router->get('/profile/tokens', 'Profile@tokens');
        $router->post('/profile/tokens', 'Profile@tokensCreate');
        $router->post('/profile/tokens/{id}/revoke', 'Profile@tokensRevoke');

        $router->get('/projects', 'ProjectList@index');
        $router->post('/projects', 'Project@create');
        $router->get('/projects/{id}', 'Project@show');
        $router->get('/projects/{id}/edit', 'Project@editForm');
        $router->post('/projects/{id}', 'Project@update');
        $router->post('/projects/{id}/delete', 'Project@delete');
        $router->post('/api/projects/{id}/pin', 'Project@togglePin');

        $router->get('/tasks/{id}', 'Task@show');
        $router->post('/tasks/{id}', 'Task@update');
        $router->post('/projects/{id}/tasks', 'Task@create');
        $router->post('/tasks/{id}/delete', 'Task@delete');
        $router->post('/api/tasks/{id}/promote-to-project', 'TaskLink@promoteToProject');
        $router->post('/api/tasks/{id}/move', 'TaskBoard@move');
        $router->get('/api/projects/{id}/tasks/search', 'TaskLink@search');
        $router->get('/api/projects/{id}/columns/{cid}/tasks', 'TaskBoard@listForColumn');
        $router->get('/api/tasks/{id}/links/search', 'TaskLink@searchLinkable');
        $router->post('/api/tasks/{id}/links', 'TaskLink@link');
        $router->post('/api/tasks/{id}/links/{otherId}/delete', 'TaskLink@unlink');
        $router->post('/api/tasks/{id}/participants', 'TaskParticipant@set');

        $router->post('/api/projects/{id}/members', 'Project@addMember');
        $router->post('/api/projects/{id}/members/{userId}/delete', 'Project@removeMember');

        $router->get('/api/comments', 'Comment@index');
        $router->post('/api/comments', 'Comment@create');
        $router->post('/api/comments/{id}/delete', 'Comment@delete');

        $router->post('/api/attachments', 'Attachment@upload');
        $router->post('/api/attachments/{id}/delete', 'Attachment@delete');

        $router->post('/api/tags', 'Tag@create');
        $router->post('/api/projects/{id}/tags', 'Tag@attachToProject');
        $router->post('/api/projects/{id}/tags/{tagId}/delete', 'Tag@detachFromProject');
        $router->post('/api/tasks/{id}/tags', 'Tag@attachToTask');
        $router->post('/api/tasks/{id}/tags/{tagId}/delete', 'Tag@detachFromTask');

        $router->get('/admin/settings', 'Settings@show');
        $router->post('/admin/settings', 'Settings@update');

        $router->get('/api/updates/check', 'Updates@check');
        $router->post('/admin/updates/run', 'Updates@run');
        $router->post('/admin/updates/restore/{id}', 'Updates@restore');

        $router->get('/admin/compass',                          'Compass@index');
        $router->get('/admin/compass/migrations',               'Compass@migrations');
        $router->post('/admin/compass/migrations/run',          'Compass@runMigrations');
        $router->get('/admin/compass/cache',                    'Compass@cache');
        $router->post('/admin/compass/cache/sessions/clear',    'Compass@clearSessions');
        $router->post('/admin/compass/cache/uploads/orphans/clear', 'Compass@clearOrphanUploads');
        $router->post('/admin/compass/cache/bust',              'Compass@bustAssetCache');
        $router->post('/admin/compass/cache/activity-log/prune', 'Compass@pruneActivityLog');
        $router->get('/admin/compass/db-stats',                 'Compass@stats');
        $router->get('/admin/compass/logs',                     'Compass@logs');
        $router->post('/admin/compass/logs/clear',              'Compass@clearErrorLog');
        $router->get('/admin/compass/db-migrate',               'Compass@dbMigrate');
        $router->post('/admin/compass/db-migrate/test',         'Compass@dbMigrateTest');
        $router->post('/admin/compass/db-migrate/start',        'Compass@dbMigrateStart');
        $router->get('/admin/compass/db-migrate/verify',        'Compass@dbMigrateVerify');
        $router->get('/admin/compass/platform',                 'Compass@platform');
        $router->post('/admin/compass/platform',                'Compass@updatePlatform');

        $router->get('/forms', 'Form@index');
        $router->get('/forms/new', 'Form@builder');
        $router->post('/forms', 'Form@save');
        $router->get('/forms/{id}', 'Form@builder');
        $router->post('/forms/{id}', 'Form@save');
        $router->post('/forms/{id}/delete', 'Form@delete');
        $router->post('/forms/{id}/copy', 'Form@copy');
        $router->post('/forms/{id}/rotate-hash', 'Form@regenerateHash');

        $router->get('/forms-data', 'FormData@index');
        $router->get('/forms-data/{id}', 'FormData@show');
        $router->post('/api/forms-data/{id}/status', 'FormData@setStatus');
        $router->post('/api/forms-data/{id}/promote', 'FormData@promote');
        $router->post('/api/forms-data/{id}/delete', 'FormData@delete');

        $router->get('/f/{hash}', 'PublicForm@show');
        $router->post('/f/{hash}', 'PublicForm@submit');

        $router->get('/s/{slug}', 'PublicLink@redirect');

        $router->get('/links', 'Link@index');
        $router->post('/links', 'Link@create');
        $router->get('/links/{id}', 'Link@show');
        $router->post('/links/{id}', 'Link@update');
        $router->post('/links/{id}/delete', 'Link@delete');
        $router->post('/links/{id}/toggle', 'Link@toggle');
        $router->post('/links/{id}/rotate-slug', 'Link@rotateSlug');

        $router->get('/polls', 'Poll@index');
        $router->get('/polls/new', 'Poll@builder');
        $router->post('/polls', 'PollSave@save');
        $router->get('/polls/{id}', 'Poll@show');
        $router->post('/polls/{id}', 'PollSave@save');
        $router->post('/polls/{id}/delete', 'PollLifecycle@delete');
        $router->post('/polls/{id}/copy', 'PollSave@copy');
        $router->post('/polls/{id}/rotate-hash', 'PollLifecycle@regenerateHash');
        $router->post('/polls/{id}/activate', 'PollLifecycle@activate');
        $router->post('/polls/{id}/close', 'PollLifecycle@close');
        $router->post('/polls/{id}/project', 'PollLifecycle@updateProject');
        $router->post('/polls/{id}/embed-domains', 'PollLifecycle@updateEmbedDomains');
        $router->post('/polls/{id}/create-summary-task', 'PollSummary@createSummaryTask');
        $router->get('/api/polls/{id}/voters', 'Poll@votersJson');

        $router->get('/p/{hash}', 'PublicPoll@show');
        $router->post('/p/{hash}', 'PublicPoll@submit');

        $router->get('/admin/tags', 'TagAdmin@redirectToSettings');
        $router->post('/api/admin/tags/{id}', 'TagAdmin@update');
        $router->post('/api/admin/tags/{id}/delete', 'TagAdmin@delete');

        $router->post('/api/admin/crm/stages',              'CrmSettings@stageCreate');
        $router->post('/api/admin/crm/stages/reorder',      'CrmSettings@stageReorder');
        $router->post('/api/admin/crm/stages/{id}',         'CrmSettings@stageUpdate');
        $router->post('/api/admin/crm/stages/{id}/delete',  'CrmSettings@stageDelete');
        $router->post('/api/admin/crm/types',               'CrmSettings@typeCreate');
        $router->post('/api/admin/crm/types/reorder',       'CrmSettings@typeReorder');
        $router->post('/api/admin/crm/types/{id}',          'CrmSettings@typeRename');
        $router->post('/api/admin/crm/types/{id}/delete',   'CrmSettings@typeDelete');

        $router->get ('/crm/clients',                       'CrmClient@index');
        $router->get ('/crm/clients/{id}',                  'CrmClient@show');
        $router->get ('/crm/api/clients/{id}/panel',        'CrmClient@panel');
        $router->post('/crm/api/clients',                   'CrmClient@create');
        $router->post('/crm/api/clients/{id}',              'CrmClient@update');
        $router->post('/crm/api/clients/{id}/contacts',     'CrmClient@contactCreate');
        $router->post('/crm/api/contacts/{id}',             'CrmClient@contactUpdate');
        $router->post('/crm/api/contacts/{id}/primary',     'CrmClient@contactPrimary');
        $router->post('/crm/api/contacts/{id}/delete',      'CrmClient@contactDelete');
        $router->get ('/crm',                                'CrmBoard@index');
        $router->get ('/crm/api/stages/{id}/cards',          'CrmBoard@stageCards');
        $router->get ('/crm/api/board/candidates',           'CrmBoard@candidates');
        $router->post('/crm/api/board/projects',             'CrmBoard@createProject');
        $router->post('/crm/api/projects/{id}/move',         'CrmBoard@move');
        $router->post('/crm/api/projects/{id}/enroll',       'CrmBoard@enroll');
        $router->get ('/crm/api/projects/{id}/panel',        'CrmProject@panel');
        $router->post('/crm/api/projects/{id}/field',        'CrmProject@field');
        $router->post('/crm/api/projects/{id}/payments',     'CrmProject@paymentCreate');
        $router->post('/crm/api/payments/{pid}/paid',        'CrmProject@paymentPaid');
        $router->post('/crm/api/payments/{pid}/delete',      'CrmProject@paymentDelete');
        $router->post('/crm/api/projects/{id}/reminders',    'CrmProject@reminderCreate');
        $router->post('/crm/api/reminders/{rid}/done',       'CrmProject@reminderDone');
        $router->post('/crm/api/reminders/{rid}/delete',     'CrmProject@reminderDelete');

        $router->get ('/knowledge',                              'Knowledge@index');
        $router->get ('/knowledge/new',                          'Knowledge@newForm');
        $router->post('/knowledge',                              'Knowledge@create');
        // /knowledge/preview must come BEFORE the {slug} routes — the router
        // matches in declaration order and "preview" would otherwise be
        // captured as a slug. Same trick we use for /knowledge/new above.
        $router->post('/knowledge/preview',                      'Knowledge@preview');
        $router->get ('/knowledge/{slug}',                       'Knowledge@show');
        $router->get ('/knowledge/{slug}/edit',                  'Knowledge@editForm');
        $router->post('/knowledge/{slug}',                       'Knowledge@update');
        $router->post('/knowledge/{slug}/delete',                'Knowledge@delete');
        $router->post('/knowledge/{slug}/snapshot',              'Knowledge@snapshot');
        $router->get ('/knowledge/{slug}/versions',              'Knowledge@versionsList');
        $router->get ('/knowledge/{slug}/versions/{vid}',        'Knowledge@versionShow');
        $router->get ('/knowledge/{slug}/comments',              'KnowledgeComment@commentList');
        $router->post('/knowledge/{slug}/comments',              'KnowledgeComment@commentCreate');
        $router->post('/knowledge/{slug}/comments/{cid}/delete', 'KnowledgeComment@commentDelete');

        $router->get ('/admin/knowledge/categories',             'KnowledgeCategory@categoriesIndex');
        $router->post('/admin/knowledge/categories',             'KnowledgeCategory@categoryCreate');
        $router->post('/admin/knowledge/categories/{id}',        'KnowledgeCategory@categoryRename');
        $router->post('/admin/knowledge/categories/{id}/delete', 'KnowledgeCategory@categoryDelete');

        $router->post('/api/columns', 'Column@create');
        $router->post('/api/columns/{id}', 'Column@update');
        $router->post('/api/columns/{id}/delete', 'Column@delete');
        $router->post('/api/projects/{id}/columns/reorder', 'Column@reorder');

        return $router;
    }
}
