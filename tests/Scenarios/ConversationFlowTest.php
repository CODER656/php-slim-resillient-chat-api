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
 * End-to-end conversation flow tests modelled on real WhatsApp patterns.
 *
 * Each test walks through a complete, realistic user journey rather than
 * testing a single method in isolation. This is the "integration" layer —
 * all real classes, real in-memory DB, no mocks.
 */
class ConversationFlowTest extends DatabaseTestCase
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

    // ------------------------------------------------------------------
    // Scenario 1 — Token remains valid after "reconnect"
    //
    // WhatsApp analogy: you close the app, turn airplane mode on and off,
    // then reopen. You're still logged in — the same token works.
    // ------------------------------------------------------------------

    public function test_token_is_still_valid_after_simulated_reconnect(): void
    {
        $alice = $this->userService->register('alice');
        $originalToken = $alice->token;

        // Simulate closing and reopening the app by re-resolving the token
        // from scratch (as AuthMiddleware would do on the next request).
        $resolvedUser = $this->userService->getUserByToken($originalToken);

        $this->assertSame($alice->id,       $resolvedUser->id);
        $this->assertSame($alice->username, $resolvedUser->username);
    }

    // ------------------------------------------------------------------
    // Scenario 2 — Late joiner sees full message history
    //
    // WhatsApp analogy: you're added to a group chat that's been active
    // for a week. You can scroll up and read the entire conversation.
    // ------------------------------------------------------------------

    public function test_late_joiner_can_read_full_message_history(): void
    {
        $alice = $this->userService->register('alice');
        $bob   = $this->userService->register('bob');
        $carol = $this->userService->register('carol');  // joins late

        $groupId = $this->groupService->createGroup('planning', $alice->id)->id;
        $this->groupService->joinGroup($groupId, $bob->id);

        // Alice and Bob exchange messages before Carol joins.
        $this->messageService->postMessage($groupId, $alice->id, 'Hey Bob, you there?');
        $this->messageService->postMessage($groupId, $bob->id,   'Yep, ready!');
        $this->messageService->postMessage($groupId, $alice->id, 'Great, let\'s start.');

        // Carol joins after the conversation has already started.
        $this->groupService->joinGroup($groupId, $carol->id);

        // Carol reads the group — she must see ALL messages, including pre-join ones.
        $messages = $this->messageService->getMessages($groupId);

        $this->assertCount(3, $messages, 'Late joiner must see the full history.');
        $this->assertSame('Hey Bob, you there?', $messages[0]->content);
        $this->assertSame('Yep, ready!',         $messages[1]->content);
        $this->assertSame("Great, let's start.", $messages[2]->content);
    }

    // ------------------------------------------------------------------
    // Scenario 3 — Non-member can list messages (groups are public/read)
    //              but cannot post
    //
    // WhatsApp analogy: public broadcast channels — anyone can read,
    // only members can reply.
    // ------------------------------------------------------------------

    public function test_non_member_can_read_but_not_post(): void
    {
        $alice   = $this->userService->register('alice');
        $lurker  = $this->userService->register('lurker');

        $groupId = $this->groupService->createGroup('announcements', $alice->id)->id;
        $this->messageService->postMessage($groupId, $alice->id, 'Important update!');

        // Lurker has NOT joined — but reading is permitted (groups are public).
        $messages = $this->messageService->getMessages($groupId);
        $this->assertCount(1, $messages);
        $this->assertSame('Important update!', $messages[0]->content);

        // Posting, however, is not allowed without membership.
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('must join this group');

        $this->messageService->postMessage($groupId, $lurker->id, 'Sneaky reply');
    }

    // ------------------------------------------------------------------
    // Scenario 4 — Unicode, emoji, and multi-byte characters
    //
    // WhatsApp analogy: international users, reactions, sticker captions.
    // If encoding is broken these come back as garbled characters or
    // are silently truncated.
    // ------------------------------------------------------------------

    public function test_messages_with_emoji_and_unicode_survive_round_trip(): void
    {
        $alice   = $this->userService->register('alice');
        $groupId = $this->groupService->createGroup('intl', $alice->id)->id;

        $cases = [
            '👋 Hello world! 🌍',
            'こんにちは世界',                       // Japanese
            'مرحبا بالعالم',                        // Arabic
            'Héllo wörld — with diacritics ñ ü',
            '🔥💯🚀 triple emoji burst',
        ];

        foreach ($cases as $text) {
            $this->messageService->postMessage($groupId, $alice->id, $text);
        }

        $messages = $this->messageService->getMessages($groupId);

        $this->assertCount(count($cases), $messages);

        foreach ($cases as $i => $expected) {
            $this->assertSame(
                $expected,
                $messages[$i]->content,
                "Unicode message #{$i} must survive the DB round-trip unchanged."
            );
        }
    }

    // ------------------------------------------------------------------
    // Scenario 5 — Username appears on every message (no second request)
    //
    // WhatsApp analogy: in a group chat each message shows the sender's name.
    // The client must not make a separate /users/{id} request per message.
    // ------------------------------------------------------------------

    public function test_every_message_includes_the_sender_username(): void
    {
        $alice = $this->userService->register('alice');
        $bob   = $this->userService->register('bob');

        $groupId = $this->groupService->createGroup('chat', $alice->id)->id;
        $this->groupService->joinGroup($groupId, $bob->id);

        $this->messageService->postMessage($groupId, $alice->id, 'Hi Bob!');
        $this->messageService->postMessage($groupId, $bob->id,   'Hi Alice!');

        $messages = $this->messageService->getMessages($groupId);

        $this->assertSame('alice', $messages[0]->username);
        $this->assertSame('bob',   $messages[1]->username);
    }

    // ------------------------------------------------------------------
    // Scenario 6 — User registers, group created and joined, full flow
    //
    // WhatsApp analogy: fresh install → create account → create group
    // → invite friend → start chatting.
    // ------------------------------------------------------------------

    public function test_full_onboarding_and_conversation_flow(): void
    {
        // Step 1: users sign up.
        $alice = $this->userService->register('alice');
        $bob   = $this->userService->register('bob');

        $this->assertNotEmpty($alice->token);
        $this->assertNotEmpty($bob->token);
        $this->assertNotSame($alice->token, $bob->token);

        // Step 2: alice creates a group (she is automatically a member).
        $group = $this->groupService->createGroup('team-chat', $alice->id);
        $this->assertSame('team-chat', $group->name);

        // Step 3: alice sends the first message.
        $m1 = $this->messageService->postMessage($group->id, $alice->id, 'Hey, the group is ready!');
        $this->assertSame('alice', $m1->username);

        // Step 4: bob joins the group.
        $this->groupService->joinGroup($group->id, $bob->id);

        // Step 5: bob replies.
        $m2 = $this->messageService->postMessage($group->id, $bob->id, 'Thanks for inviting me!');
        $this->assertSame('bob', $m2->username);

        // Step 6: alice reads the conversation — must see both messages in order.
        $messages = $this->messageService->getMessages($group->id);
        $this->assertCount(2, $messages);
        $this->assertSame('Hey, the group is ready!', $messages[0]->content);
        $this->assertSame('Thanks for inviting me!',  $messages[1]->content);
        $this->assertSame('alice', $messages[0]->username);
        $this->assertSame('bob',   $messages[1]->username);

        // Step 7: verify the group shows up in the public listing.
        $groups = $this->groupService->listGroups();
        $names  = array_map(fn($g) => $g->name, $groups);
        $this->assertContains('team-chat', $names);
    }

    // ------------------------------------------------------------------
    // Scenario 7 — Multiple independent groups, no cross-contamination
    //
    // WhatsApp analogy: you're in "Family", "Work", and "Friends" groups.
    // A message in "Work" must not appear in "Family".
    // ------------------------------------------------------------------

    public function test_messages_do_not_leak_between_groups(): void
    {
        $alice    = $this->userService->register('alice');
        $familyId = $this->groupService->createGroup('family',  $alice->id)->id;
        $workId   = $this->groupService->createGroup('work',    $alice->id)->id;

        $this->messageService->postMessage($familyId, $alice->id, 'Family dinner Sunday?');
        $this->messageService->postMessage($workId,   $alice->id, 'Q1 report is due.');

        $family = $this->messageService->getMessages($familyId);
        $work   = $this->messageService->getMessages($workId);

        $this->assertCount(1, $family);
        $this->assertCount(1, $work);
        $this->assertSame('Family dinner Sunday?', $family[0]->content);
        $this->assertSame('Q1 report is due.',     $work[0]->content);
    }

    // ------------------------------------------------------------------
    // Scenario 8 — Extremely long username and message boundary checks
    // ------------------------------------------------------------------

    public function test_username_at_exact_50_char_limit_is_accepted(): void
    {
        $user = $this->userService->register(str_repeat('a', 50));
        $this->assertSame(50, strlen($user->username));
    }

    public function test_message_at_exact_2000_char_limit_is_accepted(): void
    {
        $alice   = $this->userService->register('alice');
        $groupId = $this->groupService->createGroup('limits', $alice->id)->id;

        $content = str_repeat('x', 2000);
        $message = $this->messageService->postMessage($groupId, $alice->id, $content);

        $this->assertSame(2000, strlen($message->content));
    }

    public function test_message_one_char_over_limit_is_rejected(): void
    {
        $alice   = $this->userService->register('alice');
        $groupId = $this->groupService->createGroup('limits', $alice->id)->id;

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('cannot exceed 2000 characters');

        $this->messageService->postMessage($groupId, $alice->id, str_repeat('x', 2001));
    }
}
