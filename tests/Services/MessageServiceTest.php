<?php

declare(strict_types=1);

namespace Tests\Services;

use App\Repositories\GroupRepository;
use App\Repositories\MessageRepository;
use App\Repositories\UserRepository;
use App\Services\GroupService;
use App\Services\MessageService;
use App\Services\UserService;
use RuntimeException;
use Tests\DatabaseTestCase;

/**
 * Tests for MessageService.
 */
class MessageServiceTest extends DatabaseTestCase
{
    private MessageService $messageService;
    private GroupService   $groupService;
    private int $userId;    // a user who is a member of the test group
    private int $groupId;   // a group the user belongs to

    protected function setUp(): void
    {
        parent::setUp();

        $userRepo    = new UserRepository($this->connection);
        $groupRepo   = new GroupRepository($this->connection);
        $messageRepo = new MessageRepository($this->connection);

        $userService         = new UserService($userRepo);
        $this->groupService  = new GroupService($groupRepo);
        $this->messageService = new MessageService($messageRepo, $this->groupService);

        // Create a user and a group so each test starts in a realistic state.
        $this->userId  = $userService->register('alice')->id;
        $this->groupId = $this->groupService->createGroup('general', $this->userId)->id;
    }

    // ------------------------------------------------------------------
    // Post message — happy path
    // ------------------------------------------------------------------

    public function test_post_message_returns_message_with_correct_content(): void
    {
        $message = $this->messageService->postMessage($this->groupId, $this->userId, 'Hello!');

        $this->assertSame('Hello!', $message->content);
    }

    public function test_post_message_stores_correct_user_and_group(): void
    {
        $message = $this->messageService->postMessage($this->groupId, $this->userId, 'Hi');

        $this->assertSame($this->userId,  $message->userId);
        $this->assertSame($this->groupId, $message->groupId);
    }

    public function test_post_message_includes_username_in_result(): void
    {
        $message = $this->messageService->postMessage($this->groupId, $this->userId, 'Hi');

        // The repository JOINs the users table, so username should be populated.
        $this->assertSame('alice', $message->username);
    }

    // ------------------------------------------------------------------
    // Post message — validation errors
    // ------------------------------------------------------------------

    public function test_post_message_throws_on_empty_content(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Message content cannot be empty.');

        $this->messageService->postMessage($this->groupId, $this->userId, '   ');
    }

    public function test_post_message_throws_on_content_exceeding_2000_chars(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Message content cannot exceed 2000 characters.');

        $this->messageService->postMessage($this->groupId, $this->userId, str_repeat('x', 2001));
    }

    public function test_post_message_throws_when_user_not_a_member(): void
    {
        $userService = new UserService(new UserRepository($this->connection));
        $bob         = $userService->register('bob');   // bob has NOT joined the group

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('must join this group');

        $this->messageService->postMessage($this->groupId, $bob->id, 'Hello!');
    }

    public function test_post_message_throws_on_non_existent_group(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('does not exist');

        $this->messageService->postMessage(9999, $this->userId, 'Hello!');
    }

    // ------------------------------------------------------------------
    // Get messages
    // ------------------------------------------------------------------

    public function test_get_messages_returns_all_messages_in_order(): void
    {
        $this->messageService->postMessage($this->groupId, $this->userId, 'First');
        $this->messageService->postMessage($this->groupId, $this->userId, 'Second');

        $messages = $this->messageService->getMessages($this->groupId);

        $this->assertCount(2, $messages);
        $this->assertSame('First',  $messages[0]->content);
        $this->assertSame('Second', $messages[1]->content);
    }

    public function test_get_messages_returns_empty_array_for_group_with_no_messages(): void
    {
        $messages = $this->messageService->getMessages($this->groupId);

        $this->assertSame([], $messages);
    }

    public function test_get_messages_throws_on_non_existent_group(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('does not exist');

        $this->messageService->getMessages(9999);
    }
}
