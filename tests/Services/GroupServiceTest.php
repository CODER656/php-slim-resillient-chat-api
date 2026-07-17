<?php

declare(strict_types=1);

namespace Tests\Services;

use App\Repositories\GroupRepository;
use App\Repositories\UserRepository;
use App\Services\GroupService;
use App\Services\UserService;
use RuntimeException;
use Tests\DatabaseTestCase;

/**
 * Tests for GroupService.
 *
 * We register real users via UserService instead of inserting raw rows,
 * because that mirrors how the app actually works and avoids coupling
 * tests to low-level SQL details.
 */
class GroupServiceTest extends DatabaseTestCase
{
    private GroupService $groupService;
    private int $userId;   // a real user created before each test

    protected function setUp(): void
    {
        parent::setUp();

        $groupRepo  = new GroupRepository($this->connection);
        $userRepo   = new UserRepository($this->connection);

        $this->groupService = new GroupService($groupRepo);

        // Seed one user that most tests will act on behalf of.
        $userService  = new UserService($userRepo);
        $this->userId = $userService->register('testuser')->id;
    }

    // ------------------------------------------------------------------
    // Create group — happy path
    // ------------------------------------------------------------------

    public function test_create_group_returns_group_with_correct_name(): void
    {
        $group = $this->groupService->createGroup('general', $this->userId);

        $this->assertSame('general', $group->name);
    }

    public function test_create_group_sets_created_by_to_creator(): void
    {
        $group = $this->groupService->createGroup('general', $this->userId);

        $this->assertSame($this->userId, $group->createdBy);
    }

    public function test_creator_is_automatically_a_member(): void
    {
        $group = $this->groupService->createGroup('general', $this->userId);

        // isMember is internal to the repo, so we verify via the service assertion.
        // If the creator weren't a member, assertMember would throw.
        $this->groupService->assertMember($group->id, $this->userId);
        $this->assertTrue(true);  // reached without exception
    }

    // ------------------------------------------------------------------
    // Create group — validation errors
    // ------------------------------------------------------------------

    public function test_create_group_throws_on_empty_name(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Group name cannot be empty.');

        $this->groupService->createGroup('   ', $this->userId);
    }

    public function test_create_group_throws_on_name_exceeding_100_chars(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Group name cannot exceed 100 characters.');

        $this->groupService->createGroup(str_repeat('a', 101), $this->userId);
    }

    public function test_create_group_throws_on_duplicate_name(): void
    {
        $this->groupService->createGroup('general', $this->userId);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('already exists');

        $this->groupService->createGroup('general', $this->userId);
    }

    // ------------------------------------------------------------------
    // List groups
    // ------------------------------------------------------------------

    public function test_list_groups_returns_all_created_groups(): void
    {
        $this->groupService->createGroup('general', $this->userId);
        $this->groupService->createGroup('random', $this->userId);

        $groups = $this->groupService->listGroups();

        $this->assertCount(2, $groups);
    }

    public function test_list_groups_returns_empty_array_when_none_exist(): void
    {
        $this->assertSame([], $this->groupService->listGroups());
    }

    // ------------------------------------------------------------------
    // Join group
    // ------------------------------------------------------------------

    public function test_join_group_adds_new_member(): void
    {
        // Create a second user to join.
        $userService = new UserService(new UserRepository($this->connection));
        $bob         = $userService->register('bob');

        $group = $this->groupService->createGroup('general', $this->userId);
        $this->groupService->joinGroup($group->id, $bob->id);

        // assertMember throws if bob is not a member — reaching it means success.
        $this->groupService->assertMember($group->id, $bob->id);
        $this->assertTrue(true);
    }

    public function test_join_group_throws_when_already_a_member(): void
    {
        $group = $this->groupService->createGroup('general', $this->userId);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('already a member');

        // userId is the creator, so they're already a member.
        $this->groupService->joinGroup($group->id, $this->userId);
    }

    public function test_join_group_throws_on_non_existent_group(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('does not exist');

        $this->groupService->joinGroup(9999, $this->userId);
    }

    // ------------------------------------------------------------------
    // assertMember
    // ------------------------------------------------------------------

    public function test_assert_member_throws_when_not_a_member(): void
    {
        $userService = new UserService(new UserRepository($this->connection));
        $bob         = $userService->register('bob');

        $group = $this->groupService->createGroup('general', $this->userId);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('must join this group');

        $this->groupService->assertMember($group->id, $bob->id);
    }
}
