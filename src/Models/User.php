<?php

declare(strict_types=1);

namespace App\Models;

/**
 * Represents a single row from the `users` table.
 *
 * Why a model class instead of passing raw arrays around?
 * - Type safety: every property has a declared type, so a typo on a key
 *   is a PHP error rather than a silent null.
 * - Self-documenting: reading this class tells you exactly what a "user" is.
 * - Single conversion point: the raw DB array is mapped here once via
 *   fromArray(); the rest of the app always deals with a User object.
 */
class User
{
    public function __construct(
        public readonly int    $id,
        public readonly string $username,
        public readonly string $token,
        public readonly string $createdAt,
    ) {}

    /**
     * Build a User from the associative array that PDO returns.
     *
     * @param array<string, mixed> $row  A raw row from the `users` table.
     */
    public static function fromArray(array $row): self
    {
        return new self(
            id:        (int) $row['id'],
            username:  (string) $row['username'],
            token:     (string) $row['token'],
            createdAt: (string) $row['created_at'],
        );
    }

    /**
     * Converts the model to a plain array for JSON API responses.
     * The token is intentionally excluded — we never send it back to clients.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id'         => $this->id,
            'username'   => $this->username,
            'created_at' => $this->createdAt,
        ];
    }
}
