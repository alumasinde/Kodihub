<?php

declare(strict_types=1);

namespace App\Shared\Support;

use Closure;
use PDO;
use Throwable;

/** For repositories: run work in a transaction, or inside the caller's when one is already open. */
trait Transactional
{
    abstract private function db(): PDO;

    /**
     * @template T
     * @param Closure(): T $work
     * @return T
     */
    public function transaction(Closure $work): mixed
    {
        $db = $this->db();
        if ($db->inTransaction()) {
            return $work();
        }

        $db->beginTransaction();
        try {
            $result = $work();
            $db->commit();

            return $result;
        } catch (Throwable $e) {
            self::rollBackIfOpen($db);
            throw $e;
        }
    }

    private static function rollBackIfOpen(PDO $db): void
    {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
    }
}
