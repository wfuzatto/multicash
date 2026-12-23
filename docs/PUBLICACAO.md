# Espelho e publicação

O repositório [wfuzatto/multicash](https://github.com/wfuzatto/multicash) contém código e documentação. A branch `main` executa testes e publica pela rotina `.github/workflows/publish.yml`. Pull requests executam somente testes.

## Secrets existentes

O workflow usa Secrets e variáveis cadastrados em Settings → Secrets and variables → Actions.

| Configuração | Uso |
| --- | --- |
| `FTP_SERVER` | Host da hospedagem, sem protocolo. |
| `FTP_USERNAME` | Usuário FTP. |
| `FTP_PASSWORD` | Senha FTP. |
| `CASHPLUS_FTP_PATH` | Variável do GitHub Actions com a pasta de publicação. O padrão é `public_html`, relativa ao login FTP. Com `/` inicial, o caminho parte da raiz FTP. |
| `LOCAWEB_ROUTE_URL` | Variável com a URL pública que deve corresponder à pasta FTP. O padrão é o endereço temporário do Multicash. |
| `FTP_PATH` | Secret usado nas versões anteriores. O workflow atual usa `CASHPLUS_FTP_PATH`. |
| `FTP_PORT` | Porta, com padrão 21. |
| `FTP_PROTOCOL` | O workflow define `ftp` para seguir o modo usado no ZapAPI. O script também aceita `ftps` explícito. |

Não copie os valores para o código ou para mensagens. O modo FTP simples transmite credenciais e arquivos sem criptografia. Restrinja o acesso aos Secrets e ao servidor. Para usar FTPS explícito, altere `FTP_PROTOCOL` no workflow para `ftps`, que exige validação do certificado.

## Falha de DNS do servidor

O código cURL 6 indica que o executor não resolveu `FTP_SERVER`. Na Central do Cliente Locaweb, abra a hospedagem, clique em **Administrar** e depois em **Arquivos e FTP**. Confira o host principal ou alternativo conforme o apontamento DNS, atualize o Secret `FTP_SERVER` no GitHub e execute novamente o workflow em Actions. A Locaweb descreve os campos no [guia de acesso FTP](https://www.locaweb.com.br/ajuda/wiki/como-ver-os-dados-de-acesso-ao-ftp-hospedagem-de-sites/).

A URL temporária do site, quando disponível em HTTPS, pode ser usada em `LOCAWEB_SITE_URL`. O Secret `FTP_SERVER` deve conter o host FTP fornecido pela hospedagem, sem `https://` e sem caminho.

O cURL 64 indica falha no nível de TLS solicitado quando o modo FTPS está ativo. O workflow atual usa FTP simples.

O cURL 9 indica recusa do diretório. A rotina preserva a raiz absoluta indicada por `/` e tenta criar pastas ausentes no caminho configurado. O usuário FTP precisa ter permissão de leitura e escrita nessa pasta.

## Verificação e configuração inicial

- `LOCAWEB_SITE_URL` pode ser configurada como Secret ou variável com a URL HTTPS pública. Com ela, o workflow verifica a página e a proteção de arquivos privados. Sem ela, os arquivos são conferidos por SHA-256 via FTP e a verificação HTTPS fica pendente.
- A publicação FTP foi confirmada no [run 50114936046](https://github.com/wfuzatto/multicash/actions/runs/50114936046). Configure a URL pública para incluir a verificação HTTPS nas próximas execuções.
- `LOCAWEB_SETUP_TOKEN` é um Secret temporário de 32 a 128 bytes aleatórios para criar o primeiro administrador pela web. Após o cadastro, remova o Secret. O servidor remove o arquivo de hash ao concluir o cadastro.
- Na arquitetura multitenant, abra `?page=platform_setup` para criar o administrador central com esse token. Em seguida, use `?page=platform` para configurar a URL pública, editar planos e aprovar os cadastros. O administrador de cada empresa é criado no cadastro e entra com e-mail e senha após a aprovação.
- A pasta FTP é criada quando ausente e o usuário possui permissão. Se contiver outro site, a publicação é interrompida. A raiz do login pode ser usada quando estiver vazia ou contiver o próprio Multicash.
- A hospedagem precisa de PHP 8.2 ou superior com PDO SQLite, mbstring, sodium, OpenSSL e cURL. O PHP precisa gravar em `storage/`, protegida de acesso HTTP.
- Configure o worker recorrente com o caminho de PHP fornecido pela hospedagem. Configure os canais de envio e o PMS no painel.
- Verifique a gravação em `storage/` e `storage/tenants/`, a proteção HTTP desse diretório e o backup dos bancos e chaves de todos os hotéis. O worker percorre apenas hotéis ativos.

## Limites da publicação

O workflow envia somente arquivos versionados permitidos. Banco, sessões e segredos de `storage/` permanecem no servidor. A única exceção versionada é `storage/.htaccess`.

Cada arquivo é enviado com nome temporário, renomeado e conferido por SHA-256. Uma falha intermediária pode deixar uma versão parcialmente publicada. Faça backup antes de mudanças importantes. Arquivos removidos do Git não são apagados automaticamente do servidor. Revise arquivos obsoletos após o backup.

Antes de enviar a aplicação, o workflow grava um pequeno arquivo aleatório na pasta escolhida, confere seu conteúdo pela URL pública e o remove. Se a correspondência falhar, o envio da aplicação é interrompido. Depois do envio, o site e a proteção de arquivos privados são verificados pela URL de roteamento. A URL HTTP serve apenas para verificar o mapeamento. Configure `LOCAWEB_SITE_URL` com HTTPS válido para verificar também a conexão segura.

O workflow **Diagnosticar destino FTP Multicash** inspeciona a pasta e os índices sem alterar arquivos. Ele pode ser executado em Actions. O envio anterior foi para `/home/<login FTP>`, conforme a comparação feita na inspeção. A pasta `public_html` estava acessível na raiz FTP. A URL temporária respondeu 403 na raiz e 404 em `index.php` antes da correção. Arquivos enviados à pasta pessoal permanecem lá até revisão e limpeza manual após backup.

A validação evita publicar uma execução antiga depois de uma atualização mais recente da `main`. O token de configuração só funciona em HTTPS e antes de existir o primeiro administrador.
