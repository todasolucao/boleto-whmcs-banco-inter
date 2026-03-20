<?php

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

function bancointerboleto_manager_config()
{
    return [
        'name' => 'Banco Inter Boleto Manager',
        'description' => 'Modulo legado. As operacoes agora ficam centralizadas em Payment Gateways > Banco Inter Boleto.',
        'version' => '1.0.1',
        'author' => 'Contributors',
        'language' => 'portuguese-br',
    ];
}

function bancointerboleto_manager_activate()
{
    return [
        'status' => 'success',
        'description' => 'As ferramentas do modulo foram movidas para Payment Gateways > Banco Inter Boleto.',
    ];
}

function bancointerboleto_manager_deactivate()
{
    return [
        'status' => 'success',
        'description' => 'Addon legado desativado.',
    ];
}

function bancointerboleto_manager_output($vars)
{
    if (!headers_sent()) {
        header('Location: configgateways.php');
        exit;
    }

    echo '<div class="alert alert-info">As ferramentas do Banco Inter Boleto foram movidas para <strong>Payment Gateways</strong>. <a href="configgateways.php">Abrir agora</a>.</div>';
}
