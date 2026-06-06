<?php

declare(strict_types=1);

$rootCandidates = [
    dirname(__DIR__, 4),
    dirname(__DIR__, 5),
    getcwd(),
];

$rootCandidates = array_unique(array_filter($rootCandidates));

foreach ($rootCandidates as $rootCandidate) {
    $magentoUnitBootstrapFilePath = $rootCandidate . '/dev/tests/unit/framework/bootstrap.php';
    if (is_file($magentoUnitBootstrapFilePath)) {
        require_once $magentoUnitBootstrapFilePath;

        return;
    }
}

$autoloadFilePaths = [];
foreach ($rootCandidates as $rootCandidate) {
    $autoloadFilePaths[] = $rootCandidate . '/vendor/autoload.php';
}
$autoloadFilePaths[] = 'vendor/autoload.php';
$autoloadFilePaths[] = '../../../vendor/autoload.php';

foreach (array_unique($autoloadFilePaths) as $autoloadFilePath) {
    if (is_file($autoloadFilePath)) {
        require_once $autoloadFilePath;

        return;
    }
}

throw new \RuntimeException('Unable to load Magento unit test bootstrap or Composer autoload.');
