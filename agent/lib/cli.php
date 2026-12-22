<?php
declare(strict_types=1);

// Global helpers of the agent CLI (agent/bin/otack) and its commands
// (agent/lib/commands/): output, argument parsing, redaction, attachments.

use App\Agent\{Attachments, Client, ProjectSetup};

function out(array $data): never {
    echo json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
    exit(0);
}

function fail(string $message, int $code = 1): never {
    fwrite(STDERR, json_encode(['error' => $message], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
    exit($code);
}

/**
 * A task/project/column id argv entry must be a plain positive integer
 * string. `(int)"5abc"` silently reads as `5` — under `strict_types` that
 * doesn't throw, it just quietly acts on the wrong task, which is worse
 * than refusing outright. `ctype_digit` rejects anything with a sign,
 * decimal point, or trailing garbage before it ever becomes an int.
 */
function positiveIntArg(?string $raw, string $usage): int {
    if ($raw === null || !ctype_digit($raw)) { fail($usage); }
    $n = (int)$raw;
    if ($n <= 0) { fail($usage); }
    return $n;
}

/** Drops "user:pass@" from a scheme URL — repo URLs may carry a token and are echoed back to the chat. */
function redactUrl(?string $url): ?string {
    return $url === null ? null : ProjectSetup::redactUrl($url);
}

/**
 * Refuses (exit 2) free text bound for the server that carries a credential.
 * The bot session may run this CLI with any arguments and any stdin, so
 * `otack comment 5 < ~/.claude/otack-manager/.env` must not post the
 * owner's token to a task thread (Claude's Read deny covers only its own
 * tools, not a shell redirect). The message never echoes the text.
 *
 * @param list<string> $secrets Config::secretValues()
 */
function refuseSecrets(string $text, array $secrets, string $what): void {
    foreach ($secrets as $secret) {
        if ($secret !== '' && str_contains($text, $secret)) {
            fail("$what contains one of this machine's tokens — refusing to send it", 2);
        }
    }
    foreach ([
        '/\botk_[A-Za-z0-9]{8,}/',                              // Otack API token
        '/\b\d{3,20}:[A-Za-z0-9_-]{30,}\b/',                     // Telegram bot token
        '/^\s*(OTACK_[A-Z_]*TOKEN|OTACK_TG_[A-Z_]*)\s*=/m',       // a line of an otack .env
    ] as $pattern) {
        if (preg_match($pattern, $text) === 1) {
            fail("$what looks like it contains a token or an .env line — refusing to send it", 2);
        }
    }
}

/** redactUrl() on every string value whose key ends in "url" (repo_url, …), at any depth. */
function redactUrlFields(mixed $data): mixed {
    if (!is_array($data)) { return $data; }
    foreach ($data as $k => $v) {
        if (is_array($v)) {
            $data[$k] = redactUrlFields($v);
        } elseif (is_string($v) && is_string($k) && preg_match('/url$/i', $k)) {
            $data[$k] = ProjectSetup::redactUrl($v);
        }
    }
    return $data;
}

/**
 * $items (an attachment list) with each row marked where it came from:
 * source "task" | "project" | "comment", and the comment's id (null unless
 * the file was attached to a comment).
 */
function markSource(array $items, string $source, ?int $commentId = null): array {
    $out = [];
    foreach ($items as $a) {
        if (!is_array($a)) { continue; }
        $out[] = array_merge($a, ['source' => $source, 'comment_id' => $commentId]);
    }
    return $out;
}

/**
 * Files attached to the comments of a thread (each comment's `attachments`,
 * in thread order), marked source=comment. A server that predates the field
 * sends none, so the list is just empty there.
 */
function commentAttachments(array $comments): array {
    $out = [];
    foreach ($comments as $c) {
        $files = is_array($c) ? ($c['attachments'] ?? []) : [];
        if (!is_array($files)) { continue; }
        foreach (markSource($files, 'comment', (int)($c['id'] ?? 0)) as $a) { $out[] = $a; }
    }
    return $out;
}

/**
 * All files of a task or a project: its own attachments, then those attached
 * to its comments (all pages of the thread). The caller has already passed
 * the allow-list gate.
 */
function entityFiles(Client $client, string $kind, int $id): array {
    $r = $client->get("/{$kind}s/$id/attachments");
    if ($r['status'] !== 200) { fail("GET /{$kind}s/$id/attachments returned " . $r['status']); }
    $own = is_array($r['json']['items'] ?? null) ? $r['json']['items'] : [];
    $comments = $client->getAll("/{$kind}s/$id/comments", ['limit' => 100]);
    return array_merge(markSource($own, $kind), commentAttachments($comments));
}

/**
 * Saves $items (entityFiles(): the task's or project's own files plus those
 * attached to its comments) into $dir — all of them, or only the $wanted ids; ids asked for but not in
 * the list are reported in `skipped` with $notAttached as the reason. Shared
 * by `download <task-id>` and `download --project <id>`; the caller has
 * already passed the allow-list gate.
 *
 * @param list<int> $wanted
 * @return array{dir:string, files:list<array<string,mixed>>, skipped:list<array<string,mixed>>}
 */
function downloadAttachments(Client $client, array $items, array $wanted, string $home, string $dir, string $notAttached): array {
    $skipped = [];
    if ($wanted !== []) {
        $have = array_map(fn($a) => (int)($a['id'] ?? 0), $items);
        foreach (array_diff($wanted, $have) as $missing) {
            $skipped[] = ['id' => $missing, 'reason' => $notAttached];
        }
        $items = array_values(array_filter($items, fn($a) => in_array((int)($a['id'] ?? 0), $wanted, true)));
    }

    Attachments::ensureDir($home, $dir);
    $max = Attachments::maxBytes();
    $files = [];
    foreach ($items as $a) {
        $aid  = (int)($a['id'] ?? 0);
        $orig = (string)($a['original_name'] ?? '');
        $size = (int)($a['size'] ?? 0);
        $from = isset($a['source']) ? ['source' => $a['source'], 'comment_id' => $a['comment_id'] ?? null] : [];
        $skip = fn(string $reason) => ['id' => $aid, 'original_name' => $orig, 'size' => $size, 'reason' => $reason] + $from;
        if ($aid <= 0) { $skipped[] = $skip('attachment has no id'); continue; }
        if ($size > $max) { $skipped[] = $skip("oversize: $size > $max bytes"); continue; }
        $path = (string)($a['path'] ?? '');
        if (!Client::isUploadPath($path)) { $skipped[] = $skip('path is not a /uploads/ file on this instance'); continue; }

        // Downloaded to a private temp file in the same directory,
        // renamed over the final name only when complete — a re-run
        // replaces the old copy atomically, a failed one leaves it.
        $final = $dir . '/' . Attachments::safeName($aid, $orig);
        $tmp = $dir . '/.tmp-' . bin2hex(random_bytes(6));
        $fh = @fopen($tmp, 'xb');
        if ($fh === false) { $skipped[] = $skip('cannot create a local file'); continue; }
        @chmod($tmp, 0600);
        try {
            $res = $client->download($path, $fh, $max, Attachments::DEADLINE_SECONDS);
        } finally {
            fclose($fh);
        }
        if ($res['ok'] && $size > 0 && $res['bytes'] !== $size) {
            $res = ['ok' => false, 'reason' => "size mismatch: got {$res['bytes']} bytes, the server lists $size"];
        }
        if (!$res['ok'] || is_link($final) || is_dir($final) || !@rename($tmp, $final)) {
            @unlink($tmp);
            $skipped[] = $skip($res['reason'] ?? 'cannot replace the local file');
            continue;
        }
        $entry = [
            'id' => $aid, 'original_name' => $orig, 'mime' => (string)($a['mime'] ?? ''),
            'size' => $res['bytes'], 'path' => $final,
        ] + $from;
        if (Attachments::wantsText($final)) {
            $entry['text_path'] = Attachments::toText($final);
        }
        $files[] = $entry;
    }
    return ['dir' => $dir, 'files' => $files, 'skipped' => $skipped];
}

/**
 * Comment body from stdin, refused before any request: empty, invalid
 * UTF-8, or carrying a credential (refuseSecrets()).
 *
 * @param list<string> $secrets Config::secretValues()
 */
function readCommentBody(array $secrets): string {
    $body = stream_get_contents(STDIN);
    if ($body === false) { $body = ''; }
    if (trim($body) === '') { fail('refusing to post an empty comment'); }
    // M2: the agent pipes git diffs and file excerpts into this
    // command, so a stray latin-1 or binary byte is expected input,
    // not a bug upstream. json_encode() returns false on invalid
    // UTF-8, which would then hand `false` to Client::post()'s
    // `?string $body` parameter and blow up as a strict_types
    // TypeError deep inside the client instead of a clean refusal
    // here.
    if (!mb_check_encoding($body, 'UTF-8')) {
        fail('comment body is not valid UTF-8 — refusing to post it');
    }
    refuseSecrets($body, $secrets, 'comment body');
    return $body;
}

function usage(): never {
    fwrite(STDERR, <<<TXT
    otack — Otack Manager CLI (run through the installed wrappers: otack = bot scope, otack-manager = your scope)

      whoami                    verify the token and show the acting user
      projects                  projects visible to this token, with their local entry
      project <id>              repo, branches, instructions, columns, members, tags,
                                its comment thread (comments, new_comments) and attachments
                                (the project's own and those attached to its comments)
      task <id>                 task, its thread, and its project context;
                                each comment carries the files attached to it (attachments)
      todo [--project <id>] [--assignee me|any]
                                open tasks, ranked (priority, due date, critical tags, age)
      new-comments <id> | --project <id>
                                comments written since this user last spoke (on a task, or on a project)
      comment <id> | --project <id>
                                post a comment on a task (or a project), body read from stdin
                                (refused if it looks like a token)
      attachments <id> | --project <id>
                                files of a task (or a project), its own and its comments':
                                id, name, mime, size, source (task|project|comment), comment_id
      download <id> [<attachment-id>…] | --project <id> [<attachment-id>…]
                                save the task's (or the project's) files locally, comment files included
                                (all, or the given ids); each entry says its source and comment_id;
                                .docx/.doc/.rtf/.odt also get a .txt copy on macOS
      move <id> <column-id>     move the card
      state <id> <phase>        set agent_state (researching|awaiting_approval|implementing|review|blocked)
      assign <id> <me|none|user-id>              (manager scope)
      folder-name <project-id>                   (manager scope) suggested local folder per root
      setup-project <project-id> --root <name> … (manager scope) create the folder + projects.json entry
      forms                     (manager scope) forms and quizzes
      form <id>                 (manager scope) one form with its fields, steps and public url
      form-create               (manager scope) create a form or quiz, JSON on stdin (docs/API.md 5.8)
      form-update <id>          (manager scope) change one, JSON on stdin; keys not sent stay as they are
      wiki [--q <text>] [--category <slug|id>] [--tag <name|id>]
                                (manager scope) wiki pages, without their text
      wiki-get <id|slug>        (manager scope) one page with body_md and updated_at
      wiki-create --title <t> [--category <slug|id>] [--tags <a,b>]
                                (manager scope) create a page, markdown body on stdin
      wiki-update <id|slug> --base-version <updated_at> [--title <t>] [--category <slug|id|"">] [--tags <a,b|"">]
                                (manager scope) change one; a body on stdin replaces the text,
                                anything not given stays as it is
      wiki-delete <id|slug>     (manager scope, admin only) delete a page
      next                      the task this tick should work (bot scope)
      tick-note <id> <phase>    record the running tick's task/phase (bot scope)

    TXT);
    exit(2);
}

/** --key value pairs and bare --flags; anything else is a usage error. */
function parseOpts(array $args, array $valued, array $flags = []): array {
    $o = [];
    for ($i = 0; $i < count($args); $i++) {
        $a = (string)$args[$i];
        if (!str_starts_with($a, '--')) { fail("unexpected argument \"$a\"", 2); }
        $k = substr($a, 2);
        if (in_array($k, $flags, true)) { $o[$k] = true; continue; }
        if (!in_array($k, $valued, true)) { fail("unknown option --$k", 2); }
        if (!array_key_exists($i + 1, $args)) { fail("--$k needs a value", 2); }
        $o[$k] = (string)$args[++$i];
    }
    return $o;
}
