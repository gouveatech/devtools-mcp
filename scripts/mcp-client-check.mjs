import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { existsSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { createInterface } from 'node:readline';
import { fileURLToPath } from 'node:url';

const scriptDir = dirname(fileURLToPath(import.meta.url));
const packageRoot = resolve(scriptDir, '..');
const binPath = resolve(packageRoot, 'bin', 'gouveatech-mcp');
const starterKitPath = resolve(packageRoot, '..', 'gouveatech-starter-kit-web');
const targetRoot = process.argv[2] ?? (existsSync(starterKitPath) ? starterKitPath : packageRoot);

async function runSession(messages, projectRoot) {
    const child = spawn('php', [binPath, `--project-root=${projectRoot}`], {
        cwd: packageRoot,
        stdio: ['pipe', 'pipe', 'pipe'],
    });

    const responses = [];
    let stderr = '';

    const rl = createInterface({ input: child.stdout, crlfDelay: Infinity });
    rl.on('line', (line) => {
        const trimmed = line.trim();
        if (trimmed === '') {
            return;
        }
        const parsed = JSON.parse(trimmed);
        assert.equal(parsed.jsonrpc, '2.0', 'Toda resposta STDOUT deve ser JSON-RPC 2.0');
        responses.push(parsed);
    });

    child.stderr.on('data', (chunk) => {
        stderr += chunk.toString('utf8');
    });

    for (const msg of messages) {
        child.stdin.write(typeof msg === 'string' ? `${msg}\n` : `${JSON.stringify(msg)}\n`);
    }
    child.stdin.end();

    const exitCode = await new Promise((resolvePromise, reject) => {
        child.on('error', reject);
        child.on('close', resolvePromise);
    });
    rl.close();

    return { exitCode, stderr, responses };
}

// Sessão 1: handshake completo (2025-06-18), ping, tools/list, 5 tools/call e bloqueios de segurança.
const session1 = await runSession([
    {
        jsonrpc: '2.0',
        id: 1,
        method: 'initialize',
        params: {
            protocolVersion: '2025-06-18',
            capabilities: {},
            clientInfo: { name: 'node-external-mcp-check', version: '1.0.0' },
        },
    },
    { jsonrpc: '2.0', method: 'notifications/initialized' },
    { jsonrpc: '2.0', id: 2, method: 'ping' },
    { jsonrpc: '2.0', id: 3, method: 'tools/list' },
    { jsonrpc: '2.0', id: 4, method: 'tools/call', params: { name: 'project_info', arguments: {} } },
    { jsonrpc: '2.0', id: 5, method: 'tools/call', params: { name: 'list_dependencies', arguments: { scope: 'all' } } },
    { jsonrpc: '2.0', id: 6, method: 'tools/call', params: { name: 'list_modules', arguments: { max_depth: 2 } } },
    { jsonrpc: '2.0', id: 7, method: 'tools/call', params: { name: 'list_routes', arguments: {} } },
    { jsonrpc: '2.0', id: 8, method: 'tools/call', params: { name: 'list_dev_commands', arguments: { source: 'all' } } },
    { jsonrpc: '2.0', id: 9, method: 'tools/call', params: { name: 'list_routes', arguments: { file: '.env' } } },
    { jsonrpc: '2.0', id: 10, method: 'tools/call', params: { name: 'list_routes', arguments: { file: '../composer.json' } } },
], targetRoot);

assert.equal(session1.exitCode, 0, `Sessão 1 encerrou com erro: ${session1.stderr}`);
assert.equal(session1.stderr.trim(), '', `STDERR deve ficar vazio na sessão 1: ${session1.stderr}`);
assert.equal(session1.responses.length, 10, 'Notificação não deve gerar resposta');

const initResp = session1.responses.find((r) => r.id === 1);
assert.equal(initResp.result.protocolVersion, '2025-06-18');
assert.equal(initResp.result.serverInfo.name, 'gouveatech-devtools-mcp');

const pingResp = session1.responses.find((r) => r.id === 2);
assert.deepEqual(pingResp.result, {});

const listResp = session1.responses.find((r) => r.id === 3);
assert.equal(listResp.result.tools.length, 5);
for (const tool of listResp.result.tools) {
    assert.equal(tool.annotations.readOnlyHint, true);
    assert.equal(tool.annotations.destructiveHint, false);
}

for (const id of [4, 5, 6, 7, 8]) {
    const callResp = session1.responses.find((r) => r.id === id);
    assert.equal(callResp.result.isError, false);
    assert.equal(typeof callResp.result.structuredContent, 'object');
}

for (const id of [9, 10]) {
    const errResp = session1.responses.find((r) => r.id === id);
    assert.equal(errResp.error.code, -32602);
}

// Sessão 2: chamadas fora de sequência e JSON malformado.
const session2 = await runSession([
    { jsonrpc: '2.0', method: 'notifications/initialized' },
    { jsonrpc: '2.0', id: 1, method: 'tools/list' },
    '{json-malformado',
    { jsonrpc: '2.0', id: 2, method: 'initialize', params: { protocolVersion: '2025-03-26' } },
    { jsonrpc: '2.0', id: 3, method: 'initialize', params: { protocolVersion: '2025-03-26' } },
], targetRoot);

assert.equal(session2.exitCode, 0, `Sessão 2 encerrou com erro: ${session2.stderr}`);
assert.equal(session2.stderr.trim(), '', `STDERR deve ficar vazio na sessão 2: ${session2.stderr}`);
assert.equal(session2.responses.length, 4);
assert.equal(session2.responses[0].error.code, -32600, 'tools/list antes de initialize deve falhar');
assert.equal(session2.responses[1].error.code, -32700, 'JSON malformado deve retornar -32700');
assert.equal(session2.responses[2].result.protocolVersion, '2025-03-26');
assert.equal(session2.responses[3].error.code, -32600, 'initialize duplicado deve falhar');

console.log(`MCP External Node Client Check OK (target=${targetRoot}, sessions=2, assertions=passed).`);
