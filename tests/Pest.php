<?php

declare(strict_types=1);

ini_set('display_errors', '0');

if (!defined('DS')) {
    define('DS', DIRECTORY_SEPARATOR);
}

if (!defined('PEST_TESTING')) {
    define('PEST_TESTING', true);
}

if (getenv('TEST_COMPILED') === 'true' || getenv('TEST_COMPILED') === '1') {
    require_once __DIR__ . '/../indieinabox.php'; // NOSONAR
} else {
    require_once __DIR__ . '/../bootstrap/app.php'; // NOSONAR
}

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind a different classes or traits.
|
*/


/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

uses()->beforeEach(function () {
    if (class_exists(\Indieinabox\Core\Database::class)) {
        \Indieinabox\Core\Database::disconnect();
    }
    if (class_exists(\Indieinabox\Core\Container::class)) {
        \Indieinabox\Core\Container::getInstance()->flush();
    }
})->afterEach(function () {
    if (class_exists(\Indieinabox\Core\Database::class)) {
        \Indieinabox\Core\Database::disconnect();
    }
    if (class_exists(\Indieinabox\Core\Container::class)) {
        \Indieinabox\Core\Container::getInstance()->flush();
    }
})->in('Unit', 'Integration', 'Functional');



