<?php

declare(strict_types=1);

namespace Tests\Resilience;

use App\Database\Connection;
use PDOException;
use PHPUnit\Framework\TestCase;

/**
 * Tests what happens when the database is unavailable.
 *
 * WhatsApp analogy: the user's phone loses signal / the server's disk fails.
 * In our app, "no connection" means the SQLite file is unreachable.
 *
 * Why does this matter?
 * Without explicit error handling, a bad DB path produces a raw PDOException
 * bubble all the way to the user as a 500 with a stack trace.
 * These tests verify the failure mode is predictable and containable.
 */
class ConnectionFailureTest extends TestCase
{
    /**
     * Attempting to open a SQLite file in a directory that does not exist
     * must throw — not silently create a broken connection.
     *
     * Real-world equivalent: the database server is completely unreachable
     * (disk full, host down, container not started).
     */
    public function test_connection_throws_when_directory_does_not_exist(): void
    {
        $this->expectException(PDOException::class);

        // This path has a directory component that will never exist.
        new Connection('/nonexistent/directory/chat.sqlite');
    }

    /**
     * A read-only directory means SQLite cannot create or write the DB file.
     *
     * Real-world equivalent: the data volume is mounted read-only, or
     * the application process lost write permissions after a misconfiguration.
     */
    public function test_connection_throws_on_unwritable_path(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Filesystem permission tests are not reliable on Windows.');
        }

        $dir = sys_get_temp_dir() . '/chat_readonly_' . uniqid();
        mkdir($dir, 0444);   // create a read-only directory

        $this->expectException(PDOException::class);

        try {
            new Connection($dir . '/chat.sqlite');
        } finally {
            // Always clean up — even if the test fails — so we don't leave
            // read-only directories lying around on the test runner.
            chmod($dir, 0755);
            rmdir($dir);
        }
    }

    /**
     * After a connection is established, the busy_timeout pragma must be set
     * so concurrent write attempts wait rather than fail immediately.
     *
     * Real-world equivalent: two users hitting "send" within the same millisecond.
     * Without busy_timeout, SQLite returns SQLITE_BUSY and the second write fails.
     * With it, SQLite retries internally for up to 5 seconds.
     */
    public function test_busy_timeout_pragma_is_configured(): void
    {
        $dbPath = sys_get_temp_dir() . '/chat_test_' . uniqid() . '.sqlite';

        try {
            $conn = new Connection($dbPath);
            $pdo  = $conn->getPdo();

            // PRAGMA busy_timeout returns the configured value in milliseconds.
            $row = $pdo->query('PRAGMA busy_timeout')->fetch();

            // Our Connection sets it to 5000 ms.
            $this->assertSame(5000, (int) $row['timeout']);
        } finally {
            // Explicitly release all references to the PDO handle so the OS
            // closes the file lock before we try to delete the file (Windows
            // does not allow deleting open files).
            $pdo  = null;
            $conn = null;
            if (file_exists($dbPath)) {
                unlink($dbPath);
            }
        }
    }

    /**
     * A valid but empty database path creates the file and allows queries.
     * This is the "server comes back online after an outage" scenario —
     * the connection is re-established cleanly from scratch.
     */
    public function test_reconnection_to_fresh_database_works(): void
    {
        $dbPath = sys_get_temp_dir() . '/chat_reconnect_' . uniqid() . '.sqlite';

        try {
            // First connection — simulates the server coming back up.
            $conn = new Connection($dbPath);
            $pdo  = $conn->getPdo();

            // The DB file should now exist on disk.
            $this->assertFileExists($dbPath);

            // Basic sanity: we can execute a query on the fresh connection.
            $result = $pdo->query('SELECT 1 AS n')->fetch();
            $this->assertSame(1, (int) $result['n']);
        } finally {
            // Release references before deleting (Windows file-lock requirement).
            $pdo  = null;
            $conn = null;
            if (file_exists($dbPath)) {
                unlink($dbPath);
            }
        }
    }
}
