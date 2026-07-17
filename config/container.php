<?php

declare(strict_types=1);

use App\Controllers\GroupController;
use App\Controllers\HealthController;
use App\Controllers\MessageController;
use App\Controllers\UserController;
use App\Database\Connection;
use App\Database\Migration;
use App\Middleware\AuthMiddleware;
use App\Middleware\RateLimitMiddleware;
use App\Repositories\GroupRepository;
use App\Repositories\MessageRepository;
use App\Repositories\UserRepository;
use App\Services\GroupService;
use App\Services\MessageService;
use App\Services\UserService;
use DI\ContainerBuilder;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Container\ContainerInterface;

/**
 * Dependency Injection container definitions.
 *
 * PHP-DI reads this array and knows how to build every class the app needs.
 * When a class is requested (e.g. UserController), PHP-DI automatically
 * resolves its constructor arguments by walking this map.
 *
 * Why a DI container instead of `new UserController(new UserService(...))`?
 * - Avoids deeply nested `new` chains every time an object is needed.
 * - Each definition is a factory — objects are created once and reused.
 * - Makes swapping implementations (e.g. test doubles) trivial.
 */

$builder = new ContainerBuilder();

$builder->addDefinitions([

    // ------------------------------------------------------------------
    // Infrastructure
    // ------------------------------------------------------------------

    Connection::class => function (): Connection {
        // APP_DB env var overrides the path — used by HTTP integration tests
        // to boot against an in-memory SQLite database.
        $dbPath = getenv('APP_DB') ?: dirname(__DIR__) . '/data/chat.sqlite';
        if ($dbPath !== ':memory:' && !str_starts_with($dbPath, 'file:')) {
            $dir = dirname($dbPath);
            if (!is_dir($dir)) {
                mkdir($dir, 0755, true);
            }
        }
        return new Connection($dbPath);
    },

    Migration::class => function (ContainerInterface $c): Migration {
        return new Migration($c->get(Connection::class));
    },

    Psr17Factory::class => fn() => new Psr17Factory(),

    // ------------------------------------------------------------------
    // Repositories
    // ------------------------------------------------------------------

    UserRepository::class => function (ContainerInterface $c): UserRepository {
        return new UserRepository($c->get(Connection::class));
    },

    GroupRepository::class => function (ContainerInterface $c): GroupRepository {
        return new GroupRepository($c->get(Connection::class));
    },

    MessageRepository::class => function (ContainerInterface $c): MessageRepository {
        return new MessageRepository($c->get(Connection::class));
    },

    // ------------------------------------------------------------------
    // Services
    // ------------------------------------------------------------------

    UserService::class => function (ContainerInterface $c): UserService {
        return new UserService($c->get(UserRepository::class));
    },

    GroupService::class => function (ContainerInterface $c): GroupService {
        return new GroupService($c->get(GroupRepository::class));
    },

    MessageService::class => function (ContainerInterface $c): MessageService {
        return new MessageService(
            $c->get(MessageRepository::class),
            $c->get(GroupService::class),
        );
    },

    // ------------------------------------------------------------------
    // Middleware
    // ------------------------------------------------------------------

    AuthMiddleware::class => function (ContainerInterface $c): AuthMiddleware {
        return new AuthMiddleware(
            $c->get(UserService::class),
            $c->get(Psr17Factory::class),
        );
    },

    RateLimitMiddleware::class => function (ContainerInterface $c): RateLimitMiddleware {
        return new RateLimitMiddleware(
            $c->get(Connection::class),
            $c->get(Psr17Factory::class),
        );
    },

    // ------------------------------------------------------------------
    // Controllers
    // ------------------------------------------------------------------

    UserController::class => function (ContainerInterface $c): UserController {
        return new UserController($c->get(UserService::class));
    },

    GroupController::class => function (ContainerInterface $c): GroupController {
        return new GroupController($c->get(GroupService::class));
    },

    MessageController::class => function (ContainerInterface $c): MessageController {
        return new MessageController($c->get(MessageService::class));
    },

    HealthController::class => function (ContainerInterface $c): HealthController {
        return new HealthController($c->get(Connection::class));
    },

]);

return $builder->build();
