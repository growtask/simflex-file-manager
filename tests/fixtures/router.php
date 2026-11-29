<?php

declare(strict_types=1);

use Simflex\FileManager\Manager;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

(new Manager((string)getenv('SIMFLEX_FM_TEST_ROOT'), fn() => true, fn() => true))->handleRequest();
