# GouveaTech DevTools MCP (`gouveatech/devtools-mcp`)

Servidor **MCP (Model Context Protocol)** mínimo, independente e **somente leitura** em PHP (`>=8.1 <8.6`), projetado para permitir que agentes de inteligência artificial consultem metadados, dependências, módulos, rotas e comandos de desenvolvimento de projetos do ecossistema **GouveaTech**.

> **Status:** P2 preparada localmente para publicação (Onda 3 — missão `GT-FRAMEWORK-104`). Operações de escrita, mutação de arquivos, criação de código e execução de comandos permanecem **desabilitadas**. O repositório remoto `gouveatech/devtools-mcp` ainda será criado para ativar CI remota e publicação.

## Arquitetura

- **Infraestrutura reutilizável (`gouveatech/mcp-server`):** o núcleo de protocolo JSON-RPC 2.0, negociação de versão (`2025-06-18`, `2025-03-26`, `2024-11-05`), registro de ferramentas (`InMemoryToolRegistry`), validação (`ParameterValidator`), proteção de `STDOUT` (`StdioGuard`) e transporte `stdio` (`StdioTransport`) vêm do pacote compartilhado `gouveatech/mcp-server` (`^0.1.0`), sem duplicação neste repositório.
- **Transporte local `stdio`:** lê e escreve mensagens JSON-RPC 2.0 delimitadas por linha em UTF-8 (`STDIN`/`STDOUT`). `display_errors` é desabilitado no binário e erros nunca poluem `STDOUT`.
- **Fronteira de segurança (`src/Security/WorkspaceBoundary.php`):** consulte [SECURITY.md](SECURITY.md) para detalhes de bloqueio de path traversal, symlinks externos, arquivos sensíveis e limites de leitura.
- **Inspeção estática sem execução (`src/Inspector/StaticRouteInspector.php`):** usa `token_get_all()` para extrair rotas e service providers sem `require`, `include` ou `eval`.

## Ferramentas MCP disponíveis (somente leitura)

| Ferramenta | Descrição | Parâmetros opcionais |
|---|---|---|
| `project_info` | Metadados de `composer.json`, restrição e runtime PHP, PSR-4, arquivos de QA/CI e pacotes `gouveatech/*`. | nenhum |
| `list_dependencies` | Combina `composer.json` com versões exatas de `composer.lock`. | `scope` (`all\|require\|require-dev`), `vendor`, `only_gouveatech` (`bool`) |
| `list_modules` | Diretórios estruturais, módulos sob `app/` e `src/`, nomes de configs em `config/`, providers e pacotes `gouveatech/*`. | `max_depth` (`1..4`, padrão `2`) |
| `list_routes` | Rotas declaradas em `routes/*.php` (inclusive loops `foreach` no padrão do `starter-kit-web`). | `method`, `path_prefix`, `file` |
| `list_dev_commands` | Lista scripts de `composer.json`, `scripts/*.php` e `bin/*` sem executá-los (`executionEnabled: false`). | `source` (`all\|composer\|scripts\|bin`) |

## Instalação

### Desenvolvimento local (checkout direto enquanto `gouveatech/mcp-server` aguarda publicação)

```bash
php scripts/install-local-mcp.php
```

O script cria temporariamente um `composer.local.json` usando `path` repository relativo (`../gouveatech-mcp-server`), instala a dependência em `vendor/gouveatech/mcp-server` e remove os arquivos temporários ao final — mantendo o `composer.json` definitivo limpo e pronto para Packagist (`"gouveatech/mcp-server": "^0.1.0"`).

Após a publicação de `gouveatech/mcp-server` no Packagist, bastará executar `composer install --no-interaction`.

### Consumidores via Composer (após publicação)

```bash
composer require --dev gouveatech/devtools-mcp
```

O binário ficará disponível em `vendor/bin/gouveatech-mcp`.

## Execução e configuração em clientes MCP

Via linha de comando:

```bash
php bin/gouveatech-mcp --project-root=/caminho/para/o/projeto
```

Alternativamente, defina a variável de ambiente `GOUVEATECH_MCP_PROJECT_ROOT`.

### Exemplo JSON para clientes MCP `stdio` (Claude Desktop, Antigravity, etc.)

```json
{
  "mcpServers": {
    "gouveatech-devtools": {
      "command": "php",
      "args": [
        "/caminho/para/gouveatech-devtools-mcp/bin/gouveatech-mcp",
        "--project-root=/caminho/para/o/projeto"
      ]
    }
  }
}
```

### Exemplo com `claude mcp add` / `codex` (stdio)

```bash
php bin/gouveatech-mcp --project-root=/caminho/para/o/projeto
```

## Exemplos de chamadas JSON-RPC 2.0

```json
{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-06-18","capabilities":{},"clientInfo":{"name":"cliente","version":"1.0.0"}}}
{"jsonrpc":"2.0","method":"notifications/initialized"}
{"jsonrpc":"2.0","id":2,"method":"ping"}
{"jsonrpc":"2.0","id":3,"method":"tools/list"}
{"jsonrpc":"2.0","id":4,"method":"tools/call","params":{"name":"project_info","arguments":{}}}
{"jsonrpc":"2.0","id":5,"method":"tools/call","params":{"name":"list_routes","arguments":{"method":"POST","path_prefix":"/account"}}}
```

## Qualidade, testes e homologação local

```bash
composer validate --strict
php scripts/lint.php
php vendor/bin/phpunit
php -d memory_limit=1G vendor/bin/phpstan analyse --no-progress
php examples/demo-stdio.php
node scripts/mcp-client-check.mjs
```

Ou execute tudo com:

```bash
composer check
```

## Segurança

Consulte [SECURITY.md](SECURITY.md) para o modelo de segurança completo e canal de reporte de vulnerabilidades.

## Licenciamento

Este pacote utiliza a licença source-available oficial da GouveaTech:

- **Expressão Composer/SPDX:** `(MIT AND LicenseRef-GouveaTech-Source-Available-1.0)`
- **Texto integral:** [LICENSE](LICENSE) (`MIT License` + `Commons Clause 1.0` + `GouveaTech Commercial Integration and Attribution Addendum 1.0`)
- **Titular dos direitos autorais:** `Copyright (c) 2026 Angelo Gouvêa Alves da Silva`
- **Natureza:** source-available (não é uma licença Open Source aprovada pela OSI).

## Limitações conhecidas

- Apenas transporte local `stdio` (sem HTTP/SSE).
- Apenas ferramentas de consulta (`readOnlyHint: true`): sem escrita, scaffolding, migrations ou execução de comandos via MCP.
- A extração estática de rotas cobre chamadas diretas e loops `foreach` com arrays literais; rotas geradas dinamicamente em tempo de execução não são avaliadas (por segurança).
- CI remota em GitHub Actions (`.github/workflows/ci.yml`: Ubuntu/Windows × PHP 8.1–8.5 + Code Audit) está preparada, mas ainda **não foi executada** no GitHub (aguarda criação do repositório remoto).
