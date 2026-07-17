<?php

declare(strict_types=1);

/**
 * PHPUnit bootstrap.
 * Loaded before any test class runs (configured in phpunit.xml).
 * All it needs to do is register Composer's autoloader so test classes
 * and source classes are both resolvable without any extra require statements.
 */
require_once dirname(__DIR__) . '/vendor/autoload.php';
