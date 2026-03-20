<?php

require '../../../init.php';

$whmcs->load_function('gateway');
$whmcs->load_function('client');

require_once __DIR__ . '/lib/bootstrap.php';

$invoiceId = isset($_GET['invoiceid']) ? (int) $_GET['invoiceid'] : 0;
$token = isset($_GET['token']) ? trim((string) $_GET['token']) : '';

if ($invoiceId < 1) {
    http_response_code(400);
    exit('Fatura invalida.');
}

try {
    $record = bancointerboleto_get_boleto_record($invoiceId);
    if (!$record) {
        http_response_code(404);
        exit('Boleto nao encontrado.');
    }

    $invoice = bancointerboleto_get_invoice_context($invoiceId);
    $allowed = false;

    if (!empty($_SESSION['adminid'])) {
        $allowed = true;
    }

    if (!$allowed && !empty($_SESSION['uid']) && (int) $_SESSION['uid'] === (int) $invoice['userid']) {
        $allowed = true;
    }

    if (!$allowed && $token !== '' && !empty($record['pdf_download_token'])) {
        $allowed = hash_equals((string) $record['pdf_download_token'], $token);
    }

    if (!$allowed) {
        http_response_code(403);
        exit('Acesso negado.');
    }

    $gateway = bancointerboleto_get_gateway_config();
    $pdfPath = bancointerboleto_ensure_pdf_for_invoice($invoiceId, $gateway);

    if (!$pdfPath || !is_readable($pdfPath)) {
        http_response_code(404);
        exit('PDF do boleto nao encontrado.');
    }

    header('Content-Type: application/pdf');
    header('Content-Length: ' . filesize($pdfPath));
    header('Content-Disposition: inline; filename="boleto-fatura-' . $invoiceId . '.pdf"');
    readfile($pdfPath);
    exit;
} catch (\Exception $exception) {
    $isLegacyRecord = !empty($record['payment_method']) && (string) $record['payment_method'] === 'mmhospedagem_bancointer_legacy';

    if (!$isLegacyRecord && !empty($record['payload_response'])) {
        $payload = json_decode((string) $record['payload_response'], true);
        if (is_array($payload) && !empty($payload['legacy_source'])) {
            $isLegacyRecord = true;
        }
    }

    if ($isLegacyRecord) {
        $legacyPdfUrl = bancointerboleto_get_legacy_pdf_url($invoiceId);
        if ($legacyPdfUrl !== '') {
            header('Location: ' . $legacyPdfUrl, true, 302);
            exit;
        }
    }

    bancointerboleto_module_call('download_pdf_error', ['invoiceid' => $invoiceId], ['error' => $exception->getMessage()]);
    http_response_code(500);
    exit('Nao foi possivel abrir o PDF do boleto.');
}
