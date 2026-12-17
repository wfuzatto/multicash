# Espelho e publicação

O repositório [wfuzatto/multicash](https://github.com/wfuzatto/multicash) contém o código e a documentação. A branch `main` executa os testes e publica na Locaweb pelo workflow `.github/workflows/publish.yml`. Pull requests executam somente os testes.

## Configuração no GitHub

Em Settings → Secrets and variables → Actions, configure os nomes abaixo. Nunca grave senhas no código, em arquivos versionados ou em mensagens.

| Nome | Tipo | Valor esperado |
| --- | --- | --- |
| `LOCAWEB_FTP_HOST` | Secret ou variável | Host FTP informado pela hospedagem, sem protocolo. |
| `LOCAWEB_FTP_USERNAME` | Secret | Usuário FTP. |
| `LOCAWEB_FTP_PASSWORD` | Secret | Senha FTP. |
| `LOCAWEB_FTP_DIR` | Secret ou variável | Pasta exclusiva do Cashplus, relativa à raiz de login FTP. Exemplo `/public_html/cashplus`. |
| `LOCAWEB_SITE_URL` | Secret ou variável | URL HTTPS pública correspondente à pasta FTP. Exemplo `https://exemplo.com.br/cashplus/`. |
| `LOCAWEB_FTP_PORT` | Variável opcional | Porta FTPS explícita. O padrão é 21. |
| `LOCAWEB_ALLOW_FTP_ROOT` | Variável opcional | Use `true` somente se a raiz do login FTP for exclusiva desta aplicação e `LOCAWEB_FTP_DIR` for `/`. |
| `LOCAWEB_SETUP_TOKEN` | Secret temporário | Token aleatório de 32 a 128 bytes para criar o primeiro administrador pela web. |

Se os Secrets existentes tiverem outros nomes, ajuste os nomes em Settings ou no workflow. O GitHub não exibe os valores após o cadastro. O workflow recebe somente os Secrets explicitamente configurados na etapa de publicação.

## Primeira publicação

1. Confirme no painel da hospedagem o host, a pasta de destino e o suporte a FTPS explícito. A pasta indicada deve existir e ser exclusiva do Cashplus.
2. Configure os Secrets e a URL HTTPS. Gere um token aleatório forte para `LOCAWEB_SETUP_TOKEN` e guarde-o temporariamente em local seguro.
3. Execute o workflow na branch `main` ou envie uma alteração. Os testes precisam passar antes do upload.
4. Acesse a URL HTTPS e informe o token para criar o administrador. O servidor verifica o hash e remove o arquivo de configuração após a criação.
5. Remova `LOCAWEB_SETUP_TOKEN` dos Secrets após o primeiro acesso. Caso o token ainda tenha sido usado em outra publicação, remova também `storage/setup-token.sha256` pelo painel da hospedagem.
6. Configure a tarefa recorrente do worker na hospedagem, usando o caminho do PHP e da aplicação fornecidos pelo provedor. Configure SMTP, WhatsApp e o PMS no painel.

O servidor precisa de PHP 8.2 ou superior com PDO SQLite, mbstring, sodium, OpenSSL e cURL. A pasta `storage/` precisa permitir gravação pelo PHP e ter acesso HTTP negado. O workflow verifica a página e a proteção de arquivos privados por HTTPS após o upload.

## Comportamento e limites

- O deploy exige TLS e valida o certificado. Não há fallback para FTP sem criptografia.
- O workflow envia somente arquivos versionados permitidos da aplicação. Banco, sessões, chaves e dados de `storage/` ficam no servidor. A única exceção versionada é `storage/.htaccess`.
- Cada arquivo é enviado com nome temporário e renomeado no servidor. Uma falha intermediária pode deixar uma versão parcialmente publicada. Faça backup antes de mudanças importantes.
- Arquivos antigos removidos do Git não são apagados automaticamente do servidor. Revise e remova apenas arquivos obsoletos conhecidos após o backup.
- A validação evita publicar uma execução antiga depois de uma atualização mais recente da `main`.
- O token de configuração só funciona em HTTPS e antes de existir o primeiro administrador. O acesso local do XAMPP continua disponível em localhost.

Referência da hospedagem [FTPS na Locaweb](https://www.locaweb.com.br/ajuda/wiki/ftp-ftps-windows-2012/).
