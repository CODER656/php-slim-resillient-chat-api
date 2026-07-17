<?php

declare(strict_types=1);

namespace App\Models;

/**
 * Represents a single row from the `messages` table.
 *
 * `username` is not a DB column on this table — it is joined in from
 * the `users` table by the repository so the API response is useful
 * without the client needing to make a second request.
 * It is nullable because a plain SELECT without the JOIN won't have it.
 */
class Message
{
    public function __construct(
        public readonly int     $id,
        public readonly int     $groupId,
        public readonly int     $userId,
        public readonly string  $content,
        public readonly string  $createdAt,
        public readonly ?string $username = null,        // joined from users table
        public readonly ?string $idempotencyKey = null,  // supplied by the client on POST
    ) {}

    /**
     * Build a Message from a raw PDO result row.
     *
     * @param array<string, mixed> $row
     */
    public static function fromArray(array $row): self
    {
        return new self(
            id:             (int) $row['id'],
            groupId:        (int) $row['group_id'],
            userId:         (int) $row['user_id'],
            content:        (string) $row['content'],
            createdAt:      (string) $row['created_at'],
            username:       isset($row['username'])        ? (string) $row['username']        : null,
            idempotencyKey: isset($row['idempotency_key']) ? (string) $row['idempotency_key'] : null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id'         => $this->id,
            'group_id'   => $this->groupId,
            'user_id'    => $this->userId,
            'username'   => $this->username,
            'content'    => $this->content,
            'created_at' => $this->createdAt,
        ];
        // idempotency_key is intentionally omitted from responses —
        // it is an internal deduplication mechanism, not part of the public API.
    }
}
