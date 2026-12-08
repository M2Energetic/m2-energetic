<?php

declare(strict_types=1);

$publicDirectory = getenv('MAGENTO_PUB_DIR');
$requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if (!is_string($publicDirectory)
    || '' === $publicDirectory
    || !is_string($requestPath)
) {
    http_response_code(500);
    return true;
}

$publicDirectory = realpath($publicDirectory);
if (false === $publicDirectory) {
    http_response_code(500);
    return true;
}

$filePath = realpath($publicDirectory . DIRECTORY_SEPARATOR . ltrim($requestPath, '/'));
$publicDirectoryPrefix = rtrim($publicDirectory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

if (false !== $filePath
    && 0 === strpos($filePath, $publicDirectoryPrefix)
    && is_file($filePath)
) {
    return false;
}

require $publicDirectory . DIRECTORY_SEPARATOR . 'index.php';
