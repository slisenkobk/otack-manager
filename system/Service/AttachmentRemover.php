<?php
declare(strict_types=1);
namespace App\Service;

use App\Repository\AttachmentRepository;

/**
 * Deletes one attachment, shared by AttachmentController::delete and
 * AttachmentsHandler::destroy. Rows may share a file: a project created from
 * a task points at the task's own uploads (AttachmentRepository::copyRows),
 * so the file leaves the disk only with the last row that names it.
 */
final class AttachmentRemover
{
    public function __construct(
        private AttachmentRepository $attachments,
        private string $publicDir = APP_ROOT . '/public',
    ) {}

    /** @param array<string,mixed> $row attachment row */
    public function remove(array $row): void
    {
        // Row first, check second: with two copies deleted at the same moment
        // the later check sees neither row, so the file is never left behind.
        // Not inside a transaction: the DELETE waits for a copy in progress
        // (row lock in copyRows) and is committed on its own, so the check
        // reads fresh data and the file goes only after the commit.
        $this->attachments->delete((int)$row['id']);
        if ($this->attachments->isFileUsed((string)$row['filename'])) return;
        $abs = $this->publicDir . '/' . $row['filename'];
        if (is_file($abs)) @unlink($abs);
    }
}
