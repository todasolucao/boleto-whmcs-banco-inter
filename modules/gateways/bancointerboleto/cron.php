<?php

require '../../../init.php';

require_once __DIR__ . '/lib/bootstrap.php';

$gateway = bancointerboleto_get_gateway_config();

if (PHP_SAPI !== 'cli') {
    $providedToken = trim((string) ($_GET['token'] ?? $_SERVER['HTTP_X_CRON_TOKEN'] ?? ''));
    if ($gateway['webhook_token'] !== '' && !hash_equals($gateway['webhook_token'], $providedToken)) {
        http_response_code(403);
        exit('Invalid cron token');
    }
}

$limit = (int) ($_GET['limit'] ?? ($_SERVER['argv'][1] ?? 30));
if ($limit < 1) {
    $limit = 30;
}
if ($limit > 200) {
    $limit = 200;
}

try {
    $result = bancointerboleto_run_reconciliation($gateway, $limit);
    bancointerboleto_module_call('dedicated_cron_run', ['limit' => $limit], $result);

    if (PHP_SAPI === 'cli') {
        echo 'processed=' . (int) $result['processed'] . PHP_EOL;
        echo 'errors=' . count($result['errors']) . PHP_EOL;
        foreach ($result['errors'] as $error) {
            echo 'invoice=' . (int) ($error['invoice_id'] ?? 0) . ' error=' . (string) ($error['error'] ?? 'Unknown') . PHP_EOL;
        }
        exit(0);
    }

    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode($result);
} catch (\Exception $exception) {
    bancointerboleto_module_call('dedicated_cron_error', ['limit' => $limit], ['error' => $exception->getMessage()]);

    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, $exception->getMessage() . PHP_EOL);
        exit(1);
    }

    http_response_code(500);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode([
        'processed' => 0,
        'errors' => [
            ['error' => $exception->getMessage()],
        ],
    ]);
}
