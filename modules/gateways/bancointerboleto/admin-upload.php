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

$kind = trim((string) ($_POST['kind'] ?? ''));
if (!in_array($kind, ['certificate', 'private_key'], true)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Tipo de upload invalido.']);
    exit;
}

if (empty($_FILES['upload'])) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Nenhum arquivo foi enviado.']);
    exit;
}

try {
    $gateway = bancointerboleto_get_gateway_config();
    $newPath = bancointerboleto_store_uploaded_file($_FILES['upload'], $kind === 'certificate' ? 'certificate' : 'private-key');

    if ($kind === 'certificate') {
        if (!empty($gateway['certificate_path']) && $gateway['certificate_path'] !== $newPath) {
            bancointerboleto_delete_managed_file($gateway['certificate_path']);
        }
        bancointerboleto_upsert_gateway_setting('certificatePath', $newPath);
    } else {
        if (!empty($gateway['private_key_path']) && $gateway['private_key_path'] !== $newPath) {
            bancointerboleto_delete_managed_file($gateway['private_key_path']);
        }
        bancointerboleto_upsert_gateway_setting('privateKeyPath', $newPath);
    }

    echo json_encode([
        'success' => true,
        'path' => $newPath,
        'message' => 'Arquivo enviado com sucesso.',
    ]);
} catch (\Exception $exception) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => $exception->getMessage(),
    ]);
}
