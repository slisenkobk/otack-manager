<?php
declare(strict_types=1);
namespace App\Controller\Concerns;

/** One-shot flash strings kept in the session. The host class holds $session. */
trait FlashesToSession
{
    private function &session(): array { return $this->session->store; }

    private function flash(string $key, string $value): void {
        $s = &$this->session();
        $s[$key] = $value;
    }

    private function consumeFlash(string $key): ?string {
        $s = &$this->session();
        $v = $s[$key] ?? null;
        unset($s[$key]);
        return $v;
    }
}
