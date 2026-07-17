<?php

declare(strict_types=1);

namespace Tests\Services;

use App\Repositories\GroupRepository;
use App\Repositories\MessageRepository;
use App\Repositories\UserRepository;
use App\Services\GroupService;
use App\Services\MessageService;
use App\Services\UserService;
use App\Support\Sanitizer;
use RuntimeException;
use Tests\DatabaseTestCase;

/**
 * Resilience tests.
 *
 * These cover the features that are critical for a production-ready, resilient backend:
 *   - Idempotency: sending the same request twice must not create a duplicate.
 *   - Pagination:  large message lists must be fetchable in pages.
 *   - Sanitisation: malicious input (null bytes, control chars) must be stripped.
 */
class ResilienceTest extends DatabaseTestCase
{
    private UserService    $userService;
    private GroupService   $groupService;
    private MessageService $messageService;

    private int $aliceId;
    private int $groupId;

    protected function setUp(): void
    {
        parent::setUp();

        $userRepo    = new UserRepository($this->connection);
        $groupRepo   = new GroupRepository($this->connection);
        $messageRepo = new MessageRepository($this->connection);

        $this->userService    = new UserService($userRepo);
        $this->groupService   = new GroupService($groupRepo);
        $this->messageService = new MessageService($messageRepo, $this->groupService);

        $this->aliceId = $this->userService->register('alice')->id;
        $this->groupId = $this->groupService->createGroup('general', $this->aliceId)->id;
    }

    // =========================================================================
    // IDEMPOTENCY
    // =========================================================================

    /**
     * Sending the same idempotency key twice must return the same message object
     * and must NOT insert a second row into the database.
     *
     * Idempotency analogy: an action/payment instruction with the same reference number
     * should result in exactly one application, never two.
     */
    public function test_idempotent_message_returns_same_message_on_retry(): void
    {
        $key = 'idem-key-' . bin2hex(random_bytes(8));

        $first  = $this->messageService->postMessage($this->groupId, $this->aliceId, 'Hello!', $key);
        $second = $this->messageService->postMessage($this->groupId, $this->aliceId, 'Hello!', $key);

        $this->assertSame($first->id, $second->id, 'Retry must return the same message id.');
        $this->assertSame($first->content, $second->content);
    }

    /**
     * After two sends with the same key, only one row must exist in the DB.
     */
    public function test_idempotent_message_does_not_duplicate_row(): void
    {
        $key = 'dedup-' . bin2hex(random_bytes(8));

        $this->messageService->postMessage($this->groupId, $this->aliceId, 'Pay €100', $key);
        $this->messageService->postMessage($this->groupId, $this->aliceId, 'Pay €100', $key);

        $messages = $this->messageService->getMessages($this->groupId);
        $this->assertCount(1, $messages, 'Duplicate idempotent send must produce exactly 1 row.');
    }

    /**
     * Two different idempotency keys must create two distinct messages.
     */
    public function test_different_idempotency_keys_create_distinct_messages(): void
    {
        $this->messageService->postMessage($this->groupId, $this->aliceId, 'First',  'key-a');
        $this->messageService->postMessage($this->groupId, $this->aliceId, 'Second', 'key-b');

        $messages = $this->messageService->getMessages($this->groupId);
        $this->assertCount(2, $messages);
        $this->assertNotSame($messages[0]->id, $messages[1]->id);
    }

    /**
     * A null / absent idempotency key must always create a new message (no dedup).
     */
    public function test_null_idempotency_key_always_creates_new_message(): void
    {
        $this->messageService->postMessage($this->groupId, $this->aliceId, 'Msg A');
        $this->messageService->postMessage($this->groupId, $this->aliceId, 'Msg A');

        $messages = $this->messageService->getMessages($this->groupId);
        $this->assertCount(2, $messages, 'Without an idempotency key every call must insert a new row.');
    }

    // =========================================================================
    // CURSOR PAGINATION
    // =========================================================================

    /**
     * Default page size is 50.
     */
    public function test_default_limit_returns_at_most_50_messages(): void
    {
        // Insert 60 messages.
        for ($i = 1; $i <= 60; $i++) {
            $this->messageService->postMessage($this->groupId, $this->aliceId, "Msg $i");
        }

        $page = $this->messageService->getMessages($this->groupId);
        $this->assertCount(50, $page, 'Default limit must be 50.');
    }

    /**
     * The caller can request fewer messages via $limit.
     */
    public function test_custom_limit_is_respected(): void
    {
        for ($i = 1; $i <= 20; $i++) {
            $this->messageService->postMessage($this->groupId, $this->aliceId, "Msg $i");
        }

        $page = $this->messageService->getMessages($this->groupId, 5);
        $this->assertCount(5, $page);
    }

    /**
     * Hard ceiling of 200 messages — callers cannot retrieve unbounded result sets.
     */
    public function test_limit_is_capped_at_200(): void
    {
        for ($i = 1; $i <= 250; $i++) {
            $this->messageService->postMessage($this->groupId, $this->aliceId, "Msg $i");
        }

        // Even if the repo enforces the cap, the service should pass through a
        // sane value — any result ≤ 200 is acceptable.
        $page = $this->messageService->getMessages($this->groupId, 9999);
        $this->assertLessThanOrEqual(200, count($page), 'Result set must never exceed 200 rows.');
    }

    /**
     * $beforeId cursor returns only messages with id < cursor, oldest first.
     */
    public function test_before_id_cursor_returns_earlier_messages(): void
    {
        $ids = [];
        for ($i = 1; $i <= 10; $i++) {
            $ids[] = $this->messageService->postMessage(
                $this->groupId, $this->aliceId, "Msg $i"
            )->id;
        }

        // Ask for messages before the 6th message.
        $cursor = $ids[5]; // id of the 6th message (0-indexed)
        $page   = $this->messageService->getMessages($this->groupId, 50, $cursor);

        $this->assertCount(5, $page, 'Only messages with id < cursor should be returned.');
        foreach ($page as $msg) {
            $this->assertLessThan($cursor, $msg->id, 'All returned ids must be < cursor.');
        }
    }

    /**
     * Messages are returned in ascending id order (oldest first = natural chat order).
     */
    public function test_messages_are_ordered_oldest_first(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->messageService->postMessage($this->groupId, $this->aliceId, "Msg $i");
        }

        $messages = $this->messageService->getMessages($this->groupId);

        for ($i = 0; $i < count($messages) - 1; $i++) {
            $this->assertLessThan(
                $messages[$i + 1]->id,
                $messages[$i]->id,
                'Messages must be ordered by ascending id.'
            );
        }
    }

    // =========================================================================
    // INPUT SANITISATION
    // =========================================================================

    /**
     * Null bytes and control characters must be stripped from message bodies.
     * They have no valid meaning in a chat context and can be used for
     * injection attacks or to corrupt log files.
     */
    public function test_null_bytes_stripped_from_message_content(): void
    {
        // A null byte (\x00) embedded in the middle of the string.
        $msg = $this->messageService->postMessage(
            $this->groupId,
            $this->aliceId,
            "Hello\x00World",
        );
        $this->assertStringNotContainsString("\x00", $msg->content);
        $this->assertSame('HelloWorld', $msg->content);
    }

    /**
     * Control characters (ESC, SOH, etc.) are stripped from message bodies
     * but legitimate whitespace (\n, \r, \t) is preserved.
     */
    public function test_control_chars_stripped_preserving_whitespace(): void
    {
        $input  = "Line1\nLine2\tTabbed\x1BEscape";
        $result = Sanitizer::stripControlChars($input);

        $this->assertStringContainsString("\n", $result, 'Newline must be preserved.');
        $this->assertStringContainsString("\t", $result, 'Tab must be preserved.');
        $this->assertStringNotContainsString("\x1B", $result, 'ESC must be stripped.');
    }

    /**
     * Emoji and multi-byte UTF-8 characters must be preserved.
     * Unicode support is non-negotiable for modern applications.
     */
    public function test_emoji_preserved_in_message_content(): void
    {
        $msg = $this->messageService->postMessage(
            $this->groupId,
            $this->aliceId,
            'Transfer 💸 completed ✅',
        );
        $this->assertStringContainsString('💸', $msg->content);
        $this->assertStringContainsString('✅', $msg->content);
    }

    /**
     * Control characters in usernames must be stripped.
     */
    public function test_control_chars_stripped_from_username(): void
    {
        // Register as "alice\x01" — the \x01 must be silently stripped.
        $user = $this->userService->register("bob\x01");
        $this->assertSame('bob', $user->username);
    }

    /**
     * A username consisting entirely of control characters becomes empty,
     * triggering the "cannot be empty" validation error.
     */
    public function test_username_of_only_control_chars_throws(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/empty/i');
        $this->userService->register("\x01\x02\x03");
    }

    /**
     * Control characters in group names must be stripped.
     */
    public function test_control_chars_stripped_from_group_name(): void
    {
        $bobId = $this->userService->register('bob')->id;
        $group = $this->groupService->createGroup("finance\x01", $bobId);
        $this->assertSame('finance', $group->name);
    }

    // =========================================================================
    // ATOMIC GROUP CREATION (TRANSACTION)
    // =========================================================================

    /**
     * When a group is created, the creator must automatically be a member.
     * This is guaranteed by wrapping both INSERTs in a transaction so they
     * can never be partially applied.
     */
    public function test_group_creator_is_automatically_a_member(): void
    {
        $bobId  = $this->userService->register('bob')->id;
        $group  = $this->groupService->createGroup('payments', $bobId);

        // Posting a message requires membership — if the creator is not a
        // member, this line will throw "not a member of this group".
        $msg = $this->messageService->postMessage($group->id, $bobId, 'Hi from creator');
        $this->assertSame('Hi from creator', $msg->content);
    }
}
