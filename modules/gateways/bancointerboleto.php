<?php

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

function bancointerboleto_bootstrap()
{
    static $loaded = false;

    if ($loaded) {
        return;
    }

    require_once __DIR__ . '/bancointerboleto/lib/bootstrap.php';
    $loaded = true;
}

function bancointerboleto_MetaData()
{
    return [
        'DisplayName' => 'Boleto/PIX',
        'APIVersion' => '1.1',
        'DisableLocalCreditCardInput' => true,
    ];
}

function bancointerboleto_config()
{
    bancointerboleto_bootstrap();
    $gateway = bancointerboleto_get_gateway_config();
    $certificateStatus = !empty($gateway['certificate_path']) && is_readable($gateway['certificate_path'])
        ? 'Certificado pronto no servidor'
        : 'Selecione um arquivo para enviar junto com esta configuracao';
    $privateKeyStatus = !empty($gateway['private_key_path']) && is_readable($gateway['private_key_path'])
        ? 'Client key pronta no servidor'
        : 'Selecione um arquivo para enviar junto com esta configuracao';

    return [
        'FriendlyName' => [
            'Type' => 'System',
            'Value' => 'Boleto/PIX',
        ],
        'sandbox' => [
            'FriendlyName' => 'Sandbox',
            'Type' => 'yesno',
            'Value' => !empty($gateway['sandbox']) ? 'on' : '',
            'Description' => 'Ativa o ambiente sandbox do Banco Inter',
        ],
        'clientId' => [
            'FriendlyName' => 'Client ID',
            'Type' => 'text',
            'Size' => '60',
            'Value' => (string) ($gateway['client_id'] ?? ''),
        ],
        'clientSecret' => [
            'FriendlyName' => 'Client Secret',
            'Type' => 'text',
            'Size' => '60',
            'Value' => (string) ($gateway['client_secret'] ?? ''),
        ],
        'certificatePath' => [
            'FriendlyName' => 'Caminho do certificado',
            'Type' => 'text',
            'Size' => '80',
            'Value' => (string) (($gateway['certificate_path_raw'] ?? '') !== '' ? $gateway['certificate_path_raw'] : ($gateway['certificate_path'] ?? '')),
            'Description' => $certificateStatus,
        ],
        'privateKeyPath' => [
            'FriendlyName' => 'Caminho da client key',
            'Type' => 'text',
            'Size' => '80',
            'Value' => (string) (($gateway['private_key_path_raw'] ?? '') !== '' ? $gateway['private_key_path_raw'] : ($gateway['private_key_path'] ?? '')),
            'Description' => $privateKeyStatus,
        ],
        'daysAgenda' => [
            'FriendlyName' => 'Dias de agenda',
            'Type' => 'text',
            'Size' => '10',
            'Value' => (string) ($gateway['days_agenda'] ?? '30'),
            'Description' => 'Quantidade de dias para o boleto continuar em agenda no Inter',
        ],
        'lateFeePercent' => [
            'FriendlyName' => 'Multa apos vencimento (%)',
            'Type' => 'text',
            'Size' => '10',
            'Value' => (string) ($gateway['late_fee_percent'] ?? '0'),
            'Description' => 'Exemplo: 2 para cobrar 2% no dia seguinte ao vencimento.',
        ],
        'monthlyInterestPercent' => [
            'FriendlyName' => 'Juros mensal (%)',
            'Type' => 'text',
            'Size' => '10',
            'Value' => (string) ($gateway['monthly_interest_percent'] ?? '0'),
            'Description' => 'Exemplo: 1 para cobrar 1% ao mes apos o vencimento.',
        ],
        'issueOnView' => [
            'FriendlyName' => 'Emitir automaticamente',
            'Type' => 'yesno',
            'Value' => !empty($gateway['issue_on_view']) ? 'on' : '',
            'Description' => 'Emite o boleto automaticamente quando a fatura for exibida ou enviada por email',
        ],
        'attachInvoiceEmails' => [
            'FriendlyName' => 'Anexar PDF nos emails de fatura',
            'Type' => 'yesno',
            'Value' => !empty($gateway['attach_invoice_emails']) ? 'on' : '',
            'Description' => 'Anexa o PDF do boleto nos emails padrao de fatura do WHMCS',
        ],
        'legacyFallback' => [
            'FriendlyName' => 'Fallback legado',
            'Type' => 'yesno',
            'Value' => !empty($gateway['legacy_fallback']) ? 'on' : '',
            'Description' => 'Se existir boleto antigo na base legada, reutiliza os dados para exibir ao cliente sem reemitir.',
        ],
        'messageLine1' => [
            'FriendlyName' => 'Instrucao 1',
            'Type' => 'text',
            'Size' => '90',
            'Value' => (string) ($gateway['message_line_1'] ?? ''),
            'Description' => 'Suporta {invoiceid}, {duedate}, {amount}, {firstname}, {lastname} e {companyname}',
        ],
        'messageLine2' => [
            'FriendlyName' => 'Instrucao 2',
            'Type' => 'text',
            'Size' => '90',
            'Value' => (string) ($gateway['message_line_2'] ?? ''),
        ],
        'messageLine3' => [
            'FriendlyName' => 'Instrucao 3',
            'Type' => 'text',
            'Size' => '90',
            'Value' => (string) ($gateway['message_line_3'] ?? ''),
        ],
        'messageLine4' => [
            'FriendlyName' => 'Instrucao 4',
            'Type' => 'text',
            'Size' => '90',
            'Value' => (string) ($gateway['message_line_4'] ?? ''),
        ],
    ];
}

function bancointerboleto_link($params)
{
    try {
        bancointerboleto_bootstrap();
        bancointerboleto_ensure_schema();
        $gateway = bancointerboleto_get_gateway_config();
        list($invoice, $record) = bancointerboleto_prepare_boleto_for_invoice((int) $params['invoiceid'], $gateway);

        if (!$invoice || !$record) {
            return '<div class="alert alert-warning">O boleto Banco Inter ainda nao foi emitido para esta fatura.</div>';
        }

        $pdfUrl = bancointerboleto_get_public_pdf_url((int) $params['invoiceid'], $record);
        if ($pdfUrl === '' && !empty($params['systemurl'])) {
            $pdfUrl = rtrim((string) $params['systemurl'], '/') . '/modules/gateways/bancointerboleto/download.php?invoiceid=' . (int) $params['invoiceid'] . '&token=' . urlencode((string) ($record['pdf_download_token'] ?? ''));
        }
        $line = trim((string) ($record['linha_digitavel'] ?? ''));
        $uid = 'bi-pay-' . (int) $params['invoiceid'];
        $statusUrl = '';
        if (!empty($params['systemurl'])) {
            $statusUrl = rtrim((string) $params['systemurl'], '/') . '/modules/gateways/bancointerboleto/status.php?invoiceid=' . (int) $params['invoiceid'] . '&token=' . urlencode((string) ($record['pdf_download_token'] ?? ''));
        }

        $html = '<style>
            .' . $uid . '{--bi-bg:#f7fafc;--bi-surface:#ffffff;--bi-border:#dbe4ee;--bi-text:#122033;--bi-muted:#607087;--bi-accent:#f97316;--bi-success:#179b58;--bi-shadow:0 18px 34px rgba(15,23,42,.08);margin-top:16px;border:1px solid var(--bi-border);border-radius:18px;background:linear-gradient(180deg,#fbfdff 0%,#f4f8fb 100%);box-shadow:var(--bi-shadow);overflow:hidden}
            .' . $uid . ' *{box-sizing:border-box}
            .' . $uid . '__header{padding:18px 20px 14px;background:radial-gradient(circle at top right,rgba(249,115,22,.12),transparent 34%),linear-gradient(135deg,#ffffff 0%,#f7fafc 100%)}
            .' . $uid . '__eyebrow{display:inline-flex;align-items:center;gap:8px;padding:6px 10px;border-radius:999px;background:rgba(249,115,22,.12);color:#b45309;font-size:12px;font-weight:700;letter-spacing:.04em;text-transform:uppercase}
            .' . $uid . '__title{margin:12px 0 6px;font:700 24px/1.2 Georgia,"Times New Roman",serif;color:var(--bi-text)}
            .' . $uid . '__subtitle{margin:0;color:var(--bi-muted);font-size:14px;line-height:1.55}
            .' . $uid . '__body{padding:0 20px 20px}
            .' . $uid . '__card{padding:18px;border:1px solid var(--bi-border);border-radius:16px;background:var(--bi-surface)}
            .' . $uid . '__label{display:block;margin-bottom:8px;color:var(--bi-muted);font-size:12px;font-weight:700;letter-spacing:.04em;text-transform:uppercase}
            .' . $uid . '__copyRow{display:flex;gap:10px;align-items:stretch;flex-wrap:wrap;justify-content:center}
            .' . $uid . '__input{flex:1 1 320px;min-width:0;height:48px;padding:0 14px;border:1px solid #c7d3e0;border-radius:12px;background:#fff;color:var(--bi-text);font:600 14px/1.2 "SFMono-Regular",Consolas,"Liberation Mono",Menlo,monospace}
            .' . $uid . '__button{display:inline-flex;align-items:center;justify-content:center;gap:8px;height:48px;padding:0 18px;border:0;border-radius:12px;font-weight:700;text-decoration:none;cursor:pointer;transition:transform .16s ease,box-shadow .16s ease,background .16s ease}
            .' . $uid . '__button:hover{transform:translateY(-1px)}
            .' . $uid . '__button--copy{background:#122033;color:#fff;box-shadow:0 10px 20px rgba(18,32,51,.18)}
            .' . $uid . '__button--pdf{background:var(--bi-success);color:#fff;box-shadow:0 10px 20px rgba(23,155,88,.22)}
            .' . $uid . '__button--ghost{background:#eef4f8;color:var(--bi-text)}
            .' . $uid . '__hint{margin-top:10px;color:var(--bi-muted);font-size:13px;line-height:1.5}
            .' . $uid . '__actions{display:flex;gap:10px;flex-wrap:wrap;margin-top:16px;justify-content:center}
            .' . $uid . '__status{margin-top:10px;min-height:20px;color:var(--bi-success);font-size:13px;font-weight:700}
            .' . $uid . '__modal{position:fixed;inset:0;display:none;align-items:center;justify-content:center;padding:18px;background:rgba(15,23,42,.62);backdrop-filter:blur(4px);z-index:9999}
            .' . $uid . '__modal.is-open{display:flex}
            .' . $uid . '__dialog{width:min(1100px,100%);height:min(88vh,920px);display:flex;flex-direction:column;border-radius:18px;overflow:hidden;background:#fff;box-shadow:0 30px 60px rgba(15,23,42,.3)}
            .' . $uid . '__dialogHeader{display:flex;align-items:center;justify-content:space-between;gap:14px;padding:14px 16px;border-bottom:1px solid var(--bi-border);background:linear-gradient(135deg,#f8fafc 0%,#eef4f8 100%)}
            .' . $uid . '__dialogTitle{margin:0;color:var(--bi-text);font:700 18px/1.2 Georgia,"Times New Roman",serif}
            .' . $uid . '__dialogMeta{margin:4px 0 0;color:var(--bi-muted);font-size:13px}
            .' . $uid . '__close{width:42px;height:42px;border:0;border-radius:12px;background:#122033;color:#fff;font-size:22px;line-height:1;cursor:pointer}
            .' . $uid . '__iframeWrap{flex:1;min-height:0;background:#eef4f8}
            .' . $uid . '__iframe{display:block;width:100%;height:100%;border:0;background:#fff}
            @media (max-width: 760px){.' . $uid . '__body{padding:0 14px 14px}.' . $uid . '__header{padding:16px 14px 12px}}
        </style>';
        $html .= '<div class="' . $uid . '">';
        $html .= '<div class="' . $uid . '__header">';
        $html .= '<div class="' . $uid . '__eyebrow">Boleto / PIX</div>';
        $html .= '<div class="' . $uid . '__title">Pague do jeito mais rapido</div>';
        $html .= '</div>';
        $html .= '<div class="' . $uid . '__body">';
        $html .= '<div class="' . $uid . '__card">';

        if ($line !== '') {
            $html .= '<label class="' . $uid . '__label" for="' . $uid . '-linha">Linha digitavel</label>';
            $html .= '<div class="' . $uid . '__copyRow">';
            $html .= '<input id="' . $uid . '-linha" class="' . $uid . '__input" type="text" readonly value="' . htmlspecialchars($line, ENT_QUOTES, 'UTF-8') . '">';
            $html .= '<button type="button" class="' . $uid . '__button ' . $uid . '__button--copy" data-copy-target="' . $uid . '-linha">Copiar linha</button>';
            $html .= '</div>';
            $html .= '<div class="' . $uid . '__hint">Caso queira o boleto em PDF ou para Pagar via PIX QRCode clique no botao abaixo</div>';
        }

        $html .= '<div class="' . $uid . '__actions">';
        if ($pdfUrl !== '') {
            $html .= '<button type="button" class="' . $uid . '__button ' . $uid . '__button--pdf" data-open-modal="1">Abrir boleto/PIX</button>';
        }
        $html .= '</div>';
        $html .= '<div id="' . $uid . '-status" class="' . $uid . '__status" aria-live="polite"></div>';
        $html .= '</div>';
        $html .= '</div>';
        if ($pdfUrl !== '') {
            $html .= '<div class="' . $uid . '__modal" id="' . $uid . '-modal" aria-hidden="true">';
            $html .= '<div class="' . $uid . '__dialog" role="dialog" aria-modal="true" aria-labelledby="' . $uid . '-dialog-title">';
            $html .= '<div class="' . $uid . '__dialogHeader">';
            $html .= '<div>';
            $html .= '<h3 id="' . $uid . '-dialog-title" class="' . $uid . '__dialogTitle">Boleto Banco Inter</h3>';
            $html .= '<p class="' . $uid . '__dialogMeta">Se o pagamento entrar enquanto esta tela estiver aberta, a fatura sera recarregada automaticamente.</p>';
            $html .= '</div>';
            $html .= '<button type="button" class="' . $uid . '__close" data-close-modal="1" aria-label="Fechar">&times;</button>';
            $html .= '</div>';
            $html .= '<div class="' . $uid . '__iframeWrap">';
            $html .= '<iframe class="' . $uid . '__iframe" src="' . htmlspecialchars($pdfUrl) . '" loading="lazy"></iframe>';
            $html .= '</div>';
            $html .= '</div>';
            $html .= '</div>';
        }
        $html .= '</div>';
        $html .= '<script>
            (function() {
                var root = document.querySelector(".' . $uid . '");
                if (!root || root.dataset.boundCopy === "1") {
                    return;
                }
                root.dataset.boundCopy = "1";
                var status = document.getElementById("' . $uid . '-status");
                var modal = document.getElementById("' . $uid . '-modal");
                var pollTimer = null;
                var statusUrl = ' . json_encode($statusUrl) . ';

                function setStatus(message) {
                    if (status) {
                        status.textContent = message;
                    }
                }

                function stopPolling() {
                    if (pollTimer) {
                        window.clearInterval(pollTimer);
                        pollTimer = null;
                    }
                }

                function closeModal() {
                    if (!modal) {
                        return;
                    }
                    modal.classList.remove("is-open");
                    modal.setAttribute("aria-hidden", "true");
                    document.body.style.overflow = "";
                    stopPolling();
                }

                function checkInvoiceStatus() {
                    if (!statusUrl) {
                        return;
                    }

                    fetch(statusUrl, { credentials: "same-origin" })
                        .then(function(response) {
                            return response.json();
                        })
                        .then(function(payload) {
                            if (payload && payload.invoice_status && String(payload.invoice_status).toLowerCase() === "paid") {
                                setStatus("Pagamento confirmado. Atualizando a fatura...");
                                closeModal();
                                window.setTimeout(function() {
                                    window.location.reload();
                                }, 900);
                            }
                        })
                        .catch(function() {
                        });
                }

                function openModal() {
                    if (!modal) {
                        return;
                    }
                    modal.classList.add("is-open");
                    modal.setAttribute("aria-hidden", "false");
                    document.body.style.overflow = "hidden";
                    setStatus("Boleto aberto. Vamos acompanhar a confirmacao do pagamento automaticamente.");
                    checkInvoiceStatus();
                    stopPolling();
                    pollTimer = window.setInterval(checkInvoiceStatus, 15000);
                }

                root.addEventListener("click", function(event) {
                    var modalTrigger = event.target.closest("[data-open-modal]");
                    if (modalTrigger) {
                        openModal();
                        return;
                    }

                    var closeTrigger = event.target.closest("[data-close-modal]");
                    if (closeTrigger) {
                        closeModal();
                        return;
                    }

                    var trigger = event.target.closest("[data-copy-target]");
                    if (!trigger) {
                        return;
                    }
                    var target = document.getElementById(trigger.getAttribute("data-copy-target"));
                    if (!target) {
                        return;
                    }
                    target.focus();
                    target.select();
                    target.setSelectionRange(0, target.value.length);

                    if (navigator.clipboard && navigator.clipboard.writeText) {
                        navigator.clipboard.writeText(target.value).then(function() {
                            setStatus("Codigo copiado com sucesso.");
                        }).catch(function() {
                            try {
                                document.execCommand("copy");
                                setStatus("Codigo copiado com sucesso.");
                            } catch (err) {
                                setStatus("Nao foi possivel copiar automaticamente. Use Ctrl+C.");
                            }
                        });
                    } else {
                        try {
                            document.execCommand("copy");
                            setStatus("Codigo copiado com sucesso.");
                        } catch (err) {
                            setStatus("Nao foi possivel copiar automaticamente. Use Ctrl+C.");
                        }
                    }
                });

                if (modal) {
                    modal.addEventListener("click", function(event) {
                        if (event.target === modal) {
                            closeModal();
                        }
                    });
                    document.addEventListener("keydown", function(event) {
                        if (event.key === "Escape" && modal.classList.contains("is-open")) {
                            closeModal();
                        }
                    });
                }
            })();
        </script>';

        return $html;
    } catch (\Exception $exception) {
        if (function_exists('bancointerboleto_module_call')) {
            bancointerboleto_module_call('gateway_link_error', ['invoiceid' => $params['invoiceid']], ['error' => $exception->getMessage()]);
        }
        return '<div class="alert alert-danger">Nao foi possivel gerar o boleto Banco Inter agora: ' . htmlspecialchars($exception->getMessage()) . '</div>';
    }
}
