# Multicash

Este projeto usa PHP 8.2+, PDO MySQL e interface em português brasileiro. SQLite é mantido para instalações legadas e migração.

## Protocolo de trabalho

1. Leia este arquivo, `docs/OBJETIVO.md` e `docs/MEMORIA_TECNICA.md` antes de alterar o projeto.
2. Preserve as funcionalidades existentes e mantenha dados e segredos fora do Git.
3. Execute `php tests/run.php`, `php tests/http.php` e valide a sintaxe dos arquivos PHP alterados.
4. Atualize a memória técnica e a documentação de uso ao concluir mudanças.
5. Incorpore novas instruções do usuário ao objetivo em `docs/OBJETIVO.md` e continue o trabalho em andamento.
6. Após validar alterações, sincronize o código e a documentação com `https://github.com/wfuzatto/multicash`. Preserve arquivos remotos de configuração e nunca envie dados, senhas, tokens ou a pasta `storage/` além de `storage/.htaccess`.
7. Confira o resultado da publicação na Locaweb pelo workflow do GitHub Actions. Se faltar configuração ou acesso, registre a pendência sem expor segredos.
8. Continue os itens executáveis do objetivo até cumprir os critérios de conclusão. Atualize o estado e as evidências em `docs/OBJETIVO.md`. Só declare conclusão após validar a publicação e os fluxos operacionais disponíveis.

## Estrutura

- `index.php` e `assets/` servem a interface.
- `app/` contém persistência, regras de negócio e componentes internos.
- `storage/` contém dados locais e deve permanecer protegido por configuração do servidor.
- `tests/` contém testes automatizados sem dependências externas.
