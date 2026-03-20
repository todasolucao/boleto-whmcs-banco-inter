<?php

require '../../../init.php';
require_once __DIR__ . '/lib/bootstrap.php';

use WHMCS\Database\Capsule;

header('Content-Type: application/json; charset=UTF-8');

try {
    $gateway = bancointerboleto_get_gateway_config();
    $token = trim((string) ($_GET['token'] ?? ''));
    if ($token === '' || $token !== (string) ($gateway['webhook_token'] ?? '')) {
        http_response_code(403);
        echo json_encode([
            'error' => 'forbidden',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        exit;
    }

    if (($_GET['mode'] ?? '') === 'email') {
        $rows = Capsule::table('tblmodulelog')
            ->where('module', BANCOINTERBOLETO_MODULE)
            ->whereIn('action', [
                'email_attachment_added',
                'email_attachment_warning',
                'email_presend_error',
                'email_prelog_attachments',
            ])
            ->orderBy('id', 'desc')
            ->limit(20)
            ->get();

        $logs = [];
        foreach ($rows as $row) {
            $logs[] = [
                'id' => (int) $row->id,
                'action' => (string) $row->action,
                'date' => (string) $row->date,
                'request' => (string) $row->request,
                'response' => (string) $row->response,
                'processed' => (string) $row->processed,
            ];
        }

        echo json_encode([
            'logs' => $logs,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        exit;
    }

    $raw = bancointerboleto_get_gateway_settings_from_db();
    $attachmentsDir = isset($attachments_dir) ? $attachments_dir : null;
    $storageRoot = bancointerboleto_get_storage_root();
    $storageCerts = bancointerboleto_get_storage_path('certs');
    $legacyCerts = dirname(__DIR__) . '/MMHospedagem_BancoInter/MMHospedagem_Certificado';

    echo json_encode([
        'raw' => [
            'certificatePath' => $raw['certificatePath'] ?? null,
            'privateKeyPath' => $raw['privateKeyPath'] ?? null,
            'legacyFallback' => $raw['legacyFallback'] ?? null,
        ],
        'normalized' => [
            'certificate_path' => $gateway['certificate_path'] ?? null,
            'private_key_path' => $gateway['private_key_path'] ?? null,
            'certificate_exists' => !empty($gateway['certificate_path']) ? is_readable($gateway['certificate_path']) : false,
            'private_key_exists' => !empty($gateway['private_key_path']) ? is_readable($gateway['private_key_path']) : false,
        ],
        'paths' => [
            'attachments_dir' => $attachmentsDir,
            'storage_root' => $storageRoot,
            'storage_certs' => $storageCerts,
            'legacy_certs' => $legacyCerts,
        ],
        'lists' => [
            'storage_certs' => is_dir($storageCerts) ? array_values(array_diff(scandir($storageCerts), ['.', '..'])) : [],
            'legacy_certs' => is_dir($legacyCerts) ? array_values(array_diff(scandir($legacyCerts), ['.', '..'])) : [],
        ],
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'error' => $e->getMessage(),
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
}
