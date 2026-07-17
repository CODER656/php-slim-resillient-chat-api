<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Database\Connection;
use App\Models\Message;
use PDO;
use PDOException;
use RuntimeException;

/**
 * All database operations for the `messages` table live here.
 */
class MessageRepository
{
    private PDO $pdo;

    public function __construct(Connection $connection)
    {
        $this->pdo = $connection->getPdo();
    }

    // -------------------------------------------------------------------------
    // READ
    // -------------------------------------------------------------------------

    /**
     * Return messages in a group, oldest first, with cursor-based pagination.
     *
     * Why cursor pagination instead of OFFSET?
     * OFFSET = "skip N rows" — costs O(N) even for rows you throw away.
     * A cursor (WHERE id < :before_id) uses the primary-key index directly — O(log n).
     * At scale (millions of messages), OFFSET would become unusably slow.
     *
     * @param int      $limit    Number of messages to return (max 200).
     * @param int|null $beforeId Return only messages with id < beforeId (cursor).
     *                           Null means "most recent $limit messages" when combined
     *                           with DESC ordering, but we keep ASC for chat readability
     *                           and instead treat null as "start from beginning".
     * @return Message[]
     */
    public function findByGroupId(int $groupId, int $limit = 50, ?int $beforeId = null): array
    {
        $limit = max(1, min($limit, 200));

        if ($beforeId !== null) {
            // Cursor page: messages before the given ID that belong to this group.
            $stmt = $this->pdo->prepare(
                'SELECT m.id,
                        m.group_id,
                        m.user_id,
                        m.content,
                        m.idempotency_key,
                        m.created_at,
                        u.username
                 FROM   messages m
                 JOIN   users    u ON u.id = m.user_id
                 WHERE  m.group_id = ?
                   AND  m.id < ?
                 ORDER  BY m.id ASC
                 LIMIT  ?'
            );
            $stmt->execute([$groupId, $beforeId, $limit]);
        } else {
            // First page: return the oldest $limit messages in the group.
            $stmt = $this->pdo->prepare(
                'SELECT m.id,
                        m.group_id,
                        m.user_id,
                        m.content,
                        m.idempotency_key,
                        m.created_at,
                        u.username
                 FROM   messages m
                 JOIN   users    u ON u.id = m.user_id
                 WHERE  m.group_id = ?
                 ORDER  BY m.id ASC
                 LIMIT  ?'
            );
            $stmt->execute([$groupId, $limit]);
        }

        return array_map(
            fn(array $row) => Message::fromArray($row),
            $stmt->fetchAll()
        );
    }

    /**
     * Look up a message by its idempotency key.
     *
     * Idempotency analogy: a transaction reference number — presenting the same reference
     * twice returns the original transaction, not a new duplicate operation.
     *
     * Returns null if no message with this key exists yet.
     */
    public function findByIdempotencyKey(string $key): ?Message
    {
        $stmt = $this->pdo->prepare(
            'SELECT m.id,
                    m.group_id,
                    m.user_id,
                    m.content,
                    m.idempotency_key,
                    m.created_at,
                    u.username
             FROM   messages m
             JOIN   users    u ON u.id = m.user_id
             WHERE  m.idempotency_key = ?
             LIMIT  1'
        );
        $stmt->execute([$key]);
        $row = $stmt->fetch();
        return $row ? Message::fromArray($row) : null;
    }

    // -------------------------------------------------------------------------
    // WRITE
    // -------------------------------------------------------------------------

    /**
     * @param string|null $idempotencyKey Optional client-supplied deduplication key.
     * @throws RuntimeException on DB failure.
     */
    public function create(
        int     $groupId,
        int     $userId,
        string  $content,
        ?string $idempotencyKey = null,
    ): Message {
        try {
            $stmt = $this->pdo->prepare(
                'INSERT INTO messages (group_id, user_id, content, idempotency_key)
                 VALUES (?, ?, ?, ?)'
            );
            $stmt->execute([$groupId, $userId, $content, $idempotencyKey]);

            $id = (int) $this->pdo->lastInsertId();

            // Re-fetch with the JOIN so the returned model includes the username.
            $stmt = $this->pdo->prepare(
                'SELECT m.id,
                        m.group_id,
                        m.user_id,
                        m.content,
                        m.idempotency_key,
                        m.created_at,
                        u.username
                 FROM   messages m
                 JOIN   users    u ON u.id = m.user_id
                 WHERE  m.id = ?'
            );
            $stmt->execute([$id]);

            return Message::fromArray($stmt->fetch());
        } catch (PDOException $e) {
            throw new RuntimeException(
                'Failed to store message: ' . $e->getMessage(),
                (int) $e->getCode(),
                $e
            );
        }
    }
}

