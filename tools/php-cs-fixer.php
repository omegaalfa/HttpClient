<?php

declare(strict_types=1);

// PHP CS Fixer 3.56 only declares compatibility through PHP 8.3. Keep its
// environment check on supported runtimes, and opt out only on newer PHP.
if (PHP_VERSION_ID > 80399) {
    putenv('PHP_CS_FIXER_IGNORE_ENV=1');
}

require dirname(__DIR__) . '/vendor/friendsofphp/php-cs-fixer/php-cs-fixer';
