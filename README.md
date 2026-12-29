# GouveaTech DevTools MCP (`gouveatech/devtools-mcp`)

Servidor **MCP (Model Context Protocol)** mínimo, independente e **somente leitura** em PHP (`>=8.1 <8.6`), projetado para permitir que agentes de inteligência artificial consultem metadados, dependências, módulos, rotas e comandos de desenvolvimento de projetos do ecossistema **GouveaTech**.

> **Status:** P1 implementada e validada localmente (Onda 3 — missão `GT-FRAMEWORK-103`). Operações de escrita, mutação de arquivos, criação de código e execução de comandos estão **desabilitadas** na P1.

## Arquitetura

- **Zero dependências externas de runtime:** utiliza apenas PHP `>=8.1`, `ext-json` e `ext-tokenizer`.
- **Transporte local `stdio`:** lê e escreve mensagens JSON-RPC 2.0 delimitadas por linha em UTF-8 (`STDIN`/`STDOUT`). Logs/erros nunca poluem `STDOUT`.
- **Protocolo MCP (`src/Protocol/McpServer.php`):** negociação de versão (`2025-06-18`, `2025-03-26`, `2024-11-05`; padrão `2025-03-26`), `initialize`, `notifications/initialized`, `ping`, `tools/list` (com `annotations` `readOnlyHint: true`, `destructiveHint: false`, `idempotentHint: true`, `openWorldHint: false`) e `tools/call`.
- **Limites de segurança (`src/Security/WorkspaceBoundary.php`):**
  - Restringe todas as leituras ao `--project-root` (via `realpath()`).
  - Rejeita `..`, caminhos absolutos, bytes nulos e symlinks externos.
  - Bloqueia arquivos sensíveis (`.env`, `.env.*` exceto `.env.example`, `*.key`, `*.pem`, `*.jks`, `*.p12`, `*.pfx`, `auth.json`, `.git`, `.gt-agentes`, `id_rsa*`, `id_ed25519*`).
  - Limita tamanho de mensagem (`256 KiB`), tamanho de arquivo (`512 KiB`), quantidade de itens varridos (`2.000`) e profundidade (`8`).
- **Inspeção estática sem execução (`src/Inspector/StaticRouteInspector.php`):** usa `token_get_all()` para extrair rotas e service providers sem `require`, `include` ou `eval`.

## Ferramentas MCP disponíveis (P1)

| Ferramenta | Descrição | Parâmetros opcionais |
|---|---|---|
| `project_info` | Metadados de `composer.json`, restrição e runtime PHP, PSR-4, arquivos de QA/CI e pacotes `gouveatech/*`. | nenhum |
| `list_dependencies` | Combina `composer.json` com versões exatas de `composer.lock`. | `scope` (`all\|require\|require-dev`), `vendor`, `only_gouveatech` (`bool`) |
| `list_modules` | Diretórios estruturais, módulos sob `app/` e `src/`, nomes de configs em `config/`, providers e pacotes `gouveatech/*`. | `max_depth` (`1..4`, padrão `2`) |
| `list_routes` | Rotas declaradas em `routes/*.php` (inclusive loops `foreach` no padrão do `starter-kit-web`). | `method`, `path_prefix`, `file` |
| `list_dev_commands` | Lista scripts de `composer.json`, `scripts/*.php` e `bin/*` sem executá-los (`executionEnabled: false`). | `source` (`all\|composer\|scripts\|bin`) |

## Instalação local

```bash
composer install --no-interaction
```

## Execução e configuração em clientes MCP

Via linha de comando:

```bash
php bin/gouveatech-mcp --project-root=/caminho/para/o/projeto
```

Alternativamente, defina a variável de ambiente `GOUVEATECH_MCP_PROJECT_ROOT`.

Exemplo de entrada em configuração de cliente MCP compatível com `stdio`:

```json
{
  "mcpServers": {
    "gouveatech-devtools": {
      "command": "php",
      "args": [
        "C:/xampp/htdocs/gouveatech-devtools-mcp/bin/gouveatech-mcp",
        "--project-root=C:/xampp/htdocs/gouveatech-starter-kit-web"
      ]
    }
  }
}
```

## Exemplos de chamadas JSON-RPC 2.0

```json
{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-03-26","capabilities":{},"clientInfo":{"name":"cliente","version":"1.0.0"}}}
{"jsonrpc":"2.0","method":"notifications/initialized"}
{"jsonrpc":"2.0","id":2,"method":"tools/list"}
{"jsonrpc":"2.0","id":3,"method":"tools/call","params":{"name":"project_info","arguments":{}}}
{"jsonrpc":"2.0","id":4,"method":"tools/call","params":{"name":"list_routes","arguments":{"method":"POST","path_prefix":"/account"}}}
```

## Testes, qualidade e demonstração

```bash
composer validate --strict
php scripts/lint.php
php vendor/bin/phpunit
php -d memory_limit=1G vendor/bin/phpstan analyse --no-progress
php examples/demo-stdio.php
```

Ou tudo em um comando:

```bash
composer check
```

## Limitações conhecidas da P1

- Apenas transporte local `stdio` (sem HTTP/SSE nesta etapa).
- Apenas ferramentas de consulta (`readOnlyHint: true`): sem escrita, scaffolding, migrations, execução de testes ou comandos shell via MCP.
- A extração estática de rotas cobre chamadas diretas (`$router->get(...)`, `post`, `put`, `patch`, `delete`, `head`, `options`, `register`) e loops `foreach` com arrays literais; rotas geradas dinamicamente em tempo de execução não são avaliadas (por segurança).
- Ainda não publicado no Packagist nem em repositório remoto GitHub (`gouveatech/devtools-mcp`).
