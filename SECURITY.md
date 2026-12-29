# Política de Segurança — `gouveatech/devtools-mcp`

## Modelo de segurança da P1/P2

O servidor **GouveaTech DevTools MCP** opera em modo **estritamente somente leitura** sobre o diretório informado em `--project-root` (ou `GOUVEATECH_MCP_PROJECT_ROOT`):

- **Zero mutação de arquivos:** não existem ferramentas de criação, edição ou remoção.
- **Zero execução de código do projeto alvo:** a inspeção de rotas e service providers usa exclusivamente `token_get_all()` (`ext-tokenizer`), sem `require`, `include`, `eval` ou execução de scripts.
- **Fronteira de workspace (`WorkspaceBoundary`):**
  - Valida o diretório raiz por `realpath()`.
  - Rejeita segmentos `..` (com `/` ou `\`), caminhos absolutos, bytes nulos e symlinks cujo destino resolvido saia do diretório raiz.
  - Bloqueia leitura e listagem de caminhos sensíveis: `.env`, `.env.*` (exceto `.env.example`), `*.key`, `*.pem`, `*.jks`, `*.p12`, `*.pfx`, `auth.json`, `.git`, `.gt-agentes`, `id_rsa*` e `id_ed25519*`.
  - Ignora `vendor`, `node_modules`, `.git`, `.gt-agentes`, `.phpunit.cache` e `.phpstan-cache` em varreduras.
  - Limites rígidos: mensagem JSON-RPC `<= 256 KiB`, arquivo `<= 512 KiB`, varredura `<= 2.000` itens e profundidade `<= 8`.
- **Isolamento de protocolo e erros:**
  - `display_errors` é desabilitado na inicialização de `bin/gouveatech-mcp` para impedir que avisos PHP poluam `STDOUT`.
  - Erros internos de ferramentas (`-32603`) retornam mensagem genérica sem expor detalhes ou caminhos de exceções inesperadas.

## Escopo de confiança

O transporte `stdio` destina-se apenas a execução local por um cliente MCP autorizado pelo usuário. **Não** exponha este processo em rede pública nem o execute com privilégios administrativos desnecessários.

## Como reportar vulnerabilidades

Para reportar falhas de segurança, utilize o canal privado da organização GouveaTech (GitHub Security Advisories em `https://github.com/gouveatech/devtools-mcp/security/policy` após a criação do repositório remoto) ou entre em contato diretamente com o titular antes de qualquer divulgação pública.

Evite incluir credenciais reais, tokens ou dados de clientes em relatórios.
