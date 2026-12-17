<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

// wpm prefers `composer` from PATH; make sure tests never reach a real Composer installation.
$fixturesBin = __DIR__ . '/Fixtures/bin';
$path = $fixturesBin . PATH_SEPARATOR . (getenv('PATH') ?: '');
putenv('PATH=' . $path);
$_ENV['PATH'] = $path;
$_SERVER['PATH'] = $path;
