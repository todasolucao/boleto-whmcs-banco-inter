<?php

require '../../../init.php';

$whmcs->load_function('gateway');
$whmcs->load_function('invoice');

require_once __DIR__ . '/../bancointerboleto/lib/bootstrap.php';

$gatewayRaw = getGatewayVariables(BANCOINTERBOLETO_MODULE);
if (empty($gatewayRaw['type'])) {
    exit('Module Not Activated');
}

$gateway = bancointerboleto_get_gateway_config();
$providedToken = trim((string) ($_GET['token'] ?? $_SERVER['HTTP_X_WEBHOOK_TOKEN'] ?? ''));

if ($gateway['webhook_token'] !== '' && !hash_equals($gateway['webhook_token'], $providedToken)) {
    http_response_code(403);
    exit('Invalid webhook token');
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $challenge = $_GET['challenge'] ?? $_GET['hub_challenge'] ?? $_GET['hub.challenge'] ?? '';
    header('Content-Type: text/plain; charset=UTF-8');
    echo $challenge !== '' ? $challenge : 'Banco Inter webhook ready';
    exit;
}

$rawPayload = file_get_contents('php://input');
$payload = json_decode($rawPayload, true);

bancointerboleto_module_call('webhook_received', ['query' => $_GET], $payload ?: ['raw' => $rawPayload]);

if (!is_array($payload)) {
    http_response_code(400);
    exit('Invalid payload');
}

$identifiers = bancointerboleto_extract_webhook_identifiers($payload);
$processed = 0;
$errors = [];

foreach ($identifiers as $identifier) {
    try {
        $record = bancointerboleto_find_boleto_by_identifiers($identifier);

        if (!$record && !empty($identifier['seu_numero']) && ctype_digit((string) $identifier['seu_numero'])) {
            $record = bancointerboleto_get_boleto_record((int) $identifier['seu_numero']);
        }

        if (!$record) {
            $errors[] = 'Nenhum boleto local encontrado para o evento recebido.';
            continue;
        }

        bancointerboleto_save_boleto_record($record['invoice_id'], [
            'last_webhook_payload' => json_encode($identifier['raw']),
        ]);

        bancointerboleto_sync_boleto_record($record, $gateway);
        $processed++;
    } catch (\Exception $exception) {
        $errors[] = $exception->getMessage();
    }
}

http_response_code($errors ? 202 : 200);
header('Content-Type: application/json; charset=UTF-8');
echo json_encode([
    'processed' => $processed,
    'errors' => $errors,
]);
