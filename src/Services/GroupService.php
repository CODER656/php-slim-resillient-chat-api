<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Group;
use App\Repositories\GroupRepository;
use App\Support\Sanitizer;
use RuntimeException;

/**
 * Business rules for group operations.
 */
class GroupService
{
    public function __construct(private readonly GroupRepository $groupRepository) {}

    /**
     * Return all groups — no restrictions, groups are public.
     *
     * @return Group[]
     */
    public function listGroups(): array
    {
        return $this->groupRepository->findAll();
    }

    /**
     * Create a new group.
     *
     * Rules:
     * - Name must be non-empty and ≤ 100 chars.
     * - Name must be unique.
     * - Creator is automatically added as the first member (done inside the repo).
     *
     * @throws RuntimeException on validation failure.
     */
    public function createGroup(string $name, int $createdBy): Group
    {
        // Sanitise before trimming: a name consisting only of control chars
        // must produce an empty-name error, not a DB error.
        $name = Sanitizer::stripControlCharsForLine($name);
        $name = trim($name);

        if ($name === '') {
            throw new RuntimeException('Group name cannot be empty.');
        }

        if (strlen($name) > 100) {
            throw new RuntimeException('Group name cannot exceed 100 characters.');
        }

        // Check uniqueness at the service layer for a friendly error message.
        // The DB UNIQUE constraint is the hard guarantee; this just gives a
        // nicer 400 response instead of a 500 PDOException.
        $existing = $this->groupRepository->findAll();
        foreach ($existing as $group) {
            if (strtolower($group->name) === strtolower($name)) {
                throw new RuntimeException("A group named \"{$name}\" already exists.");
            }
        }

        return $this->groupRepository->create($name, $createdBy);
    }

    /**
     * Add a user to a group.
     *
     * Rules:
     * - Group must exist.
     * - User must not already be a member.
     *
     * @throws RuntimeException on validation failure.
     */
    public function joinGroup(int $groupId, int $userId): void
    {
        $group = $this->groupRepository->findById($groupId);

        if ($group === null) {
            throw new RuntimeException("Group #{$groupId} does not exist.");
        }

        if ($this->groupRepository->isMember($groupId, $userId)) {
            throw new RuntimeException('You are already a member of this group.');
        }

        $this->groupRepository->addMember($groupId, $userId);
    }

    /**
     * Resolve a group by ID or throw a descriptive error.
     * Used by MessageService to validate group existence.
     *
     * @throws RuntimeException if not found.
     */
    public function getGroupOrFail(int $groupId): Group
    {
        $group = $this->groupRepository->findById($groupId);

        if ($group === null) {
            throw new RuntimeException("Group #{$groupId} does not exist.");
        }

        return $group;
    }

    /**
     * Assert membership — throws if the user is not in the group.
     * Used by MessageService before allowing a message to be posted.
     *
     * @throws RuntimeException if not a member.
     */
    public function assertMember(int $groupId, int $userId): void
    {
        if (!$this->groupRepository->isMember($groupId, $userId)) {
            throw new RuntimeException('You must join this group before posting messages.');
        }
    }
}
