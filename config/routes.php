<?php

declare(strict_types=1);

use App\Controllers\GroupController;
use App\Controllers\HealthController;
use App\Controllers\MessageController;
use App\Controllers\UserController;
use App\Database\Migration;
use App\Middleware\AuthMiddleware;
use App\Middleware\RateLimitMiddleware;
use Slim\App;
use Slim\Routing\RouteCollectorProxy;

/**
 * Registers all application routes on the Slim app.
 *
 * Route design:
 *
 *   POST   /users                       Register a new user (public)
 *   GET    /groups                      List all groups    (public)
 *   POST   /groups                      Create a group     (auth required)
 *   POST   /groups/{id}/join            Join a group       (auth required)
 *   GET    /groups/{id}/messages        Read messages      (auth required)
 *   POST   /groups/{id}/messages        Post a message     (auth required)
 *
 * "Auth required" means the request must include an X-Auth-Token header.
 * The AuthMiddleware is attached to a Route Group so it only runs on those
 * routes — the public ones never trigger a token check.
 *
 * @param App $app The Slim application instance.
 */
return function (App $app): void {

    // Run the DB migration on every boot (idempotent — safe to call repeatedly).
    $app->getContainer()->get(Migration::class)->run();

    // Public routes
    $app->post('/users', [UserController::class, 'register']);
    $app->get('/groups', [GroupController::class, 'index']);
    $app->get('/health', [HealthController::class, 'check']);

    // Protected routes — X-Auth-Token required.
    // Middleware is registered LIFO: AuthMiddleware runs first (validates token,
    // attaches User), then RateLimitMiddleware (needs $user already set).
    $app->group('', function (RouteCollectorProxy $group): void {

        $group->post('/groups', [GroupController::class, 'store']);
        $group->post('/groups/{id}/join', [GroupController::class, 'join']);

        $group->get('/groups/{id}/messages', [MessageController::class, 'index']);
        $group->post('/groups/{id}/messages', [MessageController::class, 'store']);

    })->addMiddleware($app->getContainer()->get(RateLimitMiddleware::class))
      ->addMiddleware($app->getContainer()->get(AuthMiddleware::class));

};
