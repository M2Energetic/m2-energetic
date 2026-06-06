<?php

declare(strict_types=1);

$autoloadFilePath = 'vendor/autoload.php';

if (file_exists('../../../vendor/autoload.php')) {
    $autoloadFilePath = '../../../vendor/autoload.php';
}

require_once($autoloadFilePath);
