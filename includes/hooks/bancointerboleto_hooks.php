<?php

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

require_once __DIR__ . '/../../modules/gateways/bancointerboleto/lib/bootstrap.php';

bancointerboleto_register_gateway_module();

add_hook('EmailTplMergeFields', 1, function () {
    return bancointerboleto_get_merge_field_descriptions();
});

add_hook('EmailPreSend', 1, function ($vars) {
    $invoiceId = (int) ($vars['relid'] ?? 0);
    $messageName = (string) ($vars['messagename'] ?? '');

    if ($invoiceId < 1 || !bancointerboleto_is_target_email_template($messageName)) {
        return [];
    }

    try {
        return bancointerboleto_prepare_email_payload($invoiceId, !empty($vars['plaintext']), $vars);
    } catch (\Exception $exception) {
        bancointerboleto_module_call('email_presend_error', ['invoice_id' => $invoiceId, 'message' => $messageName], ['error' => $exception->getMessage()]);
        return [];
    }
});

add_hook('EmailPreLog', 1, function ($vars) {
    $attachments = $vars['attachments'] ?? [];
    $filenames = [];

    if (is_array($attachments)) {
        foreach ($attachments as $attachment) {
            if (is_array($attachment) && !empty($attachment['filename'])) {
                $filenames[] = (string) $attachment['filename'];
            } elseif (is_string($attachment) && trim($attachment) !== '') {
                $filenames[] = basename($attachment);
            }
        }
    }

    if (!$filenames) {
        return [];
    }

    $hasBoletoPdf = false;
    foreach ($filenames as $filename) {
        if (preg_match('/^\d+\.pdf$/', $filename)) {
            $hasBoletoPdf = true;
            break;
        }
    }

    if (!$hasBoletoPdf && is_array($attachments)) {
        $invoiceId = 0;
        foreach ($filenames as $filename) {
            if (preg_match('/(\d+)\.pdf$/', $filename, $matches)) {
                $invoiceId = (int) $matches[1];
                if ($invoiceId > 0) {
                    break;
                }
            }
        }

        if ($invoiceId > 0) {
            try {
                $gateway = bancointerboleto_get_gateway_config();
                if (!empty($gateway['active']) && !empty($gateway['attach_invoice_emails'])) {
                    $pdfPath = bancointerboleto_ensure_pdf_for_invoice($invoiceId, $gateway);
                    $attachments[] = bancointerboleto_prepare_email_attachment_file($invoiceId, $pdfPath);
                    $filenames[] = $invoiceId . '.pdf';
                    $hasBoletoPdf = true;

                    bancointerboleto_module_call('email_prelog_attachment_reinjected', [
                        'invoice_id' => $invoiceId,
                    ], [
                        'attachment' => end($attachments),
                    ]);
                }
            } catch (\Exception $exception) {
                bancointerboleto_module_call('email_prelog_attachment_reinject_error', [
                    'invoice_id' => $invoiceId,
                ], [
                    'error' => $exception->getMessage(),
                ]);
            }
        }
    }

    bancointerboleto_module_call('email_prelog_attachments', [
        'to' => $vars['to'] ?? '',
        'subject' => $vars['subject'] ?? '',
    ], [
        'attachments' => $filenames,
        'has_boleto_pdf' => $hasBoletoPdf,
    ]);

    if ($hasBoletoPdf) {
        return [
            'attachments' => $attachments,
        ];
    }

    return [];
});

add_hook('DailyCronJob', 1, function () {
    $gateway = bancointerboleto_get_gateway_config();
    if (!$gateway['active']) {
        return;
    }

    try {
        bancointerboleto_run_reconciliation($gateway, 30);
    } catch (\Exception $exception) {
        bancointerboleto_module_call('cron_skip_invalid_config', [], ['error' => $exception->getMessage()]);
    }
});

add_hook('InvoicePaid', 1, function ($vars) {
    $invoiceId = (int) ($vars['invoiceid'] ?? 0);
    if ($invoiceId < 1 || !bancointerboleto_get_boleto_record($invoiceId)) {
        return;
    }

    bancointerboleto_save_boleto_record($invoiceId, [
        'status' => 'PAGO',
        'paid_at' => bancointerboleto_now(),
        'last_sync_at' => bancointerboleto_now(),
    ]);
});

function bancointerboleto_admin_render_gateway_tools()
{
    $gateway = bancointerboleto_get_gateway_config();
    $recentBoletos = bancointerboleto_get_recent_boletos(20);
    $legacyMigrationStats = bancointerboleto_get_legacy_migration_stats();
    $mergeFields = bancointerboleto_get_merge_field_descriptions();
    $snippet = bancointerboleto_get_suggested_email_markup();
    $webhookUrl = bancointerboleto_get_webhook_url($gateway);
    $cronUrl = bancointerboleto_get_cron_url($gateway);

    ob_start();
    ?>
    <div class="bi-gateway-tools" id="bi-gateway-tools" hidden>
        <div class="bi-gateway-shell">
            <aside class="bi-gateway-shell__sidebar">
                <div class="bi-gateway-shell__brand">
                    <div class="bi-gateway-shell__brandMark">
                        <span class="bi-gateway-shell__brandBank">BANCO</span>
                        <span class="bi-gateway-shell__brandInter">inter</span>
                    </div>
                </div>

                <div class="list-group bi-gateway-shell__menu">
                    <button type="button" class="list-group-item bi-gateway-shell__menuItem is-active" data-bi-pane-target="overview">Informacoes do Modulo</button>
                    <button type="button" class="list-group-item bi-gateway-shell__menuItem" data-bi-pane-target="settings">Configuracoes</button>
                    <button type="button" class="list-group-item bi-gateway-shell__menuItem" data-bi-pane-target="boletos">Extrato de Boletos</button>
                    <button type="button" class="list-group-item bi-gateway-shell__menuItem" data-bi-pane-target="templates">Templates de Mensagem</button>
                    <button type="button" class="list-group-item bi-gateway-shell__menuItem" data-bi-pane-target="logs">Logs</button>
                </div>
            </aside>

            <div class="bi-gateway-shell__content">
                <div class="bi-gateway-shell__breadcrumb">Gerenciar Gateway Banco Inter / <span id="bi-gateway-current-title">Informacoes do Modulo</span></div>

                <section class="bi-gateway-tools__pane is-active" data-bi-pane="overview" data-bi-pane-title="Informacoes do Modulo">
                    <div class="panel panel-default bi-gateway-panel">
                        <div class="panel-heading">Informacoes do modulo</div>
                        <div class="panel-body" style="padding:0;">
                            <table class="table table-bordered table-striped" style="margin-bottom:0;">
                                <tr><td style="width:32%;"><strong>Status do gateway</strong></td><td><?= !empty($gateway['active']) ? '<span class="label label-success">Ativo</span>' : '<span class="label label-warning">Inativo</span>' ?></td></tr>
                                <tr><td><strong>Certificado digital</strong></td><td><?= !empty($gateway['certificate_path']) ? '<span class="label label-success">Configurado</span>' : '<span class="label label-default">Pendente</span>' ?></td></tr>
                                <tr><td><strong>Client key</strong></td><td><?= !empty($gateway['private_key_path']) ? '<span class="label label-success">Configurada</span>' : '<span class="label label-default">Pendente</span>' ?></td></tr>
                                <tr><td><strong>Client ID</strong></td><td><?= !empty($gateway['client_id']) ? htmlspecialchars((string) $gateway['client_id']) : '-' ?></td></tr>
                                <tr><td><strong>Modo</strong></td><td><?= !empty($gateway['sandbox']) ? 'Sandbox' : 'Producao' ?></td></tr>
                                <tr><td><strong>Ultima versao instalada</strong></td><td>1.0.0</td></tr>
                            </table>
                        </div>
                    </div>

                    <div class="panel panel-default bi-gateway-panel">
                        <div class="panel-heading">Webhook</div>
                        <div class="panel-body" style="padding:0;">
                            <table class="table table-bordered table-striped" style="margin-bottom:0;">
                                <tr>
                                    <td style="width:32%;"><strong>URL Conexao</strong></td>
                                    <td>
                                        <input id="bi-gateway-webhook-url" type="text" class="form-control" readonly value="<?= htmlspecialchars($webhookUrl) ?>">
                                    </td>
                                </tr>
                                <tr>
                                    <td><strong>Observacao</strong></td>
                                    <td>Cadastre esta URL no portal do Banco Inter para a baixa automatica funcionar em tempo real.</td>
                                </tr>
                                <tr>
                                    <td><strong>Status remoto</strong></td>
                                    <td><div id="bi-gateway-webhook-status" class="bi-gateway-tools__syncStatus bi-gateway-tools__syncStatus--inline">Aguardando consulta.</div></td>
                                </tr>
                            </table>
                        </div>
                        <div class="bi-gateway-panel__actions">
                            <button type="button" class="btn btn-success btn-block" id="bi-gateway-configure-webhook">Configurar webhook</button>
                            <button type="button" class="btn btn-default btn-block" id="bi-gateway-check-webhook">Consultar webhook</button>
                            <button type="button" class="btn btn-danger btn-block" id="bi-gateway-delete-webhook">Excluir webhook remoto</button>
                            <button type="button" class="btn btn-default btn-block" data-bi-copy="#bi-gateway-webhook-url">Copiar URL do webhook</button>
                        </div>
                    </div>

                    <div class="panel panel-default bi-gateway-panel">
                        <div class="panel-heading">CronJOB</div>
                        <div class="panel-body" style="padding:0;">
                            <table class="table table-bordered table-striped" style="margin-bottom:0;">
                                <tr>
                                    <td style="width:32%;"><strong>URL CronJOB</strong></td>
                                    <td><input id="bi-gateway-cron-url" type="text" class="form-control" readonly value="<?= htmlspecialchars($cronUrl) ?>"></td>
                                </tr>
                                <tr>
                                    <td><strong>Frequencia</strong></td>
                                    <td><input id="bi-gateway-cron-frequency" type="text" class="form-control" readonly value="A cada 15 minutos"></td>
                                </tr>
                                <tr>
                                    <td><strong>Expressao cron</strong></td>
                                    <td><input id="bi-gateway-cron-expression" type="text" class="form-control" readonly value="*/15 * * * *"></td>
                                </tr>
                                <tr>
                                    <td><strong>Comando CronJOB</strong></td>
                                    <td><input id="bi-gateway-cron-command" type="text" class="form-control" readonly value="<?= htmlspecialchars('curl -k "' . $cronUrl . '"') ?>"></td>
                                </tr>
                            </table>
                        </div>
                        <div class="bi-gateway-panel__actions">
                            <button type="button" class="btn btn-default btn-block" data-bi-copy="#bi-gateway-cron-url">Copiar URL do cron</button>
                            <button type="button" class="btn btn-default btn-block" data-bi-copy="#bi-gateway-cron-command">Copiar comando</button>
                        </div>
                        <div class="alert alert-warning bi-gateway-panel__alert">O CronJOB serve como camada de seguranca para atualizar o status dos boletos caso o webhook falhe.</div>
                    </div>

                    <div class="panel panel-default bi-gateway-panel">
                        <div class="panel-heading">Migracao legada</div>
                        <div class="panel-body" style="padding:0;">
                            <table class="table table-bordered table-striped" style="margin-bottom:0;">
                                <tr>
                                    <td style="width:32%;"><strong>Boletos legados</strong></td>
                                    <td><span id="bi-gateway-legacy-total"><?= (int) $legacyMigrationStats['legacy_total'] ?></span></td>
                                </tr>
                                <tr>
                                    <td><strong>Ja migrados</strong></td>
                                    <td><span id="bi-gateway-legacy-migrated"><?= (int) $legacyMigrationStats['migrated_total'] ?></span></td>
                                </tr>
                                <tr>
                                    <td><strong>Pendentes</strong></td>
                                    <td><span id="bi-gateway-legacy-pending"><?= (int) $legacyMigrationStats['pending_migration'] ?></span></td>
                                </tr>
                                <tr>
                                    <td><strong>Observacao</strong></td>
                                    <td>Boletos antigos migrados passam a usar a conciliacao automatica do modulo novo.</td>
                                </tr>
                            </table>
                        </div>
                        <div class="bi-gateway-panel__actions">
                            <button type="button" class="btn btn-primary btn-block" id="bi-gateway-migrate-legacy">Migrar boletos legados agora</button>
                            <div class="bi-gateway-progress" id="bi-gateway-legacy-progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0">
                                <div class="bi-gateway-progress__bar" id="bi-gateway-legacy-progress-bar" style="width:0%;"></div>
                            </div>
                            <div class="bi-gateway-progress__meta" id="bi-gateway-legacy-progress-meta">0%</div>
                            <div id="bi-gateway-legacy-status" class="bi-gateway-tools__syncStatus bi-gateway-tools__syncStatus--inline">Aguardando execucao.</div>
                        </div>
                    </div>
                </section>

                <section class="bi-gateway-tools__pane" data-bi-pane="settings" data-bi-pane-title="Configuracoes">
                    <div class="panel panel-default bi-gateway-panel">
                        <div class="panel-heading">Configuracoes do sistema</div>
                        <div class="panel-body">
                            <div class="bi-gateway-settings-slot" id="bi-gateway-settings-slot"></div>
                            <div class="bi-gateway-tools__stats">
                                <div class="bi-gateway-tools__stat">
                                    <span class="bi-gateway-tools__statLabel">Boletos emitidos</span>
                                    <strong><?= (int) Capsule::table(BANCOINTERBOLETO_TABLE)->count() ?></strong>
                                </div>
                                <div class="bi-gateway-tools__stat">
                                    <span class="bi-gateway-tools__statLabel">Em aberto</span>
                                    <strong><?= (int) Capsule::table(BANCOINTERBOLETO_TABLE)->whereNotIn('status', ['PAGO', 'RECEBIDO', 'LIQUIDADO'])->count() ?></strong>
                                </div>
                                <div class="bi-gateway-tools__stat">
                                    <span class="bi-gateway-tools__statLabel">Conciliados</span>
                                    <strong><?= (int) Capsule::table(BANCOINTERBOLETO_TABLE)->whereIn('status', ['PAGO', 'RECEBIDO', 'LIQUIDADO'])->count() ?></strong>
                                </div>
                            </div>
                            <div class="alert alert-info bi-gateway-panel__alert bi-gateway-panel__alert--soft">Use esta aba para Client ID, Client Secret, certificado, client key, multa e juros mensal. Esta area agora substitui o antigo addon.</div>
                        </div>
                    </div>
                </section>

                <section class="bi-gateway-tools__pane" data-bi-pane="boletos" data-bi-pane-title="Extrato de Boletos">
                    <div class="panel panel-default bi-gateway-panel">
                        <div class="panel-heading">Extrato de boletos</div>
                        <div class="panel-body">
                            <div class="bi-gateway-tableTools">
                                <div class="bi-gateway-tableTools__search">
                                    <label class="bi-gateway-tools__label" for="bi-boletos-search">Buscar no extrato</label>
                                    <input id="bi-boletos-search" type="text" class="form-control" placeholder="Buscar por cliente, fatura, status, nosso numero ou linha digitavel">
                                </div>
                                <div class="bi-gateway-tableTools__meta">
                                    <span id="bi-boletos-count"><?= count($recentBoletos) ?></span> registro(s)
                                </div>
                            </div>
                            <div class="table-responsive">
                                <table class="table table-bordered table-striped bi-gateway-table" id="bi-boletos-table">
                                    <thead><tr><th data-sort="invoice">Fatura</th><th data-sort="client">Cliente</th><th data-sort="status">Status</th><th data-sort="nosso">Nosso numero</th><th data-sort="codigo">Codigo solicitacao</th><th data-sort="linha">Linha digitavel</th><th data-sort="paid">Pago em</th><th data-sort="updated">Atualizado em</th></tr></thead>
                                    <tbody id="bi-boletos-tbody">
                                    <?php foreach ($recentBoletos as $boleto): ?>
                                        <?php $displayClientName = trim((string) ($boleto->company_name ?: $boleto->client_name ?: 'Cliente nao identificado')); ?>
                                        <tr>
                                            <td data-value="<?= (int) $boleto->invoice_id ?>">#<?= (int) $boleto->invoice_id ?></td>
                                            <td data-value="<?= htmlspecialchars(strtolower($displayClientName)) ?>"><?= htmlspecialchars($displayClientName) ?></td>
                                            <td data-value="<?= htmlspecialchars(strtolower((string) $boleto->status)) ?>"><?= htmlspecialchars((string) $boleto->status) ?></td>
                                            <td data-value="<?= htmlspecialchars((string) $boleto->nosso_numero) ?>"><?= htmlspecialchars((string) $boleto->nosso_numero) ?></td>
                                            <td data-value="<?= htmlspecialchars((string) $boleto->codigo_solicitacao) ?>"><?= htmlspecialchars((string) $boleto->codigo_solicitacao) ?></td>
                                            <td style="max-width:340px;word-break:break-word;"><?= htmlspecialchars((string) $boleto->linha_digitavel) ?></td>
                                            <td data-value="<?= htmlspecialchars((string) $boleto->paid_at) ?>"><?= htmlspecialchars((string) $boleto->paid_at) ?></td>
                                            <td data-value="<?= htmlspecialchars((string) $boleto->updated_at) ?>"><?= htmlspecialchars((string) $boleto->updated_at) ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                    <?php if (count($recentBoletos) === 0): ?>
                                        <tr><td colspan="8">Nenhum boleto emitido ainda.</td></tr>
                                    <?php endif; ?>
                                    </tbody>
                                </table>
                            </div>
                            <div id="bi-boletos-empty" class="alert alert-info bi-gateway-panel__alert bi-gateway-panel__alert--soft" style="display:none;">Nenhum boleto encontrado para o filtro atual.</div>
                        </div>
                    </div>
                </section>

                <section class="bi-gateway-tools__pane" data-bi-pane="templates" data-bi-pane-title="Templates de Mensagem">
                    <div class="panel panel-default bi-gateway-panel">
                        <div class="panel-heading">Templates de mensagem</div>
                        <div class="panel-body">
                            <p class="bi-gateway-tools__note">Use estes merge fields nos templates <strong>Invoice Created</strong>, <strong>Invoice Payment Reminder</strong> e avisos de vencimento.</p>
                            <table class="table table-bordered table-striped">
                                <thead><tr><th style="width:34%;">Campo</th><th>Descricao</th></tr></thead>
                                <tbody>
                                <?php foreach ($mergeFields as $field => $description): ?>
                                    <tr>
                                        <td><code>{$<?= htmlspecialchars($field) ?>}</code></td>
                                        <td><?= htmlspecialchars($description) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                            <label class="bi-gateway-tools__label">Snippet sugerido</label>
                            <textarea class="form-control" rows="10" readonly><?= htmlspecialchars($snippet) ?></textarea>
                        </div>
                    </div>
                </section>

                <section class="bi-gateway-tools__pane" data-bi-pane="logs" data-bi-pane-title="Logs">
                    <div class="panel panel-default bi-gateway-panel">
                        <div class="panel-heading">Logs e diagnostico</div>
                        <div class="panel-body">
                            <p class="bi-gateway-tools__note">As chamadas detalhadas da API continuam registradas via <strong>logModuleCall</strong> do WHMCS. Abaixo voce acompanha o consolidado por fatura.</p>
                            <form class="bi-gateway-tools__sync" id="bi-gateway-sync-form">
                                <label class="bi-gateway-tools__label" for="bi-gateway-sync-invoice">Sincronizar fatura agora</label>
                                <div class="bi-gateway-tools__syncRow">
                                    <input id="bi-gateway-sync-invoice" type="text" class="form-control" placeholder="Numero da fatura">
                                    <button type="submit" class="btn btn-primary">Sincronizar com Banco Inter</button>
                                </div>
                                <div class="bi-gateway-tools__syncStatus" id="bi-gateway-sync-status" aria-live="polite"></div>
                            </form>
                            <div class="table-responsive">
                                <table class="table table-bordered table-striped">
                                    <thead><tr><th>Fatura</th><th>Status boleto</th><th>Status WHMCS</th><th>Webhook salvo</th><th>Ultima sincronizacao</th></tr></thead>
                                    <tbody>
                                    <?php foreach ($recentBoletos as $boleto): ?>
                                        <?php
                                        $invoiceStatus = '-';
                                        try {
                                            $invoice = bancointerboleto_get_invoice_context((int) $boleto->invoice_id);
                                            $invoiceStatus = (string) $invoice['invoice_status'];
                                        } catch (\Exception $exception) {
                                            $invoiceStatus = 'Nao encontrada';
                                        }
                                        ?>
                                        <tr>
                                            <td>#<?= (int) $boleto->invoice_id ?></td>
                                            <td><?= htmlspecialchars((string) $boleto->status) ?></td>
                                            <td><?= htmlspecialchars($invoiceStatus) ?></td>
                                            <td><?= !empty($boleto->last_webhook_payload) ? 'Sim' : 'Nao' ?></td>
                                            <td><?= htmlspecialchars((string) $boleto->last_sync_at) ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                    <?php if (count($recentBoletos) === 0): ?>
                                        <tr><td colspan="5">Sem registros ainda.</td></tr>
                                    <?php endif; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </section>
            </div>
        </div>
    </div>
    <?php

    return trim((string) ob_get_clean());
}

add_hook('AdminAreaFooterOutput', 1, function ($vars) {
    if (basename((string) ($_SERVER['PHP_SELF'] ?? '')) !== 'configgateways.php') {
        return '';
    }

    $uploadUrl = '../modules/gateways/bancointerboleto/admin-upload.php';
    $toolsUrl = '../modules/gateways/bancointerboleto/admin-tools.php';
    $toolsHtml = bancointerboleto_admin_render_gateway_tools();

    return <<<HTML
<style>
.bi-inline-upload{margin-top:8px;padding:12px;border:1px dashed #d9dee7;border-radius:6px;background:#f8fafc}
.bi-inline-upload__row{display:flex;gap:10px;align-items:center;flex-wrap:wrap}
.bi-inline-upload__status{font-size:12px;color:#4b5563}
.bi-inline-upload__hint{margin-top:8px;font-size:12px;color:#6b7280}
.bi-gateway-tools{margin-top:18px}
.bi-gateway-shell{display:grid;grid-template-columns:320px minmax(0,1fr);gap:16px;align-items:start}
.bi-gateway-shell__sidebar{display:flex;flex-direction:column;gap:16px}
.bi-gateway-shell__brand{padding:14px 18px;border:1px solid #ddd;background:#fff;border-radius:4px}
.bi-gateway-shell__brandMark{display:flex;align-items:flex-end;gap:8px;line-height:1}
.bi-gateway-shell__brandBank{font-size:14px;letter-spacing:.16em;color:#959595}
.bi-gateway-shell__brandInter{font-size:32px;font-weight:700;color:#ff7a00}
.bi-gateway-shell__menu{margin:0}
.bi-gateway-shell__menuItem{display:block;width:100%;text-align:left;border:1px solid #ddd;background:#fff;color:#4b5563;font-weight:500}
.bi-gateway-shell__menuItem + .bi-gateway-shell__menuItem{margin-top:-1px}
.bi-gateway-shell__menuItem.is-active,.bi-gateway-shell__menuItem:hover,.bi-gateway-shell__menuItem:focus{background:#f7f7f7;color:#1f2937}
.bi-gateway-shell__content{min-width:0}
.bi-gateway-shell__breadcrumb{margin:0 0 14px;padding:12px 16px;border:1px solid #ddd;border-radius:4px;background:#f7f7f7;color:#6b7280;font-size:13px}
.bi-gateway-tools__pane{display:none}
.bi-gateway-tools__pane.is-active{display:block}
.bi-gateway-panel{margin-bottom:16px}
.bi-gateway-panel__actions{padding:14px;border-top:1px solid #eee;background:#fafafa}
.bi-gateway-panel__actions .btn + .btn{margin-top:8px}
.bi-gateway-panel__alert{margin:0;border-radius:0 0 4px 4px;border-left:0;border-right:0;border-bottom:0}
.bi-gateway-panel__alert--soft{margin-top:16px;border-radius:4px}
.bi-gateway-settings-slot{margin-bottom:16px}
.bi-gateway-settings-slot > form{margin:0}
.bi-gateway-settings-slot .alert{margin-bottom:12px}
.bi-gateway-settings-slot .bi-gateway-hidden{display:none !important}
.bi-gateway-tools__note{margin:0 0 12px;color:#617184}
.bi-gateway-tools__stats{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:10px}
.bi-gateway-tools__stat{padding:14px;border:1px solid #e3e8ef;border-radius:8px;background:#fff}
.bi-gateway-tools__statLabel{display:block;margin-bottom:6px;font-size:12px;font-weight:700;color:#617184;text-transform:uppercase}
.bi-gateway-tools__stat strong{font-size:24px;color:#122033}
.bi-gateway-tableTools{display:flex;justify-content:space-between;align-items:flex-end;gap:12px;flex-wrap:wrap;margin-bottom:14px}
.bi-gateway-tableTools__search{flex:1 1 420px}
.bi-gateway-tableTools__meta{font-size:13px;font-weight:700;color:#617184}
.bi-gateway-table thead th[data-sort]{cursor:pointer;user-select:none;position:relative;padding-right:20px}
.bi-gateway-table thead th[data-sort]:after{content:'↕';position:absolute;right:8px;top:50%;transform:translateY(-50%);font-size:11px;color:#9aa5b1}
.bi-gateway-table thead th.is-sorted-asc:after{content:'↑';color:#122033}
.bi-gateway-table thead th.is-sorted-desc:after{content:'↓';color:#122033}
.bi-gateway-tools__label{display:block;margin:0 0 8px;font-size:13px;font-weight:700;color:#122033}
.bi-gateway-tools__sync{margin-bottom:14px}
.bi-gateway-tools__syncRow{display:flex;gap:10px;align-items:center;flex-wrap:wrap}
.bi-gateway-tools__syncRow .form-control{max-width:220px}
.bi-gateway-tools__syncStatus{margin-top:8px;min-height:20px;font-size:13px;font-weight:700;color:#179b58}
.bi-gateway-tools__syncStatus--inline{margin-top:0;min-height:auto}
.bi-gateway-tools__syncStatus.is-error,.bi-gateway-tools__syncStatus--inline.is-error{color:#c0392b}
.bi-gateway-tools__syncStatus.is-warning,.bi-gateway-tools__syncStatus--inline.is-warning{color:#b7791f}
.bi-gateway-progress{margin-top:8px;height:12px;background:#e7edf4;border-radius:999px;overflow:hidden}
.bi-gateway-progress__bar{height:100%;background:linear-gradient(90deg,#179b58 0%,#2ebf73 100%);transition:width .22s ease}
.bi-gateway-progress__meta{margin-top:6px;font-size:12px;color:#4b5563;font-weight:700}
@media (max-width: 1100px){.bi-gateway-shell{grid-template-columns:1fr}.bi-gateway-tools__stats{grid-template-columns:1fr}}
</style>
<div id="bi-gateway-tools-template" style="display:none;">{$toolsHtml}</div>
<script>
document.addEventListener('DOMContentLoaded', function () {
    function candidates(name) {
        return [
            '[name="' + name + '"]',
            '[name="field[' + name + ']"]',
            '[id="' + name + '"]',
            '[id*="' + name + '"]'
        ].join(',');
    }

    function findField(name) {
        return document.querySelector(candidates(name));
    }

    function parseTableValue(cell) {
        if (!cell) {
            return '';
        }

        return (cell.getAttribute('data-value') || cell.textContent || '').trim().toLowerCase();
    }

    function hideRow(field) {
        var row = field ? field.closest('tr') : null;
        if (row) {
            row.style.display = 'none';
        }
    }

    function mountUpload(pathFieldName, kind, label, accept) {
        var pathField = findField(pathFieldName);
        if (!pathField || pathField.dataset.biMounted === '1') {
            return;
        }

        pathField.dataset.biMounted = '1';
        pathField.setAttribute('readonly', 'readonly');

        var box = document.createElement('div');
        box.className = 'bi-inline-upload';

        var row = document.createElement('div');
        row.className = 'bi-inline-upload__row';

        var button = document.createElement('input');
        button.type = 'file';
        button.accept = accept;

        var uploadButton = document.createElement('button');
        uploadButton.type = 'button';
        uploadButton.className = 'btn btn-primary';
        uploadButton.textContent = 'Enviar arquivo';

        var status = document.createElement('div');
        status.className = 'bi-inline-upload__status';
        status.textContent = pathField.value ? 'Arquivo atual configurado no servidor.' : 'Nenhum novo arquivo enviado.';

        var hint = document.createElement('div');
        hint.className = 'bi-inline-upload__hint';
        hint.textContent = label + ': selecione o arquivo e use o botao Enviar arquivo. Depois, se quiser, salve os demais campos normalmente.';

        button.addEventListener('change', function () {
            var file = button.files && button.files[0];
            if (!file) {
                return;
            }
            status.textContent = 'Arquivo selecionado: ' + file.name + '. Clique em Enviar arquivo.';
        });

        uploadButton.addEventListener('click', function () {
            var file = button.files && button.files[0];
            if (!file) {
                status.textContent = 'Selecione um arquivo antes de enviar.';
                return;
            }

            var form = new FormData();
            form.append('kind', kind);
            form.append('upload', file);
            if (typeof csrfToken !== 'undefined' && csrfToken) {
                form.append('token', csrfToken);
            }

            uploadButton.disabled = true;
            status.textContent = 'Enviando arquivo...';

            fetch('{$uploadUrl}', {
                method: 'POST',
                credentials: 'same-origin',
                body: form
            })
            .then(function (response) {
                return response.json().catch(function () {
                    return { success: false, message: 'Resposta invalida do upload.' };
                });
            })
            .then(function (payload) {
                if (!payload || !payload.success) {
                    status.textContent = (payload && payload.message) ? payload.message : 'Falha ao enviar o arquivo.';
                    return;
                }

                pathField.value = payload.path || pathField.value;
                button.value = '';
                status.textContent = payload.message || 'Arquivo enviado com sucesso.';
            })
            .catch(function () {
                status.textContent = 'Falha de comunicacao ao enviar o arquivo.';
            })
            .finally(function () {
                uploadButton.disabled = false;
            });
        });

        row.appendChild(button);
        row.appendChild(uploadButton);
        box.appendChild(row);
        box.appendChild(status);
        box.appendChild(hint);

        pathField.parentNode.appendChild(box);
    }

    function mountBoletosTable() {
        var searchInput = document.getElementById('bi-boletos-search');
        var tbody = document.getElementById('bi-boletos-tbody');
        var count = document.getElementById('bi-boletos-count');
        var empty = document.getElementById('bi-boletos-empty');
        var table = document.getElementById('bi-boletos-table');

        if (!searchInput || !tbody || !table) {
            return;
        }

        var rows = Array.prototype.slice.call(tbody.querySelectorAll('tr'));
        var sortState = {
            key: 'updated',
            direction: 'desc'
        };

        function columnIndexFor(key) {
            var map = {
                invoice: 0,
                client: 1,
                status: 2,
                nosso: 3,
                codigo: 4,
                linha: 5,
                paid: 6,
                updated: 7
            };

            return map[key] || 0;
        }

        function applyTableState() {
            var term = (searchInput.value || '').trim().toLowerCase();
            var visibleCount = 0;

            rows.sort(function (a, b) {
                var aValue = parseTableValue(a.children[columnIndexFor(sortState.key)]);
                var bValue = parseTableValue(b.children[columnIndexFor(sortState.key)]);
                var comparison = aValue.localeCompare(bValue, 'pt-BR', { numeric: true, sensitivity: 'base' });
                return sortState.direction === 'asc' ? comparison : comparison * -1;
            });

            rows.forEach(function (row) {
                tbody.appendChild(row);
                var haystack = (row.textContent || '').toLowerCase();
                var matches = term === '' || haystack.indexOf(term) !== -1;
                row.style.display = matches ? '' : 'none';
                if (matches) {
                    visibleCount += 1;
                }
            });

            if (count) {
                count.textContent = String(visibleCount);
            }

            if (empty) {
                empty.style.display = visibleCount === 0 ? '' : 'none';
            }

            Array.prototype.forEach.call(table.querySelectorAll('thead th[data-sort]'), function (th) {
                th.classList.remove('is-sorted-asc', 'is-sorted-desc');
                if (th.getAttribute('data-sort') === sortState.key) {
                    th.classList.add(sortState.direction === 'asc' ? 'is-sorted-asc' : 'is-sorted-desc');
                }
            });
        }

        searchInput.addEventListener('input', applyTableState);

        Array.prototype.forEach.call(table.querySelectorAll('thead th[data-sort]'), function (th) {
            th.addEventListener('click', function () {
                var key = th.getAttribute('data-sort');
                if (!key) {
                    return;
                }

                if (sortState.key === key) {
                    sortState.direction = sortState.direction === 'asc' ? 'desc' : 'asc';
                } else {
                    sortState.key = key;
                    sortState.direction = key === 'updated' ? 'desc' : 'asc';
                }

                applyTableState();
            });
        });

        applyTableState();
    }

    function mountGatewayTools() {
        var certificateField = findField('certificatePath');
        var form = certificateField ? certificateField.closest('form') : null;
        var template = document.getElementById('bi-gateway-tools-template');
        if (!certificateField || !form || !template || form.dataset.biToolsMounted === '1') {
            return;
        }

        form.dataset.biToolsMounted = '1';

        var wrapper = document.createElement('div');
        wrapper.innerHTML = template.innerHTML;
        var tools = wrapper.firstElementChild;
        if (!tools) {
            return;
        }

        tools.hidden = false;
        form.parentNode.insertBefore(tools, form);

        var settingsSlot = tools.querySelector('#bi-gateway-settings-slot');
        if (settingsSlot) {
            settingsSlot.appendChild(form);
            normalizeSettingsForm(form);
        }

        var tabs = tools.querySelectorAll('[data-bi-pane-target]');
        var panes = tools.querySelectorAll('[data-bi-pane]');
        var title = tools.querySelector('#bi-gateway-current-title');
        tabs.forEach(function (tab) {
            tab.addEventListener('click', function () {
                tabs.forEach(function (item) { item.classList.remove('is-active'); });
                panes.forEach(function (pane) { pane.classList.remove('is-active'); });
                tab.classList.add('is-active');
                var pane = tools.querySelector('[data-bi-pane="' + tab.getAttribute('data-bi-pane-target') + '"]');
                if (pane) {
                    pane.classList.add('is-active');
                    if (title) {
                        title.textContent = pane.getAttribute('data-bi-pane-title') || tab.textContent;
                    }
                }
            });
        });

        var syncForm = tools.querySelector('#bi-gateway-sync-form');
        var syncInput = tools.querySelector('#bi-gateway-sync-invoice');
        var syncStatus = tools.querySelector('#bi-gateway-sync-status');

        if (syncForm && syncInput && syncStatus) {
            syncForm.addEventListener('submit', function (event) {
                event.preventDefault();
                var invoiceId = (syncInput.value || '').trim();
                if (!invoiceId) {
                    syncStatus.textContent = 'Informe um numero de fatura.';
                    return;
                }

                var formData = new FormData();
                formData.append('action', 'sync_invoice');
                formData.append('invoice_id', invoiceId);
                if (typeof csrfToken !== 'undefined' && csrfToken) {
                    formData.append('token', csrfToken);
                }

                syncStatus.textContent = 'Sincronizando fatura...';

                fetch('{$toolsUrl}', {
                    method: 'POST',
                    credentials: 'same-origin',
                    body: formData
                })
                .then(function (response) {
                    return response.json().catch(function () {
                        return { success: false, message: 'Resposta invalida da sincronizacao.' };
                    });
                })
                .then(function (payload) {
                    if (!payload || !payload.success) {
                        syncStatus.textContent = (payload && payload.message) ? payload.message : 'Falha ao sincronizar a fatura.';
                        return;
                    }

                    syncStatus.textContent = payload.message + ' Status boleto: ' + (payload.boleto_status || '-') + '. Status WHMCS: ' + (payload.invoice_status || '-') + '.';
                    window.setTimeout(function () {
                        window.location.reload();
                    }, 1200);
                })
                .catch(function () {
                    syncStatus.textContent = 'Falha de comunicacao ao sincronizar a fatura.';
                });
            });
        }

        var webhookStatus = tools.querySelector('#bi-gateway-webhook-status');
        var configureWebhookButton = tools.querySelector('#bi-gateway-configure-webhook');
        var checkWebhookButton = tools.querySelector('#bi-gateway-check-webhook');
        var deleteWebhookButton = tools.querySelector('#bi-gateway-delete-webhook');
        var migrateLegacyButton = tools.querySelector('#bi-gateway-migrate-legacy');
        var legacyStatus = tools.querySelector('#bi-gateway-legacy-status');
        var legacyPending = tools.querySelector('#bi-gateway-legacy-pending');
        var legacyMigrated = tools.querySelector('#bi-gateway-legacy-migrated');
        var legacyTotal = tools.querySelector('#bi-gateway-legacy-total');
        var legacyProgress = tools.querySelector('#bi-gateway-legacy-progress');
        var legacyProgressBar = tools.querySelector('#bi-gateway-legacy-progress-bar');
        var legacyProgressMeta = tools.querySelector('#bi-gateway-legacy-progress-meta');

        function setWebhookStatus(message, kind) {
            if (!webhookStatus) {
                return;
            }
            webhookStatus.textContent = message;
            webhookStatus.classList.remove('is-error', 'is-warning');
            if (kind) {
                webhookStatus.classList.add(kind);
            }
        }

        function postAdminAction(action) {
            var formData = new FormData();
            formData.append('action', action);
            if (typeof csrfToken !== 'undefined' && csrfToken) {
                formData.append('token', csrfToken);
            }

            return fetch('{$toolsUrl}', {
                method: 'POST',
                credentials: 'same-origin',
                body: formData
            }).then(function (response) {
                return response.json().catch(function () {
                    return { success: false, message: 'Resposta invalida da acao administrativa.' };
                });
            });
        }

        function setLegacyStatus(message, kind) {
            if (!legacyStatus) {
                return;
            }

            legacyStatus.textContent = message;
            legacyStatus.classList.remove('is-error', 'is-warning');
            if (kind) {
                legacyStatus.classList.add(kind);
            }
        }

        function updateLegacyProgress(total, migrated, pending) {
            var totalValue = Number(total || 0);
            var migratedValue = Number(migrated || 0);
            var pendingValue = Number(pending || 0);

            if (!totalValue && pendingValue) {
                totalValue = migratedValue + pendingValue;
            }

            var percent = 0;
            if (totalValue > 0) {
                percent = Math.max(0, Math.min(100, Math.round((migratedValue / totalValue) * 100)));
            } else if (pendingValue === 0 && migratedValue > 0) {
                percent = 100;
            }

            if (legacyProgressBar) {
                legacyProgressBar.style.width = percent + '%';
            }
            if (legacyProgress) {
                legacyProgress.setAttribute('aria-valuenow', String(percent));
            }
            if (legacyProgressMeta) {
                legacyProgressMeta.textContent = percent + '% (' + migratedValue + '/' + totalValue + ')';
            }
        }

        function renderWebhookPayload(payload) {
            if (!payload || !payload.success) {
                setWebhookStatus((payload && payload.message) ? payload.message : 'Falha ao consultar o webhook.', 'is-error');
                return;
            }

            if (!payload.remote_webhook_url) {
                setWebhookStatus(payload.message || 'Nenhum webhook remoto cadastrado.', 'is-warning');
                return;
            }

            if (payload.matches) {
                setWebhookStatus('Webhook remoto confirmado: ' + payload.remote_webhook_url, '');
                return;
            }

            setWebhookStatus('Webhook remoto diferente do esperado: ' + payload.remote_webhook_url, 'is-warning');
        }

        if (configureWebhookButton) {
            configureWebhookButton.addEventListener('click', function () {
                configureWebhookButton.disabled = true;
                setWebhookStatus('Configurando webhook no Banco Inter...');
                postAdminAction('configure_webhook')
                    .then(function (payload) {
                        renderWebhookPayload(payload);
                    })
                    .catch(function () {
                        setWebhookStatus('Falha de comunicacao ao configurar o webhook.', 'is-error');
                    })
                    .finally(function () {
                        configureWebhookButton.disabled = false;
                    });
            });
        }

        if (checkWebhookButton) {
            checkWebhookButton.addEventListener('click', function () {
                checkWebhookButton.disabled = true;
                setWebhookStatus('Consultando webhook configurado...');
                postAdminAction('get_webhook_status')
                    .then(function (payload) {
                        renderWebhookPayload(payload);
                    })
                    .catch(function () {
                        setWebhookStatus('Falha de comunicacao ao consultar o webhook.', 'is-error');
                    })
                    .finally(function () {
                        checkWebhookButton.disabled = false;
                    });
            });
        }

        if (deleteWebhookButton) {
            deleteWebhookButton.addEventListener('click', function () {
                deleteWebhookButton.disabled = true;
                setWebhookStatus('Removendo webhook remoto...');
                postAdminAction('delete_webhook')
                    .then(function (payload) {
                        if (!payload || !payload.success) {
                            setWebhookStatus((payload && payload.message) ? payload.message : 'Falha ao excluir o webhook.', 'is-error');
                            return;
                        }
                        setWebhookStatus(payload.message || 'Webhook removido do Banco Inter.', 'is-warning');
                    })
                    .catch(function () {
                        setWebhookStatus('Falha de comunicacao ao excluir o webhook.', 'is-error');
                    })
                    .finally(function () {
                        deleteWebhookButton.disabled = false;
                    });
            });
        }

        if (migrateLegacyButton) {
            migrateLegacyButton.addEventListener('click', function () {
                migrateLegacyButton.disabled = true;
                var totalMigrated = 0;

                function runMigrationBatch() {
                    var formData = new FormData();
                    formData.append('action', 'migrate_legacy_boletos');
                    formData.append('limit', '25');
                    if (typeof csrfToken !== 'undefined' && csrfToken) {
                        formData.append('token', csrfToken);
                    }

                    setLegacyStatus('Migrando boletos legados...');

                    fetch('{$toolsUrl}', {
                        method: 'POST',
                        credentials: 'same-origin',
                        body: formData
                    })
                    .then(function (response) {
                        return response.json().catch(function () {
                            return { success: false, message: 'Resposta invalida da migracao.' };
                        });
                    })
                    .then(function (payload) {
                        if (!payload || !payload.success) {
                            setLegacyStatus((payload && payload.message) ? payload.message : 'Falha ao migrar os boletos legados.', 'is-error');
                            return;
                        }

                        totalMigrated += payload.migrated || 0;

                        if (legacyPending) {
                            legacyPending.textContent = payload.pending_migration || 0;
                        }
                        if (legacyMigrated) {
                            legacyMigrated.textContent = payload.migrated_total || 0;
                        }
                        if (legacyTotal) {
                            legacyTotal.textContent = payload.legacy_total || 0;
                        }
                        updateLegacyProgress(payload.legacy_total, payload.migrated_total, payload.pending_migration);

                        if (payload.has_more && (payload.migrated || payload.processed)) {
                            setLegacyStatus('Migracao em andamento. ' + totalMigrated + ' boleto(s) migrado(s) ate agora.');
                            window.setTimeout(runMigrationBatch, 250);
                            return;
                        }

                        var suffix = (payload.errors && payload.errors.length) ? ' Algumas faturas precisaram de revisao.' : '';
                        setLegacyStatus('Migracao concluida. ' + totalMigrated + ' boleto(s) migrado(s).' + suffix, (payload.errors && payload.errors.length) ? 'is-warning' : '');
                        window.setTimeout(function () {
                            window.location.reload();
                        }, 1200);
                    })
                    .catch(function () {
                        setLegacyStatus('Falha de comunicacao ao migrar os boletos legados.', 'is-error');
                    })
                    .finally(function () {
                        if (!legacyStatus || legacyStatus.classList.contains('is-error') || (legacyPending && Number(legacyPending.textContent || '0') === 0)) {
                            migrateLegacyButton.disabled = false;
                        }
                    });
                }

                runMigrationBatch();
            });
        }

        postAdminAction('get_webhook_status')
            .then(function (payload) {
                renderWebhookPayload(payload);
            })
            .catch(function () {
                setWebhookStatus('Nao foi possivel consultar o webhook automaticamente.', 'is-warning');
            });

        updateLegacyProgress(
            legacyTotal ? legacyTotal.textContent : 0,
            legacyMigrated ? legacyMigrated.textContent : 0,
            legacyPending ? legacyPending.textContent : 0
        );

        tools.querySelectorAll('[data-bi-copy]').forEach(function (button) {
            button.addEventListener('click', function () {
                var selector = button.getAttribute('data-bi-copy');
                var target = selector ? tools.querySelector(selector) : null;
                if (!target) {
                    return;
                }

                target.focus();
                target.select();
                if (target.setSelectionRange) {
                    target.setSelectionRange(0, target.value.length);
                }

                var done = function (message) {
                    var area = tools.querySelector('#bi-gateway-sync-status');
                    if (area) {
                        area.textContent = message;
                    }
                };

                if (navigator.clipboard && navigator.clipboard.writeText) {
                    navigator.clipboard.writeText(target.value).then(function () {
                        done('Conteudo copiado com sucesso.');
                    }).catch(function () {
                        try {
                            document.execCommand('copy');
                            done('Conteudo copiado com sucesso.');
                        } catch (err) {
                            done('Nao foi possivel copiar automaticamente. Use Ctrl+C.');
                        }
                    });
                } else {
                    try {
                        document.execCommand('copy');
                        done('Conteudo copiado com sucesso.');
                    } catch (err) {
                        done('Nao foi possivel copiar automaticamente. Use Ctrl+C.');
                    }
                }
            });
        });
    }

    function normalizeSettingsForm(form) {
        if (!form) {
            return;
        }

        var firstChild = form.firstElementChild;
        if (!firstChild) {
            return;
        }

        var titleText = (firstChild.textContent || '').replace(/\s+/g, ' ').trim().toLowerCase();
        if (titleText.indexOf('banco inter boleto') === -1) {
            return;
        }

        var toggle = firstChild.querySelector('a,button,[data-toggle],[aria-expanded]');
        if (toggle && toggle.getAttribute('aria-expanded') === 'false') {
            toggle.click();
        }

        firstChild.classList.add('bi-gateway-hidden');
    }

    mountUpload('certificatePath', 'certificate', 'Certificado digital', '.crt,.cer,.pem');
    mountUpload('privateKeyPath', 'private_key', 'Client key', '.key,.pem');
    mountBoletosTable();
    mountGatewayTools();
});
</script>
HTML;
});
