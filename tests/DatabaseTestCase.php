<?php

declare(strict_types=1);

namespace Tests;

use App\Database\Connection;
use App\Database\Migration;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Base class for every test that needs a database.
 *
 * Uses an **in-memory** SQLite database (`:memory:`).
 * Why in-memory?
 * - Blazing fast — no disk I/O.
 * - Isolated — each test class gets a fresh, empty database.
 * - No cleanup step required — the DB vanishes when the PDO handle is destroyed.
 *
 * Subclasses get $this->connection ready to use; the full schema is already
 * applied by the time setUp() finishes.
 */
abstract class DatabaseTestCase extends TestCase
{
    protected Connection $connection;

    protected function setUp(): void
    {
        parent::setUp();

        // :memory: tells SQLite to create the database entirely in RAM.
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->exec('PRAGMA foreign_keys = ON');

        // Wrap the in-memory PDO in our Connection class by using an anonymous
        // subclass that overrides getPdo() — so all repositories still receive
        // a Connection, not a raw PDO.
        $this->connection = new class($pdo) extends Connection {
            private PDO $injected;

            public function __construct(PDO $pdo)
            {
                // Skip the parent constructor (which would open a file).
                $this->injected = $pdo;
            }

            public function getPdo(): PDO
            {
                return $this->injected;
            }
        };

        // Run migrations so all tables exist before any test touches the DB.
        (new Migration($this->connection))->run();
    }
}
