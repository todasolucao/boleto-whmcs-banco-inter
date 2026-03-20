<?php

require '../../../init.php';

require_once __DIR__ . '/lib/bootstrap.php';

header('Content-Type: application/json; charset=UTF-8');

if (empty($_SESSION['adminid'])) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Acesso negado.']);
    exit;
}

if (function_exists('check_token')) {
    check_token('WHMCS.admin.default');
}

$action = trim((string) ($_POST['action'] ?? ''));

try {
    $gateway = bancointerboleto_get_gateway_config();

    if ($action === 'sync_invoice') {
        $invoiceId = (int) ($_POST['invoice_id'] ?? 0);
        if ($invoiceId < 1) {
            throw new \Exception('Informe um numero de fatura valido.');
        }

        $record = bancointerboleto_get_boleto_record($invoiceId);
        if (!$record) {
            throw new \Exception('Nenhum boleto local foi encontrado para a fatura informada.');
        }

        $updated = bancointerboleto_sync_boleto_record($record, $gateway);
        $invoice = bancointerboleto_get_invoice_context($invoiceId);

        echo json_encode([
            'success' => true,
            'message' => 'Sincronizacao executada com sucesso para a fatura #' . $invoiceId . '.',
            'boleto_status' => (string) ($updated['status'] ?? ''),
            'invoice_status' => (string) ($invoice['invoice_status'] ?? ''),
            'last_sync_at' => (string) ($updated['last_sync_at'] ?? ''),
        ]);
        exit;
    }

    if ($action === 'migrate_legacy_boletos') {
        $limit = (int) ($_POST['limit'] ?? 25);
        $limit = max(1, min(50, $limit));

        $result = bancointerboleto_migrate_legacy_boletos($gateway, $limit);
        $stats = bancointerboleto_get_legacy_migration_stats();

        echo json_encode([
            'success' => true,
            'message' => 'Lote de migracao concluido. ' . (int) $result['migrated'] . ' boleto(s) legado(s) migrado(s) nesta execucao.',
            'processed' => (int) $result['processed'],
            'migrated' => (int) $result['migrated'],
            'errors' => $result['errors'],
            'pending_migration' => (int) $stats['pending_migration'],
            'legacy_total' => (int) $stats['legacy_total'],
            'migrated_total' => (int) $stats['migrated_total'],
            'has_more' => (int) $stats['pending_migration'] > 0,
        ]);
        exit;
    }

    if ($action === 'configure_webhook') {
        $configured = bancointerboleto_configure_registered_webhook($gateway);
        $remote = bancointerboleto_get_registered_webhook($gateway);
        $remoteUrl = trim((string) ($remote['webhookUrl'] ?? $remote['url'] ?? ''));

        echo json_encode([
            'success' => true,
            'message' => 'Webhook configurado com sucesso no Banco Inter.',
            'webhook_url' => (string) $configured['configured_url'],
            'remote_webhook_url' => $remoteUrl,
            'matches' => $remoteUrl !== '' ? hash_equals($configured['configured_url'], $remoteUrl) : false,
        ]);
        exit;
    }

    if ($action === 'get_webhook_status') {
        $remote = bancointerboleto_get_registered_webhook($gateway);
        $localUrl = bancointerboleto_get_webhook_url($gateway);
        $remoteUrl = trim((string) ($remote['webhookUrl'] ?? $remote['url'] ?? ''));

        echo json_encode([
            'success' => true,
            'message' => $remoteUrl !== '' ? 'Webhook consultado com sucesso.' : 'Nenhum webhook esta cadastrado no Banco Inter.',
            'webhook_url' => $localUrl,
            'remote_webhook_url' => $remoteUrl,
            'matches' => ($localUrl !== '' && $remoteUrl !== '') ? hash_equals($localUrl, $remoteUrl) : false,
        ]);
        exit;
    }

    if ($action === 'delete_webhook') {
        bancointerboleto_delete_registered_webhook($gateway);
        echo json_encode([
            'success' => true,
            'message' => 'Webhook removido do Banco Inter com sucesso.',
            'remote_webhook_url' => '',
        ]);
        exit;
    }

    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Acao invalida.']);
} catch (\Exception $exception) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => $exception->getMessage(),
    ]);
}
