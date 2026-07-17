<?php

declare(strict_types=1);

namespace Tests\Services;

use App\Repositories\UserRepository;
use App\Services\UserService;
use RuntimeException;
use Tests\DatabaseTestCase;

/**
 * Tests for UserService.
 *
 * Each test method is completely independent — setUp() gives every test
 * a fresh in-memory database, so there is no shared state between tests.
 */
class UserServiceTest extends DatabaseTestCase
{
    private UserService $service;

    protected function setUp(): void
    {
        parent::setUp();  // creates the in-memory DB and runs migrations

        // Build the service under test using the in-memory connection.
        $this->service = new UserService(
            new UserRepository($this->connection)
        );
    }

    // ------------------------------------------------------------------
    // Registration — happy path
    // ------------------------------------------------------------------

    public function test_register_creates_user_with_correct_username(): void
    {
        $user = $this->service->register('alice');

        $this->assertSame('alice', $user->username);
    }

    public function test_register_returns_a_non_empty_token(): void
    {
        $user = $this->service->register('alice');

        // Token should be a 64-char hex string (32 bytes → hex).
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $user->token);
    }

    public function test_register_assigns_an_auto_increment_id(): void
    {
        $user = $this->service->register('alice');

        $this->assertGreaterThan(0, $user->id);
    }

    public function test_two_users_receive_different_tokens(): void
    {
        $alice = $this->service->register('alice');
        $bob   = $this->service->register('bob');

        $this->assertNotSame($alice->token, $bob->token);
    }

    // ------------------------------------------------------------------
    // Registration — validation errors
    // ------------------------------------------------------------------

    public function test_register_throws_on_empty_username(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Username cannot be empty.');

        $this->service->register('   ');  // whitespace-only should also be rejected
    }

    public function test_register_throws_on_username_exceeding_50_chars(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Username cannot exceed 50 characters.');

        $this->service->register(str_repeat('a', 51));
    }

    public function test_register_throws_on_duplicate_username(): void
    {
        $this->service->register('alice');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('already taken');

        $this->service->register('alice');
    }

    // ------------------------------------------------------------------
    // Token resolution
    // ------------------------------------------------------------------

    public function test_get_user_by_token_returns_correct_user(): void
    {
        $registered = $this->service->register('alice');
        $resolved   = $this->service->getUserByToken($registered->token);

        $this->assertSame($registered->id, $resolved->id);
        $this->assertSame('alice', $resolved->username);
    }

    public function test_get_user_by_token_throws_on_invalid_token(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid or missing authentication token.');

        $this->service->getUserByToken('not-a-real-token');
    }
}
