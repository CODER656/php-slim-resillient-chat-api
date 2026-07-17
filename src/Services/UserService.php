<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use App\Repositories\UserRepository;
use App\Support\Sanitizer;
use RuntimeException;

/**
 * Business rules for user operations.
 *
 * The Controller checks HTTP input shape (is the field present?).
 * This class checks business rules (is the username already taken?).
 * The Repository only runs SQL — it never validates.
 */
class UserService
{
    public function __construct(private readonly UserRepository $userRepository) {}

    /**
     * Register a new user.
     *
     * Rules:
     * - Username must be non-empty and ≤ 50 chars.
     * - Username must be unique across all users.
     * - A cryptographically random token is generated here so the caller
     *   never has to think about token format or entropy.
     *
     * @throws RuntimeException when validation fails.
     */
    public function register(string $username): User
    {
        // Strip control characters before any other processing to prevent
        // invisible bytes from sneaking into usernames.
        $username = Sanitizer::stripControlCharsForLine($username);
        $username = trim($username);

        if ($username === '') {
            throw new RuntimeException('Username cannot be empty.');
        }

        if (strlen($username) > 50) {
            throw new RuntimeException('Username cannot exceed 50 characters.');
        }

        if ($this->userRepository->findByUsername($username) !== null) {
            throw new RuntimeException("Username \"{$username}\" is already taken.");
        }

        $token = bin2hex(random_bytes(32));

        return $this->userRepository->create($username, $token);
    }

    public function getUserByToken(string $token): User
    {
        $user = $this->userRepository->findByToken($token);

        if ($user === null) {
            throw new RuntimeException('Invalid or missing authentication token.');
        }

        return $user;
    }
}
