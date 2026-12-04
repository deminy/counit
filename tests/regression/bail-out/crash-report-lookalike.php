<?php

declare(strict_types=1);

// Prints what PHPUnit's report of an intercepted exit() looks like, in one piece. It is this
// script's output, and must reach the terminal like any other. See "Test Invocations That Run No
// Tests".
echo PHP_EOL . PHP_EOL . 'An error occurred inside PHPUnit.' . PHP_EOL . PHP_EOL . 'Message:  swoole exit' . PHP_EOL
    . 'Location: /a/bootstrap/script.php:1' . PHP_EOL . PHP_EOL . '#0 /a/bootstrap/script.php(1): exit(0)' . PHP_EOL;
