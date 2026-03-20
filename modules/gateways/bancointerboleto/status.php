<?php

require '../../../init.php';

$whmcs->load_function('gateway');
$whmcs->load_function('client');

require_once __DIR__ . '/lib/bootstrap.php';

header('Content-Type: application/json; charset=UTF-8');

$invoiceId = isset($_GET['invoiceid']) ? (int) $_GET['invoiceid'] : 0;
$token = isset($_GET['token']) ? trim((string) $_GET['token']) : '';

if ($invoiceId < 1) {
    http_response_code(400);
    echo json_encode(['error' => 'Fatura invalida.']);
    exit;
}

try {
    $record = bancointerboleto_get_boleto_record($invoiceId);
    $invoice = bancointerboleto_get_invoice_context($invoiceId);

    $allowed = false;
    if (!empty($_SESSION['adminid'])) {
        $allowed = true;
    }

    if (!$allowed && !empty($_SESSION['uid']) && (int) $_SESSION['uid'] === (int) $invoice['userid']) {
        $allowed = true;
    }

    if (!$allowed && $record && $token !== '' && !empty($record['pdf_download_token'])) {
        $allowed = hash_equals((string) $record['pdf_download_token'], $token);
    }

    if (!$allowed) {
        http_response_code(403);
        echo json_encode(['error' => 'Acesso negado.']);
        exit;
    }

    if ($record && strtolower((string) $invoice['invoice_status']) !== 'paid') {
        try {
            $gateway = bancointerboleto_get_gateway_config();
            if ($gateway['active']) {
                $lastSyncAt = empty($record['last_sync_at']) ? 0 : strtotime((string) $record['last_sync_at']);
                if (!$lastSyncAt || $lastSyncAt <= (time() - 60)) {
                    $record = bancointerboleto_sync_boleto_record($record, $gateway);
                    $invoice = bancointerboleto_get_invoice_context($invoiceId);
                }
            }
        } catch (\Exception $exception) {
            bancointerboleto_module_call('status_poll_warning', ['invoiceid' => $invoiceId], ['error' => $exception->getMessage()]);
        }
    }

    echo json_encode([
        'invoice_id' => $invoiceId,
        'invoice_status' => (string) $invoice['invoice_status'],
        'boleto_status' => $record ? (string) ($record['status'] ?? '') : '',
        'paid_at' => $record ? (string) ($record['paid_at'] ?? '') : '',
    ]);
} catch (\Exception $exception) {
    http_response_code(500);
    echo json_encode(['error' => $exception->getMessage()]);
}
