<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Message;
use App\Repositories\MessageRepository;
use App\Support\Sanitizer;
use RuntimeException;

/**
 * Business rules for message operations.
 *
 * GroupService is injected here (not GroupRepository) because membership
 * and group-existence checks are GroupService's responsibility.
 * Reusing service logic prevents duplicate rules.
 */
class MessageService
{
    public function __construct(
        private readonly MessageRepository $messageRepository,
        private readonly GroupService      $groupService,
    ) {}

    /**
     * Return messages in a group with cursor-based pagination.
     *
     * Any authenticated user can read messages regardless of membership —
     * groups are public. We still verify the group exists so callers get
     * a 404 rather than an empty array for a non-existent group.
     *
     * @return Message[]
     * @throws RuntimeException if the group does not exist.
     */
    public function getMessages(int $groupId, int $limit = 50, ?int $beforeId = null): array
    {
        // Will throw if the group doesn't exist.
        $this->groupService->getGroupOrFail($groupId);

        return $this->messageRepository->findByGroupId($groupId, $limit, $beforeId);
    }

    /**
     * Post a message to a group, with optional idempotency.
     *
     * Rules:
     * - Group must exist.
     * - Sender must be a member of the group.
     * - Content must be non-empty and ≤ 2000 chars.
     * - If an idempotency key is provided and a message with that key already
     *   exists, the existing message is returned without inserting a new row.
     *   This mirrors how standard APIs (like Stripe) handle duplicate requests:
     *   identical reference → identical outcome, no duplicates.
     *
     * @throws RuntimeException on any rule violation.
     */
    public function postMessage(
        int     $groupId,
        int     $userId,
        string  $content,
        ?string $idempotencyKey = null,
        bool    &$created = true,
    ): Message {
        if ($idempotencyKey !== null && $idempotencyKey !== '') {
            $existing = $this->messageRepository->findByIdempotencyKey($idempotencyKey);
            if ($existing !== null) {
                $created = false;
                return $existing;
            }
        } else {
            $idempotencyKey = null;
        }

        // Throws if group doesn't exist.
        $this->groupService->getGroupOrFail($groupId);
        $this->groupService->assertMember($groupId, $userId);

        // Strips control characters (null bytes, escape sequences) while preserving \n, \r, \t.
        $content = Sanitizer::stripControlChars($content);
        $content = trim($content);

        if ($content === '') {
            throw new RuntimeException('Message content cannot be empty.');
        }

        if (strlen($content) > 2000) {
            throw new RuntimeException('Message content cannot exceed 2000 characters.');
        }

        $created = true;
        return $this->messageRepository->create($groupId, $userId, $content, $idempotencyKey);
    }
}
