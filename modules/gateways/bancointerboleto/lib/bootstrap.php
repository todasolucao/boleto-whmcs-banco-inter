<?php

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

if (!defined('BANCOINTERBOLETO_MODULE')) {
    define('BANCOINTERBOLETO_MODULE', 'bancointerboleto');
}

if (!defined('BANCOINTERBOLETO_TABLE')) {
    define('BANCOINTERBOLETO_TABLE', 'mod_bancointerboleto_boletos');
}

function bancointerboleto_now()
{
    return date('Y-m-d H:i:s');
}

function bancointerboleto_bool_setting($value)
{
    if (is_bool($value)) {
        return $value;
    }

    $normalized = strtolower(trim((string) $value));
    return in_array($normalized, ['1', 'on', 'true', 'yes'], true);
}

function bancointerboleto_target_email_templates()
{
    return [
        'Invoice Created',
        'Invoice Modified',
        'Fatura Criada e Disponível',
        'Fatura Criada e Disponivel',
        'Invoice Payment Reminder',
        'First Invoice Overdue Notice',
        'Second Invoice Overdue Notice',
        'Third Invoice Overdue Notice',
    ];
}

function bancointerboleto_get_system_url()
{
    if (class_exists('App')) {
        if (method_exists('App', 'getSystemUrl')) {
            $url = rtrim((string) \App::getSystemUrl(), '/');
            if ($url !== '') {
                return $url;
            }
        }
        if (method_exists('App', 'getSystemURL')) {
            $url = rtrim((string) \App::getSystemURL(), '/');
            if ($url !== '') {
                return $url;
            }
        }
    }

    try {
        $configuredUrl = Capsule::table('tblconfiguration')
            ->whereIn('setting', ['SystemURL', 'systemurl'])
            ->orderBy('setting', 'desc')
            ->value('value');

        $configuredUrl = rtrim((string) $configuredUrl, '/');
        if ($configuredUrl !== '') {
            return $configuredUrl;
        }
    } catch (\Exception $exception) {
        bancointerboleto_module_call('system_url_lookup_error', [], ['error' => $exception->getMessage()]);
    }

    $host = trim((string) ($_SERVER['HTTP_X_FORWARDED_HOST'] ?? $_SERVER['HTTP_HOST'] ?? ''));
    if ($host !== '') {
        $proto = trim((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''));
        if ($proto === '') {
            $https = $_SERVER['HTTPS'] ?? '';
            $proto = (!empty($https) && strtolower((string) $https) !== 'off') ? 'https' : 'http';
        }

        return $proto . '://' . $host;
    }

    return '';
}

function bancointerboleto_get_or_create_webhook_token()
{
    $rawConfig = bancointerboleto_get_gateway_settings_from_db();
    $token = trim((string) ($rawConfig['webhookToken'] ?? $rawConfig['webhook_token'] ?? ''));

    if ($token !== '') {
        return $token;
    }

    $token = bin2hex(random_bytes(24));

    try {
        bancointerboleto_upsert_gateway_setting('webhookToken', $token);
    } catch (\Exception $exception) {
        bancointerboleto_module_call('webhook_token_persist_error', [], ['error' => $exception->getMessage()]);
    }

    return $token;
}

function bancointerboleto_get_webhook_url(?array $gateway = null)
{
    $gateway = $gateway ?: bancointerboleto_get_gateway_config();
    $systemUrl = bancointerboleto_get_system_url();
    if ($systemUrl === '') {
        return '';
    }

    $url = $systemUrl . '/modules/gateways/callback/bancointerboleto.php';
    $token = !empty($gateway['webhook_token']) ? $gateway['webhook_token'] : bancointerboleto_get_or_create_webhook_token();
    if ($token !== '') {
        $url .= '?token=' . urlencode($token);
    }

    return $url;
}

function bancointerboleto_get_cron_url(?array $gateway = null)
{
    $gateway = $gateway ?: bancointerboleto_get_gateway_config();
    $systemUrl = bancointerboleto_get_system_url();
    if ($systemUrl === '') {
        return '';
    }

    $url = $systemUrl . '/modules/gateways/bancointerboleto/cron.php';
    $token = !empty($gateway['webhook_token']) ? $gateway['webhook_token'] : bancointerboleto_get_or_create_webhook_token();
    if ($token !== '') {
        $url .= '?token=' . urlencode($token);
    }

    return $url;
}

function bancointerboleto_get_storage_root()
{
    global $attachments_dir;

    $fallback = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage';
    $root = $fallback;

    if (!empty($attachments_dir) && is_string($attachments_dir)) {
        $root = rtrim($attachments_dir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . BANCOINTERBOLETO_MODULE;
    }

    if (!is_dir($root)) {
        @mkdir($root, 0755, true);
    }

    return $root;
}

function bancointerboleto_get_storage_path($relativePath = '')
{
    $root = bancointerboleto_get_storage_root();
    if ($relativePath === '') {
        return $root;
    }

    return rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . ltrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $relativePath), DIRECTORY_SEPARATOR);
}

function bancointerboleto_ensure_directories()
{
    $directories = [
        bancointerboleto_get_storage_root(),
        bancointerboleto_get_storage_path('certs'),
        bancointerboleto_get_storage_path('pdfs'),
        bancointerboleto_get_storage_path('tokens'),
    ];

    foreach ($directories as $directory) {
        if (!is_dir($directory)) {
            @mkdir($directory, 0755, true);
        }
    }
}

function bancointerboleto_is_absolute_path($path)
{
    $path = (string) $path;
    if ($path === '') {
        return false;
    }

    return $path[0] === '/' || (bool) preg_match('/^[A-Za-z]:[\\\\\\/]/', $path);
}

function bancointerboleto_get_cert_candidate_directories()
{
    return [
        bancointerboleto_get_storage_root(),
        bancointerboleto_get_storage_path('certs'),
        dirname(__DIR__) . DIRECTORY_SEPARATOR . 'MMHospedagem_BancoInter' . DIRECTORY_SEPARATOR . 'MMHospedagem_Certificado',
    ];
}

function bancointerboleto_find_file_by_basename(array $directories, $basename)
{
    $basename = trim((string) $basename);
    if ($basename === '') {
        return '';
    }

    foreach ($directories as $directory) {
        $directory = rtrim((string) $directory, DIRECTORY_SEPARATOR);
        if ($directory === '' || !is_dir($directory)) {
            continue;
        }

        $candidate = $directory . DIRECTORY_SEPARATOR . $basename;
        if (is_file($candidate) && is_readable($candidate)) {
            return $candidate;
        }
    }

    return '';
}

function bancointerboleto_find_latest_file_by_extension(array $directories, array $extensions)
{
    $latestPath = '';
    $latestTime = 0;

    foreach ($directories as $directory) {
        $directory = rtrim((string) $directory, DIRECTORY_SEPARATOR);
        if ($directory === '' || !is_dir($directory)) {
            continue;
        }

        $items = @scandir($directory);
        if (!is_array($items)) {
            continue;
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $candidate = $directory . DIRECTORY_SEPARATOR . $item;
            if (!is_file($candidate) || !is_readable($candidate)) {
                continue;
            }

            $extension = strtolower((string) pathinfo($candidate, PATHINFO_EXTENSION));
            if (!in_array($extension, $extensions, true)) {
                continue;
            }

            $mtime = (int) @filemtime($candidate);
            if ($mtime >= $latestTime) {
                $latestTime = $mtime;
                $latestPath = $candidate;
            }
        }
    }

    return $latestPath;
}

function bancointerboleto_resolve_managed_file_path($path, $kind = 'certificate')
{
    $path = trim((string) $path);
    $candidateDirectories = bancointerboleto_get_cert_candidate_directories();
    $extensions = $kind === 'private_key' ? ['key', 'pem'] : ['crt', 'cer', 'pem'];

    if ($path !== '' && is_file($path) && is_readable($path)) {
        return $path;
    }

    $normalized = str_replace(['\\', '/'], DIRECTORY_SEPARATOR, $path);
    $basename = basename($normalized);
    $relative = ltrim($normalized, DIRECTORY_SEPARATOR);

    if ($path !== '' && !bancointerboleto_is_absolute_path($normalized)) {
        $directCandidate = bancointerboleto_get_storage_path($relative);
        if (is_file($directCandidate) && is_readable($directCandidate)) {
            return $directCandidate;
        }
    }

    if ($basename !== '') {
        $matched = bancointerboleto_find_file_by_basename($candidateDirectories, $basename);
        if ($matched !== '') {
            return $matched;
        }
    }

    return bancointerboleto_find_latest_file_by_extension($candidateDirectories, $extensions);
}

function bancointerboleto_module_call($action, $request = [], $response = [], $processed = [])
{
    if (function_exists('logModuleCall')) {
        logModuleCall(BANCOINTERBOLETO_MODULE, $action, $request, $response, $processed);
    }
}

function bancointerboleto_ensure_schema()
{
    bancointerboleto_ensure_directories();

    if (!Capsule::schema()->hasTable(BANCOINTERBOLETO_TABLE)) {
        Capsule::schema()->create(BANCOINTERBOLETO_TABLE, function ($table) {
            $table->increments('id');
            $table->integer('invoice_id')->unique();
            $table->integer('userid')->nullable();
            $table->string('payment_method', 80)->nullable();
            $table->string('status', 60)->default('PENDING');
            $table->string('codigo_solicitacao', 120)->nullable();
            $table->string('codigo_cobranca', 120)->nullable();
            $table->string('nosso_numero', 120)->nullable();
            $table->string('seu_numero', 120)->nullable();
            $table->text('linha_digitavel')->nullable();
            $table->text('codigo_barras')->nullable();
            $table->string('pdf_path', 255)->nullable();
            $table->string('pdf_download_token', 80)->nullable();
            $table->text('payload_request')->nullable();
            $table->text('payload_response')->nullable();
            $table->text('last_webhook_payload')->nullable();
            $table->dateTime('last_sync_at')->nullable();
            $table->dateTime('paid_at')->nullable();
            $table->dateTime('created_at')->nullable();
            $table->dateTime('updated_at')->nullable();
        });
    } else {
        $columnDefinitions = [
            'userid' => function ($table) {
                $table->integer('userid')->nullable()->after('invoice_id');
            },
            'payment_method' => function ($table) {
                $table->string('payment_method', 80)->nullable()->after('userid');
            },
            'status' => function ($table) {
                $table->string('status', 60)->default('PENDING')->after('payment_method');
            },
            'codigo_solicitacao' => function ($table) {
                $table->string('codigo_solicitacao', 120)->nullable()->after('status');
            },
            'codigo_cobranca' => function ($table) {
                $table->string('codigo_cobranca', 120)->nullable()->after('codigo_solicitacao');
            },
            'nosso_numero' => function ($table) {
                $table->string('nosso_numero', 120)->nullable()->after('codigo_cobranca');
            },
            'seu_numero' => function ($table) {
                $table->string('seu_numero', 120)->nullable()->after('nosso_numero');
            },
            'linha_digitavel' => function ($table) {
                $table->text('linha_digitavel')->nullable()->after('seu_numero');
            },
            'codigo_barras' => function ($table) {
                $table->text('codigo_barras')->nullable()->after('linha_digitavel');
            },
            'pdf_path' => function ($table) {
                $table->string('pdf_path', 255)->nullable()->after('codigo_barras');
            },
            'pdf_download_token' => function ($table) {
                $table->string('pdf_download_token', 80)->nullable()->after('pdf_path');
            },
            'payload_request' => function ($table) {
                $table->text('payload_request')->nullable()->after('pdf_download_token');
            },
            'payload_response' => function ($table) {
                $table->text('payload_response')->nullable()->after('payload_request');
            },
            'last_webhook_payload' => function ($table) {
                $table->text('last_webhook_payload')->nullable()->after('payload_response');
            },
            'last_sync_at' => function ($table) {
                $table->dateTime('last_sync_at')->nullable()->after('last_webhook_payload');
            },
            'paid_at' => function ($table) {
                $table->dateTime('paid_at')->nullable()->after('last_sync_at');
            },
            'created_at' => function ($table) {
                $table->dateTime('created_at')->nullable()->after('paid_at');
            },
            'updated_at' => function ($table) {
                $table->dateTime('updated_at')->nullable()->after('created_at');
            },
        ];

        foreach ($columnDefinitions as $column => $callback) {
            if (!Capsule::schema()->hasColumn(BANCOINTERBOLETO_TABLE, $column)) {
                Capsule::schema()->table(BANCOINTERBOLETO_TABLE, $callback);
            }
        }
    }
}

function bancointerboleto_get_gateway_settings_from_db()
{
    $settings = [];

    try {
        $rows = Capsule::table('tblpaymentgateways')
            ->where('gateway', BANCOINTERBOLETO_MODULE)
            ->get();

        foreach ($rows as $row) {
            $settings[$row->setting] = $row->value;
        }
    } catch (\Exception $exception) {
        bancointerboleto_module_call('gateway_settings_from_db_error', [], ['error' => $exception->getMessage()]);
    }

    return $settings;
}

function bancointerboleto_upsert_gateway_setting($setting, $value)
{
    $query = Capsule::table('tblpaymentgateways')
        ->where('gateway', BANCOINTERBOLETO_MODULE)
        ->where('setting', $setting);

    if ($query->exists()) {
        $query->update(['value' => $value]);
    } else {
        Capsule::table('tblpaymentgateways')->insert([
            'gateway' => BANCOINTERBOLETO_MODULE,
            'setting' => $setting,
            'value' => $value,
        ]);
    }
}

function bancointerboleto_register_gateway_module()
{
    try {
        bancointerboleto_upsert_gateway_setting('name', 'Boleto/PIX');
        bancointerboleto_upsert_gateway_setting('type', 'Invoices');
    } catch (\Exception $exception) {
        bancointerboleto_module_call('gateway_register_error', [], ['error' => $exception->getMessage()]);
    }
}

function bancointerboleto_normalize_gateway_config(array $rawConfig = [])
{
    $daysAgenda = (int) bancointerboleto_clean_gateway_setting($rawConfig['daysAgenda'] ?? 30, 30);
    if ($daysAgenda < 1) {
        $daysAgenda = 30;
    }

    $lateFeePercent = bancointerboleto_normalize_percentage(
        bancointerboleto_clean_gateway_setting($rawConfig['lateFeePercent'] ?? 0, 0)
    );
    $monthlyInterestPercent = bancointerboleto_normalize_percentage(
        bancointerboleto_clean_gateway_setting($rawConfig['monthlyInterestPercent'] ?? 0, 0)
    );

    $certificatePathRaw = trim((string) ($rawConfig['certificatePath'] ?? ''));
    $privateKeyPathRaw = trim((string) ($rawConfig['privateKeyPath'] ?? ''));
    $certificatePath = bancointerboleto_resolve_managed_file_path($certificatePathRaw, 'certificate');
    $privateKeyPath = bancointerboleto_resolve_managed_file_path($privateKeyPathRaw, 'private_key');

    return [
        'active' => !empty($rawConfig['type']),
        'display_name' => $rawConfig['name'] ?? 'Boleto/PIX',
        'sandbox' => bancointerboleto_bool_setting($rawConfig['sandbox'] ?? false),
        'client_id' => trim((string) ($rawConfig['clientId'] ?? '')),
        'client_secret' => trim((string) ($rawConfig['clientSecret'] ?? '')),
        'certificate_path_raw' => $certificatePathRaw,
        'private_key_path_raw' => $privateKeyPathRaw,
        'certificate_path' => $certificatePath,
        'private_key_path' => $privateKeyPath,
        'key_passphrase' => (string) bancointerboleto_clean_gateway_setting($rawConfig['keyPassphrase'] ?? '', ''),
        'account_number' => trim((string) bancointerboleto_clean_gateway_setting($rawConfig['accountNumber'] ?? '', '')),
        'beneficiary_document' => preg_replace('/\D+/', '', (string) bancointerboleto_clean_gateway_setting($rawConfig['beneficiaryDocument'] ?? '', '')),
        'days_agenda' => $daysAgenda,
        'late_fee_percent' => $lateFeePercent,
        'monthly_interest_percent' => $monthlyInterestPercent,
        'issue_on_view' => bancointerboleto_bool_setting(bancointerboleto_clean_gateway_setting($rawConfig['issueOnView'] ?? 'on', 'on')),
        'attach_invoice_emails' => bancointerboleto_bool_setting(bancointerboleto_clean_gateway_setting($rawConfig['attachInvoiceEmails'] ?? 'on', 'on')),
        'legacy_fallback' => bancointerboleto_bool_setting(bancointerboleto_clean_gateway_setting($rawConfig['legacyFallback'] ?? 'on', 'on')),
        'webhook_token' => trim((string) ($rawConfig['webhookToken'] ?? $rawConfig['webhook_token'] ?? '')),
        'message_line_1' => trim((string) bancointerboleto_clean_gateway_setting($rawConfig['messageLine1'] ?? '', '')),
        'message_line_2' => trim((string) bancointerboleto_clean_gateway_setting($rawConfig['messageLine2'] ?? '', '')),
        'message_line_3' => trim((string) bancointerboleto_clean_gateway_setting($rawConfig['messageLine3'] ?? '', '')),
        'message_line_4' => trim((string) bancointerboleto_clean_gateway_setting($rawConfig['messageLine4'] ?? '', '')),
    ];
}

function bancointerboleto_get_gateway_config()
{
    bancointerboleto_register_gateway_module();

    $dbConfig = bancointerboleto_get_gateway_settings_from_db();
    $rawConfig = [];

    if (function_exists('getGatewayVariables')) {
        $rawConfig = getGatewayVariables(BANCOINTERBOLETO_MODULE);
    }

    // getGatewayVariables() pode vir incompleto em alguns cenarios do admin.
    // Mantemos DB como base para nao "sumir" campo salvo na tela de configuracao.
    $rawConfig = array_merge($dbConfig, is_array($rawConfig) ? $rawConfig : []);

    $config = bancointerboleto_normalize_gateway_config($rawConfig);

    if ($config['webhook_token'] === '') {
        $config['webhook_token'] = bancointerboleto_get_or_create_webhook_token();
    }

    if ($config['certificate_path'] !== '' && trim((string) ($rawConfig['certificatePath'] ?? '')) !== $config['certificate_path']) {
        bancointerboleto_upsert_gateway_setting('certificatePath', $config['certificate_path']);
    }

    if ($config['private_key_path'] !== '' && trim((string) ($rawConfig['privateKeyPath'] ?? '')) !== $config['private_key_path']) {
        bancointerboleto_upsert_gateway_setting('privateKeyPath', $config['private_key_path']);
    }

    return $config;
}

function bancointerboleto_validate_runtime_config(array $gateway)
{
    if (empty($gateway['client_id']) || empty($gateway['client_secret'])) {
        throw new \Exception('Client ID e Client Secret do Banco Inter nao estao configurados.');
    }

    if (empty($gateway['certificate_path']) || !is_readable($gateway['certificate_path'])) {
        throw new \Exception('O certificado do Banco Inter nao foi encontrado ou nao pode ser lido. Reenvie o certificado no gateway para atualizar o caminho salvo.');
    }

    if (empty($gateway['private_key_path']) || !is_readable($gateway['private_key_path'])) {
        throw new \Exception('A client key do Banco Inter nao foi encontrada ou nao pode ser lida. Reenvie a key no gateway para atualizar o caminho salvo.');
    }
}

function bancointerboleto_normalize_percentage($value)
{
    if (is_string($value)) {
        $value = trim($value);
        if ($value === '') {
            return 0.0;
        }
        $value = preg_replace('/[^0-9,.\-]/', '', $value);
        if (strpos($value, ',') !== false && strpos($value, '.') !== false) {
            $value = str_replace('.', '', $value);
            $value = str_replace(',', '.', $value);
        } elseif (strpos($value, ',') !== false) {
            $value = str_replace(',', '.', $value);
        }
    }

    $value = (float) $value;
    if ($value < 0) {
        $value = 0.0;
    }
    if ($value > 100) {
        $value = 100.0;
    }

    return round($value, 2);
}

function bancointerboleto_is_suspicious_gateway_blob($value)
{
    $value = trim((string) $value);
    if ($value === '') {
        return false;
    }

    return preg_match('/^[a-f0-9]{64,}$/i', $value) === 1;
}

function bancointerboleto_clean_gateway_setting($value, $default = '')
{
    if (bancointerboleto_is_suspicious_gateway_blob($value)) {
        return $default;
    }

    return is_string($value) ? trim($value) : $value;
}

function bancointerboleto_get_oauth_base_url(array $gateway)
{
    if (!empty($gateway['sandbox'])) {
        return 'https://cdpj-sandbox.partners.uatinter.co/oauth/v2';
    }

    return 'https://cdpj.partners.bancointer.com.br/oauth/v2';
}

function bancointerboleto_get_api_base_url(array $gateway)
{
    if (!empty($gateway['sandbox'])) {
        return 'https://cdpj-sandbox.partners.uatinter.co/cobranca/v3';
    }

    return 'https://cdpj.partners.bancointer.com.br/cobranca/v3';
}

function bancointerboleto_token_cache_path(array $gateway, $scope)
{
    $fingerprint = md5(implode('|', [
        $gateway['sandbox'] ? 'sandbox' : 'production',
        $gateway['client_id'],
        $scope,
    ]));

    return bancointerboleto_get_storage_path('tokens' . DIRECTORY_SEPARATOR . $fingerprint . '.json');
}

function bancointerboleto_http_request($url, $method, array $headers, $body, array $gateway)
{
    $responseHeaders = [];
    $curl = curl_init($url);

    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => strtoupper($method),
        CURLOPT_CONNECTTIMEOUT => 20,
        CURLOPT_TIMEOUT => 60,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_HEADERFUNCTION => function ($curlHandle, $header) use (&$responseHeaders) {
            $length = strlen($header);
            $parts = explode(':', $header, 2);
            if (count($parts) === 2) {
                $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
            }

            return $length;
        },
    ];

    if ($body !== null && $body !== '') {
        $options[CURLOPT_POSTFIELDS] = $body;
    }

    if (!empty($gateway['certificate_path'])) {
        $options[CURLOPT_SSLCERT] = $gateway['certificate_path'];
    }

    if (!empty($gateway['private_key_path'])) {
        $options[CURLOPT_SSLKEY] = $gateway['private_key_path'];
    }

    if (!empty($gateway['key_passphrase'])) {
        $options[CURLOPT_KEYPASSWD] = $gateway['key_passphrase'];
    }

    curl_setopt_array($curl, $options);
    $bodyResponse = curl_exec($curl);

    if ($bodyResponse === false) {
        $error = curl_error($curl);
        curl_close($curl);
        throw new \Exception('Falha ao comunicar com a API do Banco Inter: ' . $error);
    }

    $response = [
        'status' => (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE),
        'body' => $bodyResponse,
        'content_type' => (string) curl_getinfo($curl, CURLINFO_CONTENT_TYPE),
        'headers' => $responseHeaders,
    ];

    curl_close($curl);

    return $response;
}

function bancointerboleto_extract_error_message(array $response)
{
    $body = $response['body'] ?? '';
    $json = json_decode($body, true);

    if (is_array($json)) {
        if (!empty($json['violacoes']) && is_array($json['violacoes'])) {
            $messages = [];
            foreach ($json['violacoes'] as $violation) {
                if (is_array($violation)) {
                    $messages[] = implode(': ', array_filter([
                        $violation['razao'] ?? null,
                        $violation['propriedade'] ?? null,
                    ]));
                }
            }
            if ($messages) {
                return implode(' | ', array_filter($messages));
            }
        }

        if (!empty($json['errors']) && is_array($json['errors'])) {
            $messages = [];
            foreach ($json['errors'] as $error) {
                if (is_string($error) && trim($error) !== '') {
                    $messages[] = trim($error);
                } elseif (is_array($error)) {
                    $messages[] = implode(': ', array_filter([
                        $error['message'] ?? $error['detail'] ?? $error['title'] ?? $error['descricao'] ?? null,
                        $error['code'] ?? $error['codigo'] ?? null,
                    ]));
                }
            }
            if ($messages) {
                return implode(' | ', array_filter($messages));
            }
        }

        foreach (['message', 'mensagem', 'detail', 'descricao', 'title'] as $key) {
            if (!empty($json[$key]) && is_string($json[$key])) {
                return $json[$key];
            }
        }
    }

    $plainBody = trim(strip_tags((string) $body));
    if ($plainBody !== '') {
        return $plainBody;
    }

    $status = (int) ($response['status'] ?? 0);
    $contentType = trim((string) ($response['content_type'] ?? ''));
    $parts = ['API do Banco Inter retornou erro sem detalhes'];
    if ($status > 0) {
        $parts[] = 'HTTP ' . $status;
    }
    if ($contentType !== '') {
        $parts[] = $contentType;
    }

    return implode(' - ', $parts) . '.';
}

function bancointerboleto_request_access_token(array $gateway, $scope)
{
    bancointerboleto_validate_runtime_config($gateway);

    $cachePath = bancointerboleto_token_cache_path($gateway, $scope);
    if (is_file($cachePath)) {
        $cached = json_decode((string) @file_get_contents($cachePath), true);
        if (
            is_array($cached)
            && !empty($cached['access_token'])
            && !empty($cached['expires_at'])
            && (int) $cached['expires_at'] > (time() + 60)
        ) {
            return $cached['access_token'];
        }
    }

    $response = bancointerboleto_http_request(
        bancointerboleto_get_oauth_base_url($gateway) . '/token',
        'POST',
        [
            'Accept: application/json',
            'Content-Type: application/x-www-form-urlencoded',
        ],
        http_build_query([
            'client_id' => $gateway['client_id'],
            'client_secret' => $gateway['client_secret'],
            'grant_type' => 'client_credentials',
            'scope' => $scope,
        ]),
        $gateway
    );

    $parsed = json_decode($response['body'], true);
    bancointerboleto_module_call('oauth_token', ['scope' => $scope], $parsed ?: $response);

    if ($response['status'] >= 400 || empty($parsed['access_token'])) {
        $message = bancointerboleto_extract_error_message($response);

        if (stripos($message, 'client credentials') !== false || stripos($message, 'credentials were not valid') !== false) {
            $legacyGateway = bancointerboleto_get_legacy_inter_gateway_config();
            if ($legacyGateway) {
                bancointerboleto_module_call('oauth_token_legacy_retry', ['scope' => $scope], ['message' => $message]);

                $legacyResponse = bancointerboleto_http_request(
                    bancointerboleto_get_oauth_base_url($legacyGateway) . '/token',
                    'POST',
                    [
                        'Accept: application/json',
                        'Content-Type: application/x-www-form-urlencoded',
                    ],
                    http_build_query([
                        'client_id' => $legacyGateway['client_id'],
                        'client_secret' => $legacyGateway['client_secret'],
                        'grant_type' => 'client_credentials',
                        'scope' => $scope,
                    ]),
                    $legacyGateway
                );

                $legacyParsed = json_decode($legacyResponse['body'], true);
                bancointerboleto_module_call('oauth_token_legacy_result', ['scope' => $scope], $legacyParsed ?: $legacyResponse);

                if ($legacyResponse['status'] < 400 && !empty($legacyParsed['access_token'])) {
                    bancointerboleto_persist_runtime_gateway_config($legacyGateway);

                    @file_put_contents($cachePath, json_encode([
                        'access_token' => $legacyParsed['access_token'],
                        'expires_at' => time() + max(60, (int) ($legacyParsed['expires_in'] ?? 300)),
                    ]));

                    return $legacyParsed['access_token'];
                }
            }
        }

        throw new \Exception($message);
    }

    @file_put_contents($cachePath, json_encode([
        'access_token' => $parsed['access_token'],
        'expires_at' => time() + max(60, (int) ($parsed['expires_in'] ?? 300)),
    ]));

    return $parsed['access_token'];
}

function bancointerboleto_extract_legacy_config_value($content, $key)
{
    $pattern = "/'" . preg_quote($key, '/') . "'\\s*=>\\s*'([^']*)'/";
    if (preg_match($pattern, (string) $content, $matches)) {
        return (string) $matches[1];
    }

    return '';
}

function bancointerboleto_get_legacy_inter_gateway_config()
{
    $legacyConfigFile = dirname(__DIR__, 4) . DIRECTORY_SEPARATOR . 'BancoInter_Boleto.php';
    if (!is_file($legacyConfigFile) || !is_readable($legacyConfigFile)) {
        return null;
    }

    $content = (string) @file_get_contents($legacyConfigFile);
    if ($content === '') {
        return null;
    }

    $baseUrl = trim(bancointerboleto_extract_legacy_config_value($content, 'base_url'));
    $clientId = trim(bancointerboleto_extract_legacy_config_value($content, 'client_id'));
    $clientSecret = trim(bancointerboleto_extract_legacy_config_value($content, 'client_secret'));
    $certPath = trim(bancointerboleto_extract_legacy_config_value($content, 'cert_path'));
    $keyPath = trim(bancointerboleto_extract_legacy_config_value($content, 'key_path'));
    $keyPassphrase = (string) bancointerboleto_extract_legacy_config_value($content, 'key_passphrase');

    if ($clientId === '' || $clientSecret === '' || $certPath === '' || $keyPath === '') {
        return null;
    }

    $resolvedCertPath = bancointerboleto_resolve_managed_file_path($certPath, 'certificate');
    $resolvedKeyPath = bancointerboleto_resolve_managed_file_path($keyPath, 'private_key');
    if ($resolvedCertPath === '' || $resolvedKeyPath === '') {
        return null;
    }

    return [
        'active' => true,
        'display_name' => 'Boleto/PIX',
        'sandbox' => stripos($baseUrl, 'sandbox') !== false || stripos($baseUrl, 'uatinter') !== false,
        'client_id' => $clientId,
        'client_secret' => $clientSecret,
        'certificate_path' => $resolvedCertPath,
        'private_key_path' => $resolvedKeyPath,
        'key_passphrase' => $keyPassphrase,
        'account_number' => '',
        'beneficiary_document' => '',
        'days_agenda' => 30,
        'late_fee_percent' => 0.0,
        'monthly_interest_percent' => 0.0,
        'issue_on_view' => true,
        'attach_invoice_emails' => true,
        'legacy_fallback' => true,
        'webhook_token' => '',
        'message_line_1' => '',
        'message_line_2' => '',
        'message_line_3' => '',
        'message_line_4' => '',
    ];
}

function bancointerboleto_persist_runtime_gateway_config(array $gateway)
{
    bancointerboleto_upsert_gateway_setting('clientId', (string) ($gateway['client_id'] ?? ''));
    bancointerboleto_upsert_gateway_setting('clientSecret', (string) ($gateway['client_secret'] ?? ''));
    bancointerboleto_upsert_gateway_setting('certificatePath', (string) ($gateway['certificate_path'] ?? ''));
    bancointerboleto_upsert_gateway_setting('privateKeyPath', (string) ($gateway['private_key_path'] ?? ''));
    bancointerboleto_upsert_gateway_setting('sandbox', !empty($gateway['sandbox']) ? 'on' : '');
}

function bancointerboleto_api_request(array $gateway, $method, $path, $body = null, $scope = 'boleto-cobranca.read', $accept = 'application/json')
{
    $token = bancointerboleto_request_access_token($gateway, $scope);
    $headers = [
        'Accept: ' . $accept,
        'Authorization: Bearer ' . $token,
    ];

    $requestBody = null;
    if (is_array($body)) {
        $requestBody = json_encode($body);
        $headers[] = 'Content-Type: application/json';
    } elseif (is_string($body) && $body !== '') {
        $requestBody = $body;
    }

    $url = rtrim(bancointerboleto_get_api_base_url($gateway), '/') . '/' . ltrim($path, '/');
    $response = bancointerboleto_http_request($url, $method, $headers, $requestBody, $gateway);
    $decoded = json_decode($response['body'], true);

    bancointerboleto_module_call(
        'api_' . strtolower($method),
        ['url' => $url, 'body' => is_array($body) ? $body : $requestBody, 'scope' => $scope],
        $decoded ?: $response,
        ['status' => $response['status']]
    );

    if ($response['status'] >= 400) {
        throw new \Exception(bancointerboleto_extract_error_message($response));
    }

    $response['json'] = is_array($decoded) ? $decoded : null;

    return $response;
}

function bancointerboleto_get_webhook_scope()
{
    return 'boleto-cobranca.read boleto-cobranca.write';
}

function bancointerboleto_get_registered_webhook(array $gateway)
{
    $response = bancointerboleto_api_request(
        $gateway,
        'GET',
        'cobrancas/webhook',
        null,
        bancointerboleto_get_webhook_scope()
    );

    return $response['json'] ?: [];
}

function bancointerboleto_configure_registered_webhook(array $gateway, $webhookUrl = null)
{
    $webhookUrl = trim((string) ($webhookUrl ?: bancointerboleto_get_webhook_url($gateway)));
    if ($webhookUrl === '') {
        throw new \Exception('Nao foi possivel determinar a URL do webhook para cadastro no Banco Inter.');
    }

    $response = bancointerboleto_api_request(
        $gateway,
        'PUT',
        'cobrancas/webhook',
        ['webhookUrl' => $webhookUrl],
        bancointerboleto_get_webhook_scope()
    );

    return [
        'configured_url' => $webhookUrl,
        'response' => $response['json'] ?: [],
    ];
}

function bancointerboleto_delete_registered_webhook(array $gateway)
{
    $response = bancointerboleto_api_request(
        $gateway,
        'DELETE',
        'cobrancas/webhook',
        null,
        bancointerboleto_get_webhook_scope(),
        'application/problem+json'
    );

    return $response['json'] ?: [];
}

function bancointerboleto_data_get($payload, $path, $default = null)
{
    if (!is_array($payload)) {
        return $default;
    }

    $segments = explode('.', $path);
    $value = $payload;

    foreach ($segments as $segment) {
        if (!is_array($value) || !array_key_exists($segment, $value)) {
            return $default;
        }
        $value = $value[$segment];
    }

    return $value;
}

function bancointerboleto_first_non_empty(array $payload, array $paths, $default = null)
{
    foreach ($paths as $path) {
        $value = bancointerboleto_data_get($payload, $path);
        if ($value !== null && $value !== '') {
            return $value;
        }
    }

    return $default;
}

function bancointerboleto_extract_charge_fields(array $payload)
{
    if (!empty($payload['cobranca']) && is_array($payload['cobranca'])) {
        $payload = array_merge($payload['cobranca'], $payload);
    }

    if (!empty($payload['boleto']) && is_array($payload['boleto'])) {
        $payload = array_merge($payload['boleto'], $payload);
    }

    $status = bancointerboleto_first_non_empty($payload, [
        'situacao',
        'status',
        'boleto.situacao',
        'boleto.status',
    ], '');

    return [
        'codigo_solicitacao' => (string) bancointerboleto_first_non_empty($payload, ['codigoSolicitacao', 'codigo_solicitacao'], ''),
        'codigo_cobranca' => (string) bancointerboleto_first_non_empty($payload, ['codigoCobranca', 'codigo_cobranca'], ''),
        'nosso_numero' => (string) bancointerboleto_first_non_empty($payload, ['nossoNumero', 'nosso_numero'], ''),
        'seu_numero' => (string) bancointerboleto_first_non_empty($payload, ['seuNumero', 'seu_numero'], ''),
        'linha_digitavel' => (string) bancointerboleto_first_non_empty($payload, ['linhaDigitavel', 'linha_digitavel'], ''),
        'codigo_barras' => (string) bancointerboleto_first_non_empty($payload, ['codigoBarras', 'codigo_barras'], ''),
        'status' => strtoupper((string) $status),
        'paid_at' => (string) bancointerboleto_first_non_empty($payload, ['dataPagamento', 'dataRecebimento', 'dataCredito'], ''),
        'amount_paid' => (float) bancointerboleto_first_non_empty($payload, ['valorPago', 'valorRecebido', 'valorTotalRecebido', 'valorNominal'], 0),
        'raw' => $payload,
    ];
}

function bancointerboleto_get_invoice_context($invoiceId)
{
    $row = Capsule::table('tblinvoices as i')
        ->join('tblclients as c', 'c.id', '=', 'i.userid')
        ->select([
            'i.id as invoice_id',
            'i.userid',
            'i.status as invoice_status',
            'i.paymentmethod',
            'i.total',
            'i.duedate',
            'i.date',
            'c.firstname',
            'c.lastname',
            'c.companyname',
            'c.email',
            'c.phonenumber',
            'c.address1',
            'c.address2',
            'c.city',
            'c.state',
            'c.postcode',
            'c.country',
            'c.tax_id',
        ])
        ->where('i.id', (int) $invoiceId)
        ->first();

    if (!$row) {
        throw new \Exception('A fatura nao foi encontrada no WHMCS.');
    }

    return [
        'invoice_id' => (int) $row->invoice_id,
        'userid' => (int) $row->userid,
        'invoice_status' => (string) $row->invoice_status,
        'paymentmethod' => (string) $row->paymentmethod,
        'total' => (float) $row->total,
        'duedate' => (string) $row->duedate,
        'date' => (string) $row->date,
        'firstname' => (string) $row->firstname,
        'lastname' => (string) $row->lastname,
        'companyname' => (string) $row->companyname,
        'email' => (string) $row->email,
        'phonenumber' => (string) $row->phonenumber,
        'address1' => (string) $row->address1,
        'address2' => (string) $row->address2,
        'city' => (string) $row->city,
        'state' => (string) $row->state,
        'postcode' => (string) $row->postcode,
        'country' => (string) $row->country,
        'tax_id' => (string) $row->tax_id,
    ];
}

function bancointerboleto_resolve_client_document(array $invoice)
{
    $fromClient = preg_replace('/\D+/', '', (string) ($invoice['tax_id'] ?? ''));
    if (in_array(strlen($fromClient), [11, 14], true)) {
        return $fromClient;
    }

    $fields = Capsule::table('tblcustomfields as f')
        ->join('tblcustomfieldsvalues as v', 'v.fieldid', '=', 'f.id')
        ->where('f.type', 'client')
        ->where('v.relid', (int) $invoice['userid'])
        ->select(['f.fieldname', 'v.value'])
        ->get();

    foreach ($fields as $field) {
        $fieldName = strtolower((string) $field->fieldname);
        if (
            strpos($fieldName, 'cpf') !== false
            || strpos($fieldName, 'cnpj') !== false
            || strpos($fieldName, 'document') !== false
            || strpos($fieldName, 'documento') !== false
        ) {
            $digits = preg_replace('/\D+/', '', (string) $field->value);
            if (in_array(strlen($digits), [11, 14], true)) {
                return $digits;
            }
        }
    }

    return '';
}

function bancointerboleto_prepare_phone($phone)
{
    $digits = preg_replace('/\D+/', '', (string) $phone);

    if (strpos($digits, '55') === 0 && strlen($digits) >= 12) {
        $digits = substr($digits, 2);
    }

    if (strlen($digits) < 10) {
        return ['ddd' => '', 'telefone' => ''];
    }

    return [
        'ddd' => substr($digits, 0, 2),
        'telefone' => substr($digits, 2, 9),
    ];
}

function bancointerboleto_extract_address_number(array $invoice)
{
    foreach ([$invoice['address1'] ?? '', $invoice['address2'] ?? ''] as $value) {
        if (preg_match('/\b(\d+[A-Za-z\-]*)\b/', (string) $value, $matches)) {
            return $matches[1];
        }
    }

    return 'S/N';
}

function bancointerboleto_extract_neighborhood(array $invoice)
{
    $bairro = trim((string) ($invoice['address2'] ?? ''));
    if ($bairro !== '') {
        return $bairro;
    }

    return 'Centro';
}

function bancointerboleto_sanitize_inter_text($value)
{
    $text = trim((string) $value);
    if ($text === '') {
        return '';
    }

    $converted = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);
    if (is_string($converted) && $converted !== '') {
        $text = $converted;
    }

    $text = preg_replace('/[^A-Za-z0-9 .,\-\/]/', ' ', $text);
    $text = preg_replace('/\s+/', ' ', (string) $text);

    return trim((string) $text);
}

function bancointerboleto_normalize_template_name($value)
{
    $value = bancointerboleto_sanitize_inter_text($value);
    $value = strtolower($value);
    $value = preg_replace('/\s+/', ' ', (string) $value);

    return trim((string) $value);
}

function bancointerboleto_normalize_state($state)
{
    $state = strtoupper(trim((string) $state));
    if (strlen($state) <= 2) {
        return $state;
    }

    return substr($state, 0, 2);
}

function bancointerboleto_replace_placeholders($text, array $invoice)
{
    $replacements = [
        '{invoiceid}' => $invoice['invoice_id'],
        '{duedate}' => date('d/m/Y', strtotime($invoice['duedate'])),
        '{amount}' => number_format((float) $invoice['total'], 2, ',', '.'),
        '{firstname}' => $invoice['firstname'],
        '{lastname}' => $invoice['lastname'],
        '{companyname}' => $invoice['companyname'],
    ];

    return str_replace(array_keys($replacements), array_values($replacements), (string) $text);
}

function bancointerboleto_build_payer(array $invoice)
{
    $document = bancointerboleto_resolve_client_document($invoice);
    if ($document === '') {
        throw new \Exception('Nao foi possivel localizar CPF/CNPJ do cliente para emitir o boleto Banco Inter.');
    }

    $phone = bancointerboleto_prepare_phone($invoice['phonenumber'] ?? '');

    $payer = [
        'cpfCnpj' => $document,
        'tipoPessoa' => strlen($document) === 14 ? 'JURIDICA' : 'FISICA',
        'nome' => bancointerboleto_sanitize_inter_text(
            trim($invoice['companyname']) !== '' ? $invoice['companyname'] : trim($invoice['firstname'] . ' ' . $invoice['lastname'])
        ),
        'email' => $invoice['email'],
        'cep' => substr(preg_replace('/\D+/', '', (string) $invoice['postcode']), 0, 8),
        'cidade' => bancointerboleto_sanitize_inter_text($invoice['city']),
        'uf' => bancointerboleto_normalize_state($invoice['state']),
        'endereco' => bancointerboleto_sanitize_inter_text($invoice['address1']),
        'bairro' => bancointerboleto_sanitize_inter_text(bancointerboleto_extract_neighborhood($invoice)),
    ];

    if ($phone['ddd'] !== '') {
        $payer['ddd'] = $phone['ddd'];
    }

    if ($phone['telefone'] !== '') {
        $payer['telefone'] = $phone['telefone'];
    }

    $payer = array_filter($payer, function ($value) {
        return $value !== null && $value !== '';
    });

    $requiredFields = [
        'nome' => 'nome do cliente',
        'email' => 'email do cliente',
        'cep' => 'CEP do cliente',
        'cidade' => 'cidade do cliente',
        'uf' => 'UF do cliente',
        'endereco' => 'endereco do cliente',
        'bairro' => 'bairro do cliente',
    ];

    foreach ($requiredFields as $field => $label) {
        if (empty($payer[$field])) {
            throw new \Exception('Nao foi possivel emitir o boleto porque falta ' . $label . ' no cadastro do cliente.');
        }
    }

    if (!filter_var($payer['email'], FILTER_VALIDATE_EMAIL)) {
        throw new \Exception('Nao foi possivel emitir o boleto porque o email do cliente esta invalido.');
    }

    if (!in_array(strlen((string) $payer['cep']), [8], true)) {
        throw new \Exception('Nao foi possivel emitir o boleto porque o CEP do cliente esta invalido.');
    }

    if (!in_array(strlen((string) $document), [11, 14], true)) {
        throw new \Exception('Nao foi possivel emitir o boleto porque o CPF/CNPJ do cliente esta invalido.');
    }

    if (strlen((string) $payer['uf']) !== 2) {
        throw new \Exception('Nao foi possivel emitir o boleto porque a UF do cliente precisa ter 2 caracteres.');
    }

    return $payer;
}

function bancointerboleto_validate_charge_payload(array $payload)
{
    if (empty($payload['valorNominal']) || (float) $payload['valorNominal'] <= 0) {
        throw new \Exception('Nao foi possivel emitir o boleto porque o valor nominal da fatura esta invalido.');
    }

    if (empty($payload['dataVencimento']) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $payload['dataVencimento'])) {
        throw new \Exception('Nao foi possivel emitir o boleto porque a data de vencimento da fatura esta invalida.');
    }

    if (empty($payload['seuNumero'])) {
        throw new \Exception('Nao foi possivel emitir o boleto porque o identificador da fatura esta vazio.');
    }
}

function bancointerboleto_build_charge_payload(array $invoice, array $gateway)
{
    $dueDatePlusOne = date('Y-m-d', strtotime($invoice['duedate'] . ' +1 day'));
    $payload = [
        'seuNumero' => (string) $invoice['invoice_id'],
        'valorNominal' => number_format((float) $invoice['total'], 2, '.', ''),
        'dataVencimento' => $invoice['duedate'],
        'numDiasAgenda' => (int) $gateway['days_agenda'],
        'pagador' => bancointerboleto_build_payer($invoice),
        'multa' => [
            'codigoMulta' => (float) $gateway['late_fee_percent'] > 0 ? 'PERCENTUAL' : 'NAOTEMMULTA',
            'data' => (float) $gateway['late_fee_percent'] > 0 ? $dueDatePlusOne : '',
            'taxa' => (float) $gateway['late_fee_percent'] > 0 ? (float) $gateway['late_fee_percent'] : 0,
            'valor' => 0,
        ],
        'mora' => [
            'codigoMora' => (float) $gateway['monthly_interest_percent'] > 0 ? 'TAXAMENSAL' : 'ISENTO',
            'data' => (float) $gateway['monthly_interest_percent'] > 0 ? $dueDatePlusOne : '',
            'taxa' => (float) $gateway['monthly_interest_percent'] > 0 ? (float) $gateway['monthly_interest_percent'] : 0,
            'valor' => 0,
        ],
    ];

    $message = [];
    foreach ([1, 2, 3, 4] as $lineNumber) {
        $key = 'message_line_' . $lineNumber;
        if (!empty($gateway[$key])) {
            $message['linha' . $lineNumber] = bancointerboleto_replace_placeholders($gateway[$key], $invoice);
        }
    }

    if ($message) {
        $payload['mensagem'] = $message;
    }

    bancointerboleto_validate_charge_payload($payload);

    return $payload;
}

function bancointerboleto_get_boleto_record($invoiceId)
{
    bancointerboleto_ensure_schema();

    $row = Capsule::table(BANCOINTERBOLETO_TABLE)
        ->where('invoice_id', (int) $invoiceId)
        ->first();

    if (!$row) {
        return null;
    }

    return (array) $row;
}

function bancointerboleto_get_legacy_pdf_url($invoiceId)
{
    $systemUrl = bancointerboleto_get_system_url();
    if ($systemUrl === '') {
        return '';
    }

    try {
        $invoice = bancointerboleto_get_invoice_context($invoiceId);
    } catch (\Exception $exception) {
        bancointerboleto_module_call('legacy_pdf_url_error', ['invoice_id' => $invoiceId], ['error' => $exception->getMessage()]);
        return '';
    }

    $email = trim((string) ($invoice['email'] ?? ''));
    if ($email === '') {
        return '';
    }

    $token = base64_encode((int) $invoiceId . '|' . strtolower($email));

    return $systemUrl . '/BancoInter_Boleto.php?token=' . urlencode($token);
}

function bancointerboleto_normalize_digits($value)
{
    $digits = preg_replace('/\D+/', '', (string) $value);
    return is_string($digits) ? $digits : '';
}

function bancointerboleto_is_valid_iso_date($value)
{
    return preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $value) === 1;
}

function bancointerboleto_build_charge_lookup_paths(array $invoice)
{
    $referenceDate = '';
    foreach (['duedate', 'date'] as $field) {
        $candidate = trim((string) ($invoice[$field] ?? ''));
        if (bancointerboleto_is_valid_iso_date($candidate)) {
            $referenceDate = $candidate;
            break;
        }
    }

    if ($referenceDate === '') {
        return [];
    }

    try {
        $reference = new \DateTimeImmutable($referenceDate);
    } catch (\Throwable $exception) {
        return [];
    }

    $paths = [];
    foreach ([45, 180] as $days) {
        $params = [
            'dataInicial' => $reference->modify('-' . $days . ' days')->format('Y-m-d'),
            'dataFinal' => $reference->modify('+' . $days . ' days')->format('Y-m-d'),
            'tipoOrdenacao' => 'ASC',
            'itensPorPagina' => 100,
        ];

        foreach ([0, 1] as $page) {
            $params['paginaAtual'] = $page;
            $paths[] = '/cobrancas?' . http_build_query($params);
        }
    }

    return array_values(array_unique($paths));
}

function bancointerboleto_get_charge_items_from_payload(array $payload)
{
    foreach (['cobrancas', 'content', 'items'] as $key) {
        if (isset($payload[$key]) && is_array($payload[$key])) {
            return $payload[$key];
        }
    }

    if (function_exists('array_is_list')) {
        return array_is_list($payload) ? $payload : [];
    }

    return array_values($payload) === $payload ? $payload : [];
}

function bancointerboleto_find_charge_identifiers_in_payload(array $payload, array $record, array $invoice)
{
    $targetNossoNumero = bancointerboleto_normalize_digits((string) ($record['nosso_numero'] ?? ''));
    if ($targetNossoNumero === '') {
        return [];
    }

    $bestMatch = [];
    $bestScore = -1;

    foreach (bancointerboleto_get_charge_items_from_payload($payload) as $item) {
        if (!is_array($item)) {
            continue;
        }

        $itemNossoNumero = bancointerboleto_normalize_digits((string) bancointerboleto_first_non_empty($item, [
            'boleto.nossoNumero',
            'nossoNumero',
        ], ''));

        if ($itemNossoNumero === '' || $itemNossoNumero !== $targetNossoNumero) {
            continue;
        }

        $codigoSolicitacao = trim((string) bancointerboleto_first_non_empty($item, [
            'cobranca.codigoSolicitacao',
            'codigoSolicitacao',
        ], ''));
        $codigoCobranca = trim((string) bancointerboleto_first_non_empty($item, [
            'cobranca.codigoCobranca',
            'codigoCobranca',
        ], ''));

        if ($codigoSolicitacao === '' && $codigoCobranca === '') {
            continue;
        }

        $score = 100;
        $itemDueDate = trim((string) bancointerboleto_first_non_empty($item, [
            'cobranca.dataVencimento',
            'dataVencimento',
        ], ''));

        if ($itemDueDate !== '' && $itemDueDate === (string) ($invoice['duedate'] ?? '')) {
            $score += 10;
        }

        $itemValue = (float) bancointerboleto_first_non_empty($item, [
            'cobranca.valorNominal',
            'valorNominal',
        ], 0);
        if ((float) ($invoice['total'] ?? 0) > 0 && abs($itemValue - (float) $invoice['total']) < 0.01) {
            $score += 5;
        }

        if ($score <= $bestScore) {
            continue;
        }

        $bestScore = $score;
        $bestMatch = [
            'codigo_solicitacao' => $codigoSolicitacao,
            'codigo_cobranca' => $codigoCobranca,
        ];
    }

    return $bestMatch;
}

function bancointerboleto_resolve_charge_identifiers_from_nosso_numero(array $record, array $invoice, array $gateway)
{
    if (
        !empty($record['codigo_solicitacao'])
        || !empty($record['codigo_cobranca'])
        || empty($record['nosso_numero'])
    ) {
        return $record;
    }

    foreach (bancointerboleto_build_charge_lookup_paths($invoice) as $path) {
        try {
            $response = bancointerboleto_api_request($gateway, 'GET', $path, null, 'boleto-cobranca.read');
        } catch (\Exception $exception) {
            continue;
        }

        $payload = $response['json'] ?? [];
        if (!is_array($payload)) {
            continue;
        }

        $identifiers = bancointerboleto_find_charge_identifiers_in_payload($payload, $record, $invoice);
        if (!$identifiers) {
            continue;
        }

        $record = bancointerboleto_save_boleto_record((int) $record['invoice_id'], array_merge($identifiers, [
            'last_sync_at' => bancointerboleto_now(),
        ]));

        bancointerboleto_module_call('legacy_identifiers_resolved', [
            'invoice_id' => (int) $record['invoice_id'],
            'nosso_numero' => (string) ($record['nosso_numero'] ?? ''),
        ], $identifiers);

        return $record;
    }

    return $record;
}

function bancointerboleto_get_legacy_boleto_record($invoiceId, $migrated = false)
{
    if (!Capsule::schema()->hasTable('mmhospedagem_bancointer_boletos')) {
        return null;
    }

    $row = Capsule::table('mmhospedagem_bancointer_boletos')
        ->where('ID_Fatura_WHMCS', (int) $invoiceId)
        ->first();

    if (!$row) {
        return null;
    }

    $legacy = (array) $row;
    $status = strtoupper((string) ($legacy['Status_Transacao'] ?? 'EMABERTO'));
    $invoice = null;
    try {
        $invoice = bancointerboleto_get_invoice_context($invoiceId);
    } catch (\Exception $exception) {
        $invoice = null;
    }

    return [
        'invoice_id' => (int) $invoiceId,
        'userid' => $invoice ? (int) $invoice['userid'] : null,
        'payment_method' => $migrated ? BANCOINTERBOLETO_MODULE : 'mmhospedagem_bancointer_legacy',
        'status' => $status !== '' ? $status : 'EMABERTO',
        'codigo_solicitacao' => (string) ($legacy['codigoSolicitacao'] ?? $legacy['CodigoSolicitacao'] ?? ''),
        'codigo_cobranca' => (string) ($legacy['codigoCobranca'] ?? $legacy['CodigoCobranca'] ?? ''),
        'nosso_numero' => (string) ($legacy['Nosso_Numero'] ?? ''),
        'seu_numero' => (string) ($legacy['Seu_numero'] ?? $legacy['Seu_Numero'] ?? $invoiceId),
        'linha_digitavel' => (string) ($legacy['Linha_digitavel'] ?? ''),
        'codigo_barras' => (string) ($legacy['Codigo_Barra'] ?? ''),
        'pdf_path' => null,
        'pdf_download_token' => null,
        'payload_request' => null,
        'payload_response' => json_encode([
            'legacy_source' => 'mmhospedagem_bancointer_boletos',
            'migrated_from_legacy' => $migrated,
            'legacy_pdf_url' => bancointerboleto_get_legacy_pdf_url($invoiceId),
            'legacy_record' => $legacy,
        ]),
        'last_webhook_payload' => null,
        'last_sync_at' => bancointerboleto_now(),
        'paid_at' => in_array($status, ['PAGO', 'RECEBIDO', 'LIQUIDADO'], true) ? bancointerboleto_now() : null,
    ];
}

function bancointerboleto_import_legacy_boleto_record($invoiceId)
{
    return bancointerboleto_migrate_legacy_boleto_record($invoiceId);
}

function bancointerboleto_migrate_legacy_boleto_record($invoiceId, ?array $gateway = null, $syncAfter = true)
{
    $legacyRecord = bancointerboleto_get_legacy_boleto_record($invoiceId, true);
    if (!$legacyRecord) {
        return null;
    }

    $existing = bancointerboleto_get_boleto_record($invoiceId);
    if ($existing && ($existing['payment_method'] ?? '') !== 'mmhospedagem_bancointer_legacy') {
        return $existing;
    }

    $record = bancointerboleto_save_boleto_record($invoiceId, $legacyRecord);

    try {
        $invoice = bancointerboleto_get_invoice_context($invoiceId);
        $runtimeGateway = $gateway ?: bancointerboleto_get_gateway_config();

        if (!empty($runtimeGateway['active'])) {
            $record = bancointerboleto_resolve_charge_identifiers_from_nosso_numero($record, $invoice, $runtimeGateway);

            if ($syncAfter) {
                try {
                    $record = bancointerboleto_sync_boleto_record($record, $runtimeGateway);
                } catch (\Exception $exception) {
                    bancointerboleto_module_call('legacy_migration_sync_warning', ['invoice_id' => $invoiceId], ['error' => $exception->getMessage()]);
                }
            }
        }

        bancointerboleto_register_payment_from_charge($invoice, $record, [
            'status' => (string) ($record['status'] ?? ''),
            'paid_at' => (string) ($record['paid_at'] ?? ''),
            'amount_paid' => (float) $invoice['total'],
            'nosso_numero' => (string) ($record['nosso_numero'] ?? ''),
            'codigo_solicitacao' => (string) ($record['codigo_solicitacao'] ?? ''),
            'raw' => ['legacy_migration' => true],
        ], $runtimeGateway ?: bancointerboleto_get_default_gateway_config());
    } catch (\Exception $exception) {
        bancointerboleto_module_call('legacy_migration_warning', ['invoice_id' => $invoiceId], ['error' => $exception->getMessage()]);
    }

    return bancointerboleto_get_boleto_record($invoiceId) ?: $record;
}

function bancointerboleto_migrate_legacy_boletos(?array $gateway = null, $limit = 100)
{
    if (!Capsule::schema()->hasTable('mmhospedagem_bancointer_boletos')) {
        return [
            'processed' => 0,
            'migrated' => 0,
            'errors' => [],
        ];
    }

    bancointerboleto_ensure_schema();

    $rows = Capsule::table('mmhospedagem_bancointer_boletos as legacy')
        ->leftJoin(BANCOINTERBOLETO_TABLE . ' as current', 'current.invoice_id', '=', 'legacy.ID_Fatura_WHMCS')
        ->where(function ($query) {
            $query->whereNull('current.invoice_id')
                ->orWhere('current.payment_method', '=', 'mmhospedagem_bancointer_legacy');
        })
        ->select([
            'legacy.ID_Fatura_WHMCS as invoice_id',
        ])
        ->orderBy('legacy.ID_Fatura_WHMCS', 'asc')
        ->limit((int) $limit)
        ->get();

    $processed = 0;
    $migrated = 0;
    $errors = [];
    $runtimeGateway = $gateway ?: bancointerboleto_get_gateway_config();

    foreach ($rows as $row) {
        $processed++;
        try {
            $record = bancointerboleto_migrate_legacy_boleto_record((int) $row->invoice_id, $runtimeGateway, true);
            if ($record) {
                $migrated++;
            }
        } catch (\Exception $exception) {
            $errors[] = [
                'invoice_id' => (int) $row->invoice_id,
                'error' => $exception->getMessage(),
            ];
            bancointerboleto_module_call('legacy_migration_error', ['invoice_id' => (int) $row->invoice_id], ['error' => $exception->getMessage()]);
        }
    }

    return [
        'processed' => $processed,
        'migrated' => $migrated,
        'errors' => $errors,
    ];
}

function bancointerboleto_get_legacy_migration_stats()
{
    $stats = [
        'legacy_total' => 0,
        'pending_migration' => 0,
        'migrated_total' => 0,
    ];

    if (!Capsule::schema()->hasTable('mmhospedagem_bancointer_boletos')) {
        return $stats;
    }

    bancointerboleto_ensure_schema();

    $stats['legacy_total'] = (int) Capsule::table('mmhospedagem_bancointer_boletos')->count();
    $stats['pending_migration'] = (int) Capsule::table('mmhospedagem_bancointer_boletos as legacy')
        ->leftJoin(BANCOINTERBOLETO_TABLE . ' as current', 'current.invoice_id', '=', 'legacy.ID_Fatura_WHMCS')
        ->where(function ($query) {
            $query->whereNull('current.invoice_id')
                ->orWhere('current.payment_method', '=', 'mmhospedagem_bancointer_legacy');
        })
        ->count();
    $stats['migrated_total'] = max(0, $stats['legacy_total'] - $stats['pending_migration']);

    return $stats;
}

function bancointerboleto_save_boleto_record($invoiceId, array $data)
{
    bancointerboleto_ensure_schema();

    $existing = bancointerboleto_get_boleto_record($invoiceId);
    $payload = $data;
    $payload['invoice_id'] = (int) $invoiceId;
    $payload['updated_at'] = bancointerboleto_now();

    if ($existing) {
        Capsule::table(BANCOINTERBOLETO_TABLE)
            ->where('invoice_id', (int) $invoiceId)
            ->update($payload);
    } else {
        if (empty($payload['pdf_download_token'])) {
            $payload['pdf_download_token'] = bin2hex(random_bytes(20));
        }
        $payload['created_at'] = bancointerboleto_now();
        Capsule::table(BANCOINTERBOLETO_TABLE)->insert($payload);
    }

    return bancointerboleto_get_boleto_record($invoiceId);
}

function bancointerboleto_issue_boleto($invoiceId, ?array $gateway = null)
{
    $gateway = $gateway ?: bancointerboleto_get_gateway_config();
    bancointerboleto_validate_runtime_config($gateway);

    $invoice = bancointerboleto_get_invoice_context($invoiceId);
    if ($invoice['paymentmethod'] !== BANCOINTERBOLETO_MODULE) {
        throw new \Exception('A fatura nao usa o gateway Banco Inter Boleto.');
    }

    $existing = bancointerboleto_get_boleto_record($invoiceId);
    if ($existing && !empty($existing['codigo_solicitacao'])) {
        return $existing;
    }

    $payload = bancointerboleto_build_charge_payload($invoice, $gateway);

    try {
        $response = bancointerboleto_api_request(
            $gateway,
            'POST',
            '/cobrancas',
            $payload,
            'boleto-cobranca.write'
        );
    } catch (\Exception $exception) {
        $retryablePayload = $payload;
        $exceptionMessage = strtolower($exception->getMessage());

        if (strpos($exceptionMessage, 'multa') !== false || strpos($exceptionMessage, 'mora') !== false) {
            unset($retryablePayload['multa'], $retryablePayload['mora']);

            try {
                $response = bancointerboleto_api_request(
                    $gateway,
                    'POST',
                    '/cobrancas',
                    $retryablePayload,
                    'boleto-cobranca.write'
                );

                bancointerboleto_module_call('issue_boleto_retry_without_fees', [
                    'invoice_id' => $invoiceId,
                    'payload' => $retryablePayload,
                ], [
                    'warning' => $exception->getMessage(),
                ]);
            } catch (\Exception $retryException) {
                $exception = $retryException;
            }
        }

        if (!isset($response)) {
        bancointerboleto_module_call('issue_boleto_error', [
            'invoice_id' => $invoiceId,
            'payload' => $payload,
        ], [
            'error' => $exception->getMessage(),
        ]);

        throw $exception;
        }
    }

    $charge = bancointerboleto_extract_charge_fields($response['json'] ?: []);
    if (
        $charge['codigo_solicitacao'] === ''
        && $charge['nosso_numero'] === ''
        && $charge['linha_digitavel'] === ''
    ) {
        throw new \Exception('A API do Banco Inter nao retornou os dados esperados do boleto.');
    }

    $record = bancointerboleto_save_boleto_record($invoiceId, [
        'userid' => $invoice['userid'],
        'payment_method' => BANCOINTERBOLETO_MODULE,
        'status' => $charge['status'] !== '' ? $charge['status'] : 'EMABERTO',
        'codigo_solicitacao' => $charge['codigo_solicitacao'],
        'codigo_cobranca' => $charge['codigo_cobranca'],
        'nosso_numero' => $charge['nosso_numero'],
        'seu_numero' => $charge['seu_numero'] !== '' ? $charge['seu_numero'] : (string) $invoiceId,
        'linha_digitavel' => $charge['linha_digitavel'],
        'codigo_barras' => $charge['codigo_barras'],
        'payload_request' => json_encode($payload),
        'payload_response' => json_encode($response['json'] ?: ['body' => $response['body']]),
        'last_sync_at' => bancointerboleto_now(),
        'pdf_download_token' => $existing['pdf_download_token'] ?? null,
    ]);

    try {
        bancointerboleto_ensure_pdf_for_invoice($invoiceId, $gateway);
    } catch (\Exception $exception) {
        bancointerboleto_module_call('issue_pdf_warning', ['invoice_id' => $invoiceId], ['error' => $exception->getMessage()]);
    }

    if (empty($record['linha_digitavel']) && !empty($record['codigo_solicitacao'])) {
        try {
            $record = bancointerboleto_sync_boleto_record($record, $gateway);
        } catch (\Exception $exception) {
            bancointerboleto_module_call('issue_sync_warning', ['invoice_id' => $invoiceId], ['error' => $exception->getMessage()]);
        }
    }

    if (empty($record['pdf_path']) || !is_readable((string) $record['pdf_path'])) {
        try {
            bancointerboleto_ensure_pdf_for_invoice($invoiceId, $gateway);
            $record = bancointerboleto_get_boleto_record($invoiceId) ?: $record;
        } catch (\Exception $exception) {
            bancointerboleto_module_call('issue_pdf_retry_warning', ['invoice_id' => $invoiceId], ['error' => $exception->getMessage()]);
        }
    }

    return $record;
}

function bancointerboleto_fetch_charge_details(array $record, array $gateway)
{
    $invoice = bancointerboleto_get_invoice_context($record['invoice_id']);
    $record = bancointerboleto_resolve_charge_identifiers_from_nosso_numero($record, $invoice, $gateway);

    $identifiers = array_filter([
        $record['codigo_solicitacao'] ?? '',
        $record['codigo_cobranca'] ?? '',
    ]);

    $lastException = null;
    foreach ($identifiers as $identifier) {
        try {
            return bancointerboleto_api_request(
                $gateway,
                'GET',
                '/cobrancas/' . rawurlencode($identifier),
                null,
                'boleto-cobranca.read'
            );
        } catch (\Exception $exception) {
            $lastException = $exception;
        }
    }

    if ($lastException) {
        throw $lastException;
    }

    throw new \Exception('Nao foi possivel localizar um identificador valido da cobranca no Banco Inter.');
}

function bancointerboleto_charge_is_paid(array $charge)
{
    $paidStatuses = [
        'PAGO',
        'RECEBIDO',
        'LIQUIDADO',
    ];

    if (!empty($charge['status']) && in_array(strtoupper($charge['status']), $paidStatuses, true)) {
        return true;
    }

    return !empty($charge['paid_at']) && (float) $charge['amount_paid'] > 0;
}

function bancointerboleto_register_payment_from_charge(array $invoice, array $record, array $charge, array $gateway)
{
    if (!bancointerboleto_charge_is_paid($charge)) {
        return;
    }

    $transactionId = 'interboleto_' . ($charge['nosso_numero'] ?: $charge['codigo_solicitacao'] ?: $invoice['invoice_id']);
    $transactionExists = Capsule::table('tblaccounts')
        ->where('transid', $transactionId)
        ->exists();

    $amountPaid = (float) $charge['amount_paid'] > 0 ? (float) $charge['amount_paid'] : (float) $invoice['total'];
    $balance = bancointerboleto_get_invoice_balance((int) $invoice['invoice_id'], (float) $invoice['total']);

    if ($invoice['invoice_status'] === 'Paid' || $balance <= 0.00001) {
        bancointerboleto_module_call('payment_skip_invoice_already_paid', ['invoice_id' => $invoice['invoice_id'], 'transaction_id' => $transactionId], [
            'invoice_status' => $invoice['invoice_status'],
            'balance' => $balance,
            'charge_status' => $charge['status'],
        ]);

        bancointerboleto_save_boleto_record($invoice['invoice_id'], [
            'status' => $charge['status'] !== '' ? $charge['status'] : ($record['status'] ?? 'PAGO'),
            'paid_at' => $charge['paid_at'] !== '' ? $charge['paid_at'] : bancointerboleto_now(),
            'last_sync_at' => bancointerboleto_now(),
        ]);
        return;
    }

    $amount = min($amountPaid, $balance);
    if ($amount <= 0.00001) {
        bancointerboleto_module_call('payment_skip_zero_amount', ['invoice_id' => $invoice['invoice_id'], 'transaction_id' => $transactionId], [
            'amount_paid' => $amountPaid,
            'balance' => $balance,
            'charge_status' => $charge['status'],
        ]);
        return;
    }

    if (!$transactionExists) {
        checkCbInvoiceID((int) $invoice['invoice_id'], $gateway['display_name']);
        addInvoicePayment((int) $invoice['invoice_id'], $transactionId, $amount, 0, BANCOINTERBOLETO_MODULE);
        logTransaction($gateway['display_name'], [
            'charge' => $charge['raw'],
            'invoice_balance_before' => $balance,
            'amount_paid_by_inter' => $amountPaid,
            'amount_registered_in_whmcs' => $amount,
        ], 'Successful');
    }

    bancointerboleto_save_boleto_record($invoice['invoice_id'], [
        'status' => $charge['status'] !== '' ? $charge['status'] : ($record['status'] ?? 'PAGO'),
        'paid_at' => $charge['paid_at'] !== '' ? $charge['paid_at'] : bancointerboleto_now(),
        'last_sync_at' => bancointerboleto_now(),
    ]);
}

function bancointerboleto_sync_boleto_record(array $record, ?array $gateway = null)
{
    $gateway = $gateway ?: bancointerboleto_get_gateway_config();

    if (($record['payment_method'] ?? '') === 'mmhospedagem_bancointer_legacy') {
        return $record;
    }

    bancointerboleto_validate_runtime_config($gateway);

    $response = bancointerboleto_fetch_charge_details($record, $gateway);
    $charge = bancointerboleto_extract_charge_fields($response['json'] ?: []);

    $updated = bancointerboleto_save_boleto_record($record['invoice_id'], [
        'status' => $charge['status'] !== '' ? $charge['status'] : ($record['status'] ?? 'PENDING'),
        'codigo_solicitacao' => $charge['codigo_solicitacao'] !== '' ? $charge['codigo_solicitacao'] : ($record['codigo_solicitacao'] ?? null),
        'codigo_cobranca' => $charge['codigo_cobranca'] !== '' ? $charge['codigo_cobranca'] : ($record['codigo_cobranca'] ?? null),
        'nosso_numero' => $charge['nosso_numero'] !== '' ? $charge['nosso_numero'] : ($record['nosso_numero'] ?? null),
        'seu_numero' => $charge['seu_numero'] !== '' ? $charge['seu_numero'] : ($record['seu_numero'] ?? null),
        'linha_digitavel' => $charge['linha_digitavel'] !== '' ? $charge['linha_digitavel'] : ($record['linha_digitavel'] ?? null),
        'codigo_barras' => $charge['codigo_barras'] !== '' ? $charge['codigo_barras'] : ($record['codigo_barras'] ?? null),
        'payload_response' => json_encode($response['json'] ?: ['body' => $response['body']]),
        'last_sync_at' => bancointerboleto_now(),
        'paid_at' => $charge['paid_at'] !== '' ? $charge['paid_at'] : ($record['paid_at'] ?? null),
    ]);

    $invoice = bancointerboleto_get_invoice_context($record['invoice_id']);
    bancointerboleto_register_payment_from_charge($invoice, $updated, $charge, $gateway);

    return bancointerboleto_get_boleto_record($record['invoice_id']);
}

function bancointerboleto_get_invoice_balance($invoiceId, $fallbackTotal = 0.0)
{
    $response = [];
    if (function_exists('localAPI')) {
        $response = localAPI('GetInvoice', ['invoiceid' => (int) $invoiceId]);
    }

    if (!empty($response['result']) && strtolower((string) $response['result']) === 'success') {
        foreach (['balance', 'balanceformatted'] as $field) {
            if (isset($response[$field]) && is_scalar($response[$field])) {
                $rawValue = trim((string) $response[$field]);
                if ($rawValue !== '') {
                    $normalized = preg_replace('/[^0-9,.-]/', '', $rawValue);
                    if (substr_count($normalized, ',') === 1 && substr_count($normalized, '.') >= 1) {
                        $normalized = str_replace('.', '', $normalized);
                        $normalized = str_replace(',', '.', $normalized);
                    } elseif (substr_count($normalized, ',') === 1 && substr_count($normalized, '.') === 0) {
                        $normalized = str_replace(',', '.', $normalized);
                    } else {
                        $normalized = str_replace(',', '', $normalized);
                    }
                } else {
                    $normalized = '';
                }

                if ($normalized !== '' && is_numeric($normalized)) {
                    return max(0, round((float) $normalized, 2));
                }
            }
        }
    }

    $row = Capsule::table('tblaccounts')
        ->where('invoiceid', (int) $invoiceId)
        ->selectRaw('COALESCE(SUM(amountin - fees - amountout), 0) as paid_total')
        ->first();

    $paidTotal = $row ? (float) $row->paid_total : 0.0;
    return max(0, round(((float) $fallbackTotal) - $paidTotal, 2));
}

function bancointerboleto_run_reconciliation(?array $gateway = null, $limit = 30)
{
    bancointerboleto_ensure_schema();

    $gateway = $gateway ?: bancointerboleto_get_gateway_config();
    if (!$gateway['active']) {
        return ['processed' => 0, 'errors' => ['Gateway inativo']];
    }

    bancointerboleto_validate_runtime_config($gateway);

    $migration = bancointerboleto_migrate_legacy_boletos($gateway, max(10, (int) ceil(((int) $limit) / 2)));

    $rows = Capsule::table(BANCOINTERBOLETO_TABLE)
        ->whereNotIn('status', ['PAGO', 'RECEBIDO', 'LIQUIDADO'])
        ->orderBy('updated_at', 'asc')
        ->limit((int) $limit)
        ->get();

    $processed = 0;
    $errors = isset($migration['errors']) && is_array($migration['errors']) ? $migration['errors'] : [];

    foreach ($rows as $row) {
        try {
            bancointerboleto_sync_boleto_record((array) $row, $gateway);
            $processed++;
        } catch (\Exception $exception) {
            $errors[] = [
                'invoice_id' => (int) $row->invoice_id,
                'error' => $exception->getMessage(),
            ];
            bancointerboleto_module_call('cron_sync_error', ['invoice_id' => $row->invoice_id], ['error' => $exception->getMessage()]);
        }
    }

    return [
        'processed' => $processed + (int) ($migration['migrated'] ?? 0),
        'migrated' => (int) ($migration['migrated'] ?? 0),
        'errors' => $errors,
    ];
}

function bancointerboleto_extract_pdf_binary(array $response)
{
    $body = (string) ($response['body'] ?? '');
    $contentType = strtolower((string) ($response['content_type'] ?? ''));

    if (strpos($contentType, 'application/pdf') !== false && strpos($body, '%PDF') === 0) {
        return $body;
    }

    $json = json_decode($body, true);
    if (is_array($json)) {
        foreach (['pdf', 'arquivo', 'pdfBase64', 'base64', 'content'] as $key) {
            if (!empty($json[$key]) && is_string($json[$key])) {
                $decoded = base64_decode($json[$key], true);
                if ($decoded !== false && strpos($decoded, '%PDF') === 0) {
                    return $decoded;
                }
            }
        }
    }

    return '';
}

function bancointerboleto_ensure_pdf_for_invoice($invoiceId, ?array $gateway = null)
{
    $gateway = $gateway ?: bancointerboleto_get_gateway_config();
    bancointerboleto_validate_runtime_config($gateway);

    $record = bancointerboleto_get_boleto_record($invoiceId);
    if (!$record) {
        $record = bancointerboleto_issue_boleto($invoiceId, $gateway);
    }

    if (!empty($record['pdf_path']) && is_readable($record['pdf_path'])) {
        return $record['pdf_path'];
    }

    $identifiers = array_filter([
        $record['codigo_solicitacao'] ?? '',
        $record['codigo_cobranca'] ?? '',
    ]);

    $lastException = null;
    foreach ($identifiers as $identifier) {
        try {
            $response = bancointerboleto_api_request(
                $gateway,
                'GET',
                '/cobrancas/' . rawurlencode($identifier) . '/pdf',
                null,
                'boleto-cobranca.read',
                'application/pdf, application/json'
            );

            $binary = bancointerboleto_extract_pdf_binary($response);
            if ($binary === '') {
                throw new \Exception('A API retornou a cobranca, mas sem o PDF do boleto.');
            }

            $destination = bancointerboleto_get_storage_path('pdfs' . DIRECTORY_SEPARATOR . 'boleto-fatura-' . (int) $invoiceId . '.pdf');
            file_put_contents($destination, $binary);

            $record = bancointerboleto_save_boleto_record($invoiceId, [
                'pdf_path' => $destination,
                'last_sync_at' => bancointerboleto_now(),
            ]);

            return $record['pdf_path'];
        } catch (\Exception $exception) {
            $lastException = $exception;
        }
    }

    if ($lastException) {
        throw $lastException;
    }

    throw new \Exception('Nao foi possivel localizar o PDF da cobranca no Banco Inter.');
}

function bancointerboleto_prepare_email_attachment_file($invoiceId, $pdfPath)
{
    if (!$pdfPath || !is_readable($pdfPath)) {
        throw new \Exception('O PDF do boleto nao esta disponivel para anexo no email.');
    }

    $directory = bancointerboleto_get_storage_path('pdfs' . DIRECTORY_SEPARATOR . 'email');
    if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
        throw new \Exception('Nao foi possivel preparar a pasta de anexos de email do boleto.');
    }

    $destination = $directory . DIRECTORY_SEPARATOR . (int) $invoiceId . '.pdf';
    if (!copy($pdfPath, $destination)) {
        throw new \Exception('Nao foi possivel preparar o arquivo do boleto para anexo no email.');
    }

    return $destination;
}

function bancointerboleto_prepare_boleto_for_invoice($invoiceId, ?array $gateway = null, $allowIssue = true)
{
    $gateway = $gateway ?: bancointerboleto_get_gateway_config();
    $invoice = bancointerboleto_get_invoice_context($invoiceId);

    if ($invoice['paymentmethod'] !== BANCOINTERBOLETO_MODULE) {
        return [null, null];
    }

    $record = bancointerboleto_get_boleto_record($invoiceId);
    if (!$record && !empty($gateway['legacy_fallback'])) {
        $record = bancointerboleto_import_legacy_boleto_record($invoiceId);
    }

    if (!$record && $allowIssue && strtolower($invoice['invoice_status']) !== 'paid') {
        try {
            $record = bancointerboleto_issue_boleto($invoiceId, $gateway);
        } catch (\Exception $exception) {
            if (!empty($gateway['legacy_fallback'])) {
                $legacyRecord = bancointerboleto_import_legacy_boleto_record($invoiceId);
                if ($legacyRecord) {
                    bancointerboleto_module_call(
                        'issue_legacy_fallback',
                        ['invoice_id' => $invoiceId],
                        ['message' => $exception->getMessage()]
                    );
                    $record = $legacyRecord;
                } else {
                    throw $exception;
                }
            } else {
                throw $exception;
            }
        }
    } elseif ($record && empty($record['linha_digitavel']) && !empty($record['codigo_solicitacao'])) {
        $record = bancointerboleto_sync_boleto_record($record, $gateway);
    }

    if ($record && (empty($record['pdf_path']) || !is_readable((string) $record['pdf_path']))) {
        try {
            bancointerboleto_ensure_pdf_for_invoice($invoiceId, $gateway);
            $record = bancointerboleto_get_boleto_record($invoiceId) ?: $record;
        } catch (\Exception $exception) {
            bancointerboleto_module_call('prepare_pdf_warning', ['invoice_id' => $invoiceId], ['error' => $exception->getMessage()]);
        }
    }

    return [$invoice, $record];
}

function bancointerboleto_get_public_pdf_url($invoiceId, ?array $record = null)
{
    $record = $record ?: bancointerboleto_get_boleto_record($invoiceId);
    if (!$record) {
        return '';
    }

    if (($record['payment_method'] ?? '') === 'mmhospedagem_bancointer_legacy') {
        return bancointerboleto_get_legacy_pdf_url($invoiceId);
    }

    if (empty($record['pdf_download_token'])) {
        $record = bancointerboleto_save_boleto_record($invoiceId, [
            'pdf_download_token' => bin2hex(random_bytes(20)),
        ]);
    }

    $systemUrl = bancointerboleto_get_system_url();
    if ($systemUrl === '') {
        return '';
    }

    return $systemUrl . '/modules/gateways/bancointerboleto/download.php?invoiceid=' . (int) $invoiceId . '&token=' . urlencode($record['pdf_download_token']);
}

function bancointerboleto_render_payment_block(array $record, $plaintext = false)
{
    $line = trim((string) ($record['linha_digitavel'] ?? ''));
    $barcode = trim((string) ($record['codigo_barras'] ?? ''));
    $pdfUrl = bancointerboleto_get_public_pdf_url((int) $record['invoice_id'], $record);

    if ($plaintext) {
        $chunks = [];
        if ($line !== '') {
            $chunks[] = 'Linha digitavel: ' . $line;
        }
        if ($barcode !== '') {
            $chunks[] = 'Codigo de barras: ' . $barcode;
        }
        if ($pdfUrl !== '') {
            $chunks[] = 'PDF do boleto: ' . $pdfUrl;
        }

        return implode("\n", $chunks);
    }

    $html = '<div style="margin:16px 0;padding:16px;border:1px solid #d7dde5;border-radius:8px;background:#f7fafc;">';
    $html .= '<div style="font-size:16px;font-weight:700;color:#111827;margin-bottom:8px;">Pagamento via boleto Banco Inter</div>';

    if ($line !== '') {
        $html .= '<div style="margin-bottom:8px;color:#374151;">Linha digitavel:</div>';
        $html .= '<div style="font-size:16px;font-weight:700;color:#111827;word-break:break-word;">' . htmlspecialchars($line) . '</div>';
    }

    if ($pdfUrl !== '') {
        $html .= '<div style="margin-top:12px;">';
        $html .= '<a href="' . htmlspecialchars($pdfUrl) . '" target="_blank" rel="noopener" style="display:inline-block;padding:10px 16px;background:#f97316;color:#ffffff;text-decoration:none;border-radius:6px;font-weight:700;">Abrir boleto em PDF</a>';
        $html .= '</div>';
    }

    $html .= '</div>';

    return $html;
}

function bancointerboleto_prepare_email_payload($invoiceId, $plaintext = false, array $vars = [])
{
    $gateway = bancointerboleto_get_gateway_config();
    if (!$gateway['active']) {
        return [];
    }

    list($invoice, $record) = bancointerboleto_prepare_boleto_for_invoice($invoiceId, $gateway, !empty($gateway['issue_on_view']));
    if (!$invoice || !$record) {
        return [];
    }

    $pdfUrl = bancointerboleto_get_public_pdf_url($invoiceId, $record);
    $payload = [
        'bancointerboleto_linha_digitavel' => (string) ($record['linha_digitavel'] ?? ''),
        'bancointerboleto_codigo_barras' => (string) ($record['codigo_barras'] ?? ''),
        'bancointerboleto_pdf_url' => $pdfUrl,
        'bancointerboleto_boleto_url' => $pdfUrl,
        'bancointerboleto_payment_block' => bancointerboleto_render_payment_block($record, $plaintext),
    ];

    if (!empty($gateway['attach_invoice_emails'])) {
        try {
            $pdfPath = bancointerboleto_ensure_pdf_for_invoice($invoiceId, $gateway);
            if ($pdfPath && is_readable($pdfPath)) {
                $attachments = [];
                if (!empty($vars['attachments']) && is_array($vars['attachments'])) {
                    $attachments = $vars['attachments'];
                }

                $attachments[] = bancointerboleto_prepare_email_attachment_file($invoiceId, $pdfPath);

                $payload['attachments'] = $attachments;

                bancointerboleto_module_call('email_attachment_added', [
                    'invoice_id' => $invoiceId,
                    'filename' => (int) $invoiceId . '.pdf',
                ], [
                    'path' => end($attachments),
                    'source_path' => $pdfPath,
                ]);
            }
        } catch (\Exception $exception) {
            bancointerboleto_module_call('email_attachment_warning', ['invoice_id' => $invoiceId], ['error' => $exception->getMessage()]);
        }
    }

    return $payload;
}

function bancointerboleto_is_target_email_template($messageName)
{
    $normalizedMessageName = bancointerboleto_normalize_template_name($messageName);

    foreach (bancointerboleto_target_email_templates() as $templateName) {
        if ($normalizedMessageName === bancointerboleto_normalize_template_name($templateName)) {
            return true;
        }
    }

    return in_array($normalizedMessageName, [
        'fatura criada e disponivel',
        'fatura criada e disponivel para pagamento',
        'invoice created',
        'invoice modified',
    ], true);
}

function bancointerboleto_get_merge_field_descriptions()
{
    return [
        'bancointerboleto_linha_digitavel' => 'Linha digitavel do boleto Banco Inter',
        'bancointerboleto_codigo_barras' => 'Codigo de barras do boleto Banco Inter',
        'bancointerboleto_pdf_url' => 'Link publico do PDF do boleto Banco Inter',
        'bancointerboleto_boleto_url' => 'Link publico do PDF do boleto Banco Inter',
        'bancointerboleto_payment_block' => 'Bloco pronto com linha digitavel e link para o boleto Banco Inter',
    ];
}

function bancointerboleto_store_uploaded_file(array $file, $kind)
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new \Exception('Falha no upload do arquivo enviado.');
    }

    if (empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
        throw new \Exception('Arquivo temporario de upload invalido.');
    }

    $allowedExtensions = $kind === 'certificate'
        ? ['crt', 'cer', 'pem']
        : ['key', 'pem'];

    $extension = strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION));
    if (!in_array($extension, $allowedExtensions, true)) {
        throw new \Exception('Extensao de arquivo nao suportada para ' . $kind . '.');
    }

    $destination = bancointerboleto_get_storage_path(
        'certs' . DIRECTORY_SEPARATOR . $kind . '-' . date('YmdHis') . '-' . bin2hex(random_bytes(6)) . '.' . $extension
    );

    if (!move_uploaded_file($file['tmp_name'], $destination)) {
        throw new \Exception('Nao foi possivel gravar o arquivo enviado em disco.');
    }

    @chmod($destination, 0600);

    return $destination;
}

function bancointerboleto_delete_managed_file($path)
{
    $path = (string) $path;
    if ($path === '' || !is_file($path)) {
        return;
    }

    $storageRoot = realpath(bancointerboleto_get_storage_root());
    $target = realpath($path);

    if ($storageRoot && $target && strpos($target, $storageRoot) === 0) {
        @unlink($target);
    }
}

function bancointerboleto_extract_webhook_identifiers($payload)
{
    if (!is_array($payload)) {
        return [];
    }

    $items = [];
    $isList = array_keys($payload) === range(0, count($payload) - 1);

    if ($isList) {
        $items = $payload;
    } elseif (!empty($payload['cobrancas']) && is_array($payload['cobrancas'])) {
        $items = $payload['cobrancas'];
    } elseif (!empty($payload['data']) && is_array($payload['data']) && array_keys($payload['data']) === range(0, count($payload['data']) - 1)) {
        $items = $payload['data'];
    } else {
        $items = [$payload];
    }

    $identifiers = [];
    foreach ($items as $item) {
        if (!is_array($item)) {
            continue;
        }

        $charge = bancointerboleto_extract_charge_fields($item);
        $identifiers[] = [
            'codigo_solicitacao' => $charge['codigo_solicitacao'],
            'codigo_cobranca' => $charge['codigo_cobranca'],
            'nosso_numero' => $charge['nosso_numero'],
            'seu_numero' => $charge['seu_numero'],
            'status' => $charge['status'],
            'raw' => $item,
        ];
    }

    return $identifiers;
}

function bancointerboleto_find_boleto_by_identifiers(array $identifier)
{
    $query = Capsule::table(BANCOINTERBOLETO_TABLE);

    if (!empty($identifier['codigo_solicitacao'])) {
        $row = (clone $query)->where('codigo_solicitacao', $identifier['codigo_solicitacao'])->first();
        if ($row) {
            return (array) $row;
        }
    }

    if (!empty($identifier['codigo_cobranca'])) {
        $row = (clone $query)->where('codigo_cobranca', $identifier['codigo_cobranca'])->first();
        if ($row) {
            return (array) $row;
        }
    }

    if (!empty($identifier['nosso_numero'])) {
        $row = (clone $query)->where('nosso_numero', $identifier['nosso_numero'])->first();
        if ($row) {
            return (array) $row;
        }
    }

    if (!empty($identifier['seu_numero']) && ctype_digit((string) $identifier['seu_numero'])) {
        $row = (clone $query)->where('invoice_id', (int) $identifier['seu_numero'])->first();
        if ($row) {
            return (array) $row;
        }
    }

    return null;
}

function bancointerboleto_get_recent_boletos($limit = 20)
{
    bancointerboleto_ensure_schema();

    return Capsule::table(BANCOINTERBOLETO_TABLE . ' as b')
        ->leftJoin('tblclients as c', 'c.id', '=', 'b.userid')
        ->select([
            'b.*',
            Capsule::raw("TRIM(CONCAT(COALESCE(c.firstname, ''), ' ', COALESCE(c.lastname, ''))) as client_name"),
            'c.companyname as company_name',
        ])
        ->orderBy('updated_at', 'desc')
        ->limit((int) $limit)
        ->get();
}

function bancointerboleto_get_suggested_email_markup()
{
    return implode("\n", [
        '<p>Segue abaixo os dados do boleto do Banco Inter para esta fatura:</p>',
        '<p>{$bancointerboleto_payment_block}</p>',
        '<p>Se preferir, use os campos individuais:</p>',
        '<ul>',
        '<li>Linha digitavel: {$bancointerboleto_linha_digitavel}</li>',
        '<li>Link do boleto em PDF: {$bancointerboleto_pdf_url}</li>',
        '</ul>',
    ]);
}
