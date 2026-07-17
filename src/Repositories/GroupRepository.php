<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Database\Connection;
use App\Models\Group;
use PDO;
use PDOException;
use RuntimeException;

/**
 * All database operations for `groups` and `group_members` live here.
 * The two tables are tightly related so one repository covers both.
 */
class GroupRepository
{
    private PDO $pdo;

    public function __construct(Connection $connection)
    {
        $this->pdo = $connection->getPdo();
    }

    /**
     * @return Group[]
     */
    public function findAll(): array
    {
        $stmt = $this->pdo->query('SELECT * FROM groups ORDER BY created_at DESC');
        assert($stmt instanceof \PDOStatement);
        return array_map(fn(array $row) => Group::fromArray($row), $stmt->fetchAll());
    }

    public function findById(int $id): ?Group
    {
        $stmt = $this->pdo->prepare('SELECT * FROM groups WHERE id = ? LIMIT 1');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return $row ? Group::fromArray($row) : null;
    }

    public function isMember(int $groupId, int $userId): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT 1 FROM group_members WHERE group_id = ? AND user_id = ? LIMIT 1'
        );
        $stmt->execute([$groupId, $userId]);
        return (bool) $stmt->fetch();
    }

    /**
     * Insert a new group and add the creator as the first member.
     *
     * Wrapped in a transaction so both rows are written atomically —
     * a partial write (group without creator membership) is impossible.
     *
     * @throws RuntimeException on DB failure.
     */
    public function create(string $name, int $createdBy): Group
    {
        try {
            $this->pdo->beginTransaction();

            $stmt = $this->pdo->prepare(
                'INSERT INTO groups (name, created_by) VALUES (?, ?)'
            );
            $stmt->execute([$name, $createdBy]);

            $id = (int) $this->pdo->lastInsertId();

            $this->addMember($id, $createdBy);

            $this->pdo->commit();

            return $this->findById($id)
                ?? throw new RuntimeException('Group vanished immediately after insert.');
        } catch (PDOException $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw new RuntimeException(
                'Failed to create group: ' . $e->getMessage(),
                (int) $e->getCode(),
                $e
            );
        }
    }

    /**
     * @throws RuntimeException on DB failure.
     */
    public function addMember(int $groupId, int $userId): void
    {
        try {
            $stmt = $this->pdo->prepare(
                'INSERT INTO group_members (group_id, user_id) VALUES (?, ?)'
            );
            $stmt->execute([$groupId, $userId]);
        } catch (PDOException $e) {
            throw new RuntimeException(
                'Failed to add member: ' . $e->getMessage(),
                (int) $e->getCode(),
                $e
            );
        }
    }
}
