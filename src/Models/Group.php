<?php

declare(strict_types=1);

namespace App\Models;

/**
 * Represents a single row from the `groups` table.
 *
 * Note: PHP reserves the word `Group` as a class name in some contexts,
 * but it is valid here under a namespace. If you ever hit a conflict, rename
 * to `ChatGroup`.
 */
class Group
{
    public function __construct(
        public readonly int    $id,
        public readonly string $name,
        public readonly int    $createdBy,  // foreign key → users.id
        public readonly string $createdAt,
    ) {}

    /**
     * Build a Group from a raw PDO result row.
     *
     * @param array<string, mixed> $row
     */
    public static function fromArray(array $row): self
    {
        return new self(
            id:        (int) $row['id'],
            name:      (string) $row['name'],
            createdBy: (int) $row['created_by'],
            createdAt: (string) $row['created_at'],
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id'         => $this->id,
            'name'       => $this->name,
            'created_by' => $this->createdBy,
            'created_at' => $this->createdAt,
        ];
    }
}
