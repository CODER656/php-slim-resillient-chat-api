<?php

declare(strict_types=1);

namespace App\Database;

use PDO;

/**
 * Responsible for creating and holding the single PDO connection
 * to the SQLite database file.
 *
 * Why a dedicated class instead of instantiating PDO inline?
 * - Centralises the connection options (error mode, fetch mode, pragmas).
 * - Makes it trivial to swap the storage backend later (e.g. MySQL).
 * - Easy to inject via the DI container so every repository shares one connection.
 */
class Connection
{
    private PDO $pdo;

    public function __construct(string $databasePath)
    {
        $this->pdo = new PDO('sqlite:' . $databasePath);
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->pdo->exec('PRAGMA foreign_keys = ON');

        // Use query() not exec(): PRAGMA busy_timeout returns a result set;
        // exec() emits a deprecation in PHP 8.5 when the statement returns rows.
        $this->pdo->query('PRAGMA busy_timeout = 5000');
    }

    public function getPdo(): PDO
    {
        return $this->pdo;
    }
}
