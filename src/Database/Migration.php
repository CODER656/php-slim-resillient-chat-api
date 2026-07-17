<?php

declare(strict_types=1);

namespace App\Database;

use PDO;

/**
 * Creates the database schema when the application boots.
 *
 * Using "CREATE TABLE IF NOT EXISTS" makes this safe to run on every
 * request — it only does real work the very first time.
 *
 * Schema overview:
 *
 *  users          – one row per registered user; `token` is the API key.
 *  groups         – a named chat room created by a user.
 *  group_members  – many-to-many: which users have joined which groups.
 *  messages       – individual messages inside a group.
 *
 * Indexes (created separately so IF NOT EXISTS logic is straightforward):
 *  idx_users_token              – fast O(log n) token lookup on every auth'd request.
 *  idx_messages_group_id        – fast message listing by group (covers pagination).
 *  idx_messages_idempotency_key – fast duplicate-send detection.
 */
class Migration
{
    private PDO $pdo;

    public function __construct(Connection $connection)
    {
        $this->pdo = $connection->getPdo();
    }

    public function run(): void
    {
        $this->createUsersTable();
        $this->createGroupsTable();
        $this->createGroupMembersTable();
        $this->createMessagesTable();
        $this->createIndexes();
    }

    private function createUsersTable(): void
    {
        $this->pdo->exec(<<<SQL
            CREATE TABLE IF NOT EXISTS users (
                id         INTEGER PRIMARY KEY AUTOINCREMENT,
                username   TEXT    NOT NULL UNIQUE,
                token      TEXT    NOT NULL UNIQUE,
                created_at TEXT    NOT NULL DEFAULT (datetime('now'))
            )
        SQL);
    }

    private function createGroupsTable(): void
    {
        $this->pdo->exec(<<<SQL
            CREATE TABLE IF NOT EXISTS groups (
                id         INTEGER PRIMARY KEY AUTOINCREMENT,
                name       TEXT    NOT NULL UNIQUE,
                created_by INTEGER NOT NULL,
                created_at TEXT    NOT NULL DEFAULT (datetime('now')),
                FOREIGN KEY (created_by) REFERENCES users(id)
            )
        SQL);
    }

    private function createGroupMembersTable(): void
    {
        $this->pdo->exec(<<<SQL
            CREATE TABLE IF NOT EXISTS group_members (
                id        INTEGER PRIMARY KEY AUTOINCREMENT,
                group_id  INTEGER NOT NULL,
                user_id   INTEGER NOT NULL,
                joined_at TEXT    NOT NULL DEFAULT (datetime('now')),
                UNIQUE (group_id, user_id),
                FOREIGN KEY (group_id) REFERENCES groups(id),
                FOREIGN KEY (user_id)  REFERENCES users(id)
            )
        SQL);
    }

    private function createMessagesTable(): void
    {
        // idempotency_key: an optional client-supplied UUID/token.
        // If the same key arrives twice (network retry, double-tap) we return
        // the original message instead of inserting a duplicate.
        // UNIQUE + NULL is intentional: multiple NULL values are allowed in SQL
        // (NULL != NULL), so rows without a key don't conflict with each other.
        $this->pdo->exec(<<<SQL
            CREATE TABLE IF NOT EXISTS messages (
                id               INTEGER PRIMARY KEY AUTOINCREMENT,
                group_id         INTEGER NOT NULL,
                user_id          INTEGER NOT NULL,
                content          TEXT    NOT NULL,
                idempotency_key  TEXT    UNIQUE,
                created_at       TEXT    NOT NULL DEFAULT (datetime('now')),
                FOREIGN KEY (group_id) REFERENCES groups(id),
                FOREIGN KEY (user_id)  REFERENCES users(id)
            )
        SQL);
    }

    private function createIndexes(): void
    {
        // idx_users_token: O(log n) token lookup on every authenticated request.
        $this->pdo->exec(
            'CREATE INDEX IF NOT EXISTS idx_users_token
             ON users(token)'
        );

        // Composite (group_id, id) covers both the WHERE and ORDER BY in pagination.
        $this->pdo->exec(
            'CREATE INDEX IF NOT EXISTS idx_messages_group_id
             ON messages(group_id, id)'
        );

        $this->pdo->exec(
            'CREATE INDEX IF NOT EXISTS idx_messages_idempotency_key
             ON messages(idempotency_key)
             WHERE idempotency_key IS NOT NULL'
        );
    }
}
