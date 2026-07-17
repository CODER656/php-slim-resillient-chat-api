<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Database\Connection;
use App\Models\User;
use PDO;
use PDOException;
use RuntimeException;

/**
 * All database operations that involve the `users` table live here.
 * Nothing outside this class is allowed to write SQL about users.
 */
class UserRepository
{
    private PDO $pdo;

    public function __construct(Connection $connection)
    {
        $this->pdo = $connection->getPdo();
    }

    public function findByToken(string $token): ?User
    {
        $stmt = $this->pdo->prepare('SELECT * FROM users WHERE token = ? LIMIT 1');
        $stmt->execute([$token]);
        $row = $stmt->fetch();
        return $row ? User::fromArray($row) : null;
    }

    public function findById(int $id): ?User
    {
        $stmt = $this->pdo->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return $row ? User::fromArray($row) : null;
    }

    public function findByUsername(string $username): ?User
    {
        $stmt = $this->pdo->prepare('SELECT * FROM users WHERE username = ? LIMIT 1');
        $stmt->execute([$username]);
        $row = $stmt->fetch();
        return $row ? User::fromArray($row) : null;
    }

    public function create(string $username, string $token): User
    {
        try {
            $stmt = $this->pdo->prepare(
                'INSERT INTO users (username, token) VALUES (?, ?)'
            );
            $stmt->execute([$username, $token]);

            $id = (int) $this->pdo->lastInsertId();

            return $this->findById($id)
                ?? throw new \RuntimeException('User vanished immediately after insert.');
        } catch (PDOException $e) {
            throw new RuntimeException(
                'Failed to create user: ' . $e->getMessage(),
                (int) $e->getCode(),
                $e
            );
        }
    }
}
