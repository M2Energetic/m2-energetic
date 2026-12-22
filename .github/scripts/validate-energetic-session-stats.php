<?php

declare(strict_types=1);

$magentoRoot = $argv[1] ?? getenv('MAGENTO_ROOT') ?: null;
if (null === $magentoRoot || '' === $magentoRoot) {
    fwrite(STDERR, "Usage: php validate-energetic-session-stats.php <magento-root>\n");
    exit(2);
}

$sessionLogRoot = rtrim($magentoRoot, DIRECTORY_SEPARATOR)
    . DIRECTORY_SEPARATOR . 'var' . DIRECTORY_SEPARATOR . 'energetic';
$sessionDirectories = glob($sessionLogRoot . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR) ?: [];
$validatedSessionCount = 0;

foreach ($sessionDirectories as $sessionDirectory) {
    $sessionId = basename($sessionDirectory);
    if (!preg_match('/^[0-9a-f]{16}$/D', $sessionId)) {
        continue;
    }

    $statsFile = $sessionDirectory . DIRECTORY_SEPARATOR . 'stats.log';
    if (!is_file($statsFile)) {
        fwrite(STDERR, "Missing stats.log for per-session directory {$sessionId}.\n");
        exit(1);
    }

    $contents = file_get_contents($statsFile);
    if (false === $contents || '' === trim($contents)) {
        fwrite(STDERR, "Stats log is empty or unreadable for session {$sessionId}.\n");
        exit(1);
    }

    $records = preg_split('/\R{2,}/', trim($contents)) ?: [];
    $recordCount = 0;
    foreach ($records as $record) {
        if ('' === trim($record)) {
            continue;
        }

        if (!preg_match('/^energetic_session_id: ' . preg_quote($sessionId, '/') . '$/m', $record)
            || !preg_match('/^stats: array \($/m', $record)
        ) {
            fwrite(STDERR, "Malformed stats record in session {$sessionId}.\n");
            exit(1);
        }

        if (!preg_match("/^\\s*'is_scheduler_off' => false,$/m", $record)) {
            fwrite(STDERR, "is_scheduler_off is not false in session {$sessionId}.\n");
            exit(1);
        }
        if (!preg_match("/^\\s*'energetic_count' => [1-9][0-9]*,$/m", $record)) {
            fwrite(STDERR, "energetic_count is not positive in session {$sessionId}.\n");
            exit(1);
        }
        $recordCount++;
    }

    if (0 === $recordCount) {
        fwrite(STDERR, "No stats records were parsed for session {$sessionId}.\n");
        exit(1);
    }

    printf("Validated session %s: %d stats record(s)\n", $sessionId, $recordCount);
    $validatedSessionCount++;
}

if (0 === $validatedSessionCount) {
    fwrite(STDERR, "No per-session Energetic log directories were created under {$sessionLogRoot}.\n");
    exit(1);
}

printf("Validated all %d per-session stats.log file(s).\n", $validatedSessionCount);
