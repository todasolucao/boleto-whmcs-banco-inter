# Banco Inter Boleto para WHMCS

Modulo de boleto para WHMCS com integracao Banco Inter, emissao automatica, webhook de conciliacao, linha digitavel, PDF do boleto e suporte a anexo em emails de fatura.

## Estrutura

Copie o conteudo deste repositório para a raiz da instalacao do WHMCS preservando os caminhos:

- `includes/hooks/bancointerboleto_hooks.php`
- `modules/addons/bancointerboleto_manager/`
- `modules/gateways/bancointerboleto.php`
- `modules/gateways/bancointerboleto/`
- `modules/gateways/callback/bancointerboleto.php`

## Configuracao

1. Ative o gateway `Banco Inter - Boleto` em `Setup > Payments > Payment Gateways`.
2. Informe `Client ID`, `Client Secret`, certificado e client key da sua propria conta Banco Inter.
3. Configure o webhook exibido pelo modulo no portal do Banco Inter.
4. Opcionalmente habilite o cron dedicado para conciliacao complementar.

## Git

Este repositório nao inclui certificados, client keys, logs, PDFs ou outros artefatos locais. O diretório `modules/gateways/bancointerboleto/storage/` permanece versionado apenas com arquivos sentinela para manter a estrutura.
