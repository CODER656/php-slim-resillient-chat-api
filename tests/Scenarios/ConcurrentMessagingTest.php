<?php

declare(strict_types=1);

namespace Tests\Scenarios;

use App\Repositories\GroupRepository;
use App\Repositories\MessageRepository;
use App\Repositories\UserRepository;
use App\Services\GroupService;
use App\Services\MessageService;
use App\Services\UserService;
use RuntimeException;
use Tests\DatabaseTestCase;

/**
 * Tests concurrent and rapid-fire messaging scenarios.
 *
 * WhatsApp analogy: group chats where multiple members hit "send" at the
 * same time, or a user taps send repeatedly before the first one lands.
 *
 * PHP's in-process tests can't create true OS-level concurrency, but we can:
 *  - Verify that rapid sequential writes all persist (no silent data loss).
 *  - Verify message ordering is maintained under high write volume.
 *  - Verify that two users writing in the same group interleave correctly.
 *  - Verify that duplicate send (client retries) is handled safely.
 */
class ConcurrentMessagingTest extends DatabaseTestCase
{
    private UserService    $userService;
    private GroupService   $groupService;
    private MessageService $messageService;

    protected function setUp(): void
    {
        parent::setUp();

        $userRepo    = new UserRepository($this->connection);
        $groupRepo   = new GroupRepository($this->connection);
        $messageRepo = new MessageRepository($this->connection);

        $this->userService    = new UserService($userRepo);
        $this->groupService   = new GroupService($groupRepo);
        $this->messageService = new MessageService($messageRepo, $this->groupService);
    }

    /**
     * Rapid burst: one user sends 50 messages back-to-back without waiting.
     *
     * WhatsApp equivalent: pasting a wall of text as many separate messages,
     * or a bot flooding a channel.
     *
     * Verifies: no messages are silently dropped under high write load.
     */
    public function test_rapid_burst_of_messages_are_all_persisted(): void
    {
        $alice   = $this->userService->register('alice');
        $groupId = $this->groupService->createGroup('burst-test', $alice->id)->id;

        $total = 50;
        for ($i = 1; $i <= $total; $i++) {
            $this->messageService->postMessage($groupId, $alice->id, "Message {$i}");
        }

        $messages = $this->messageService->getMessages($groupId);

        $this->assertCount($total, $messages, "All {$total} messages must be stored.");
    }

    /**
     * Two users post messages in strict alternation — simulating both typing
     * and submitting at nearly the same instant in a real chat.
     *
     * Verifies: neither user's messages overwrite the other's; all are stored.
     */
    public function test_two_users_posting_simultaneously_both_persist(): void
    {
        $alice = $this->userService->register('alice');
        $bob   = $this->userService->register('bob');

        $groupId = $this->groupService->createGroup('dual-chat', $alice->id)->id;
        $this->groupService->joinGroup($groupId, $bob->id);

        // Interleave writes from both users — closest in-process simulation
        // of two concurrent HTTP requests landing within the same millisecond.
        $rounds = 20;
        for ($i = 1; $i <= $rounds; $i++) {
            $this->messageService->postMessage($groupId, $alice->id, "Alice says {$i}");
            $this->messageService->postMessage($groupId, $bob->id,   "Bob says {$i}");
        }

        $messages = $this->messageService->getMessages($groupId);

        $this->assertCount($rounds * 2, $messages);

        // Each user must still have exactly $rounds messages — no overwriting.
        $aliceMessages = array_filter($messages, fn($m) => $m->userId === $alice->id);
        $bobMessages   = array_filter($messages, fn($m) => $m->userId === $bob->id);

        $this->assertCount($rounds, $aliceMessages, "Alice's messages must all be present.");
        $this->assertCount($rounds, $bobMessages,   "Bob's messages must all be present.");
    }

    /**
     * Messages must be returned oldest-first regardless of how fast they arrive.
     *
     * WhatsApp analogy: when you open a chat you always see messages in the
     * order they were sent, even if the server received several in the same second.
     */
    public function test_messages_are_returned_in_insertion_order(): void
    {
        $alice   = $this->userService->register('alice');
        $groupId = $this->groupService->createGroup('ordered', $alice->id)->id;

        $sent = ['first', 'second', 'third', 'fourth', 'fifth'];
        foreach ($sent as $text) {
            $this->messageService->postMessage($groupId, $alice->id, $text);
        }

        $received = array_map(
            fn($m) => $m->content,
            $this->messageService->getMessages($groupId)
        );

        $this->assertSame($sent, $received, 'Messages must come back in send order.');
    }

    /**
     * Client retry / double-tap: the user's send button registers twice
     * (network blip made them tap again). Each tap creates a separate message.
     *
     * WhatsApp behaviour: you see the message twice. Our app does the same —
     * the DB does not de-duplicate content, only primary keys are unique.
     * This test documents that behaviour explicitly.
     */
    public function test_duplicate_content_messages_are_both_stored(): void
    {
        $alice   = $this->userService->register('alice');
        $groupId = $this->groupService->createGroup('retry-test', $alice->id)->id;

        $this->messageService->postMessage($groupId, $alice->id, 'Hello!');
        $this->messageService->postMessage($groupId, $alice->id, 'Hello!');  // exact retry

        $messages = $this->messageService->getMessages($groupId);

        $this->assertCount(2, $messages);
        $this->assertNotSame($messages[0]->id, $messages[1]->id, 'Each message has a unique ID.');
        $this->assertSame('Hello!', $messages[0]->content);
        $this->assertSame('Hello!', $messages[1]->content);
    }

    /**
     * Two users attempt to create a group with the same name at the "same time".
     *
     * WhatsApp analogy: two admins both hit "Create group" for "Project Alpha"
     * within the same moment.
     *
     * Expected: exactly one succeeds; the other gets a conflict error.
     * This mirrors what a mutex / unique constraint guarantees.
     */
    public function test_simultaneous_group_creation_with_same_name_only_one_succeeds(): void
    {
        $alice = $this->userService->register('alice');
        $bob   = $this->userService->register('bob');

        // Alice succeeds first.
        $group = $this->groupService->createGroup('project-alpha', $alice->id);
        $this->assertSame('project-alpha', $group->name);

        // Bob's attempt (which would have been in-flight at the same time) must fail.
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('already exists');

        $this->groupService->createGroup('project-alpha', $bob->id);
    }

    /**
     * High-volume multi-group scenario: 5 groups, 10 users, each user posts
     * to every group they're a member of.
     *
     * Verifies that messages are correctly scoped to their group — no cross-
     * contamination between groups, even under many rapid writes.
     */
    public function test_messages_are_isolated_per_group_under_high_volume(): void
    {
        $owner    = $this->userService->register('owner');
        $groupIds = [];

        // Create 5 groups.
        for ($g = 1; $g <= 5; $g++) {
            $groupIds[] = $this->groupService->createGroup("group-{$g}", $owner->id)->id;
        }

        // Post 10 messages into each group.
        foreach ($groupIds as $gid) {
            for ($m = 1; $m <= 10; $m++) {
                $this->messageService->postMessage($gid, $owner->id, "msg-{$m}");
            }
        }

        // Each group must contain exactly 10 messages, not 50.
        foreach ($groupIds as $gid) {
            $messages = $this->messageService->getMessages($gid);
            $this->assertCount(10, $messages, "Group #{$gid} must have exactly 10 messages.");
        }
    }
}
