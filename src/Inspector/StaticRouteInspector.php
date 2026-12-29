<?php

declare(strict_types=1);

namespace GouveaTech\DevToolsMcp\Inspector;

/**
 * Inspetor estático de rotas e service providers PHP baseado em token_get_all().
 * Não executa código, não usa eval nem require sobre o projeto inspecionado.
 */
final class StaticRouteInspector
{
    /** @var list<string> */
    private const HTTP_METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD', 'OPTIONS'];

    /**
     * Extrai rotas declaradas em um arquivo PHP (ex.: routes/web.php).
     *
     * @return list<array{
     *     method: string,
     *     path: string,
     *     handler: string|null,
     *     name: string|null,
     *     middlewares: list<string>,
     *     file: string,
     *     line: int
     * }>
     */
    public function inspect(string $phpCode, string $relativeFile): array
    {
        $tokens = $this->significantTokens($phpCode);
        $imports = $this->extractUseImports($tokens);
        $routes = [];
        $count = count($tokens);

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if ($token['text'] === 'foreach' && $token['id'] === T_FOREACH) {
                $parsed = $this->parseForeachBlock($tokens, $i, $imports, $relativeFile);
                foreach ($parsed['routes'] as $route) {
                    $routes[] = $route;
                }
                $i = $parsed['endIndex'];
                continue;
            }

            $call = $this->matchRouterCall($tokens, $i);
            if ($call !== null) {
                $route = $this->buildRouteFromCall($tokens, $call, $imports, $relativeFile, []);
                if ($route !== null) {
                    $routes[] = $route['route'];
                    $i = $route['endIndex'];
                }
            }
        }

        usort(
            $routes,
            static function (array $left, array $right): int {
                if ($left['file'] !== $right['file']) {
                    return strcmp($left['file'], $right['file']);
                }
                if ($left['line'] !== $right['line']) {
                    return $left['line'] <=> $right['line'];
                }
                if ($left['path'] !== $right['path']) {
                    return strcmp($left['path'], $right['path']);
                }

                return strcmp($left['method'], $right['method']);
            },
        );

        return $routes;
    }

    /**
     * Extrai nomes de classes instanciadas em bootstrap/providers.php via tokens.
     *
     * @return list<string>
     */
    public function extractProviders(string $phpCode): array
    {
        $tokens = $this->significantTokens($phpCode);
        $imports = $this->extractUseImports($tokens);
        $providers = [];
        $count = count($tokens);

        for ($i = 0; $i < $count - 1; $i++) {
            if ($tokens[$i]['id'] !== T_NEW) {
                continue;
            }
            $className = $this->readClassName($tokens, $i + 1);
            if ($className === null) {
                continue;
            }
            $providers[] = $this->resolveClassName($className, $imports);
        }

        $providers = array_values(array_unique($providers));
        sort($providers);

        return $providers;
    }

    /**
     * @param list<array{id: int|null, text: string, line: int}> $tokens
     * @return array<string, string>
     */
    private function extractUseImports(array $tokens): array
    {
        $imports = [];
        $count = count($tokens);

        for ($i = 0; $i < $count; $i++) {
            if ($tokens[$i]['id'] !== T_USE) {
                continue;
            }
            // Ignora closures "function (...) use (...)".
            if ($i > 0 && $tokens[$i - 1]['text'] === ')') {
                continue;
            }
            $cursor = $i + 1;
            if ($cursor < $count && ($tokens[$cursor]['id'] === T_FUNCTION || $tokens[$cursor]['id'] === T_CONST)) {
                continue;
            }

            $fqcn = '';
            while ($cursor < $count && $tokens[$cursor]['text'] !== ';' && $tokens[$cursor]['id'] !== T_AS) {
                if (in_array($tokens[$cursor]['id'], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NS_SEPARATOR], true)) {
                    $fqcn .= ltrim($tokens[$cursor]['text'], '\\');
                }
                $cursor++;
            }

            if ($fqcn === '') {
                continue;
            }

            $alias = '';
            if ($cursor < $count && $tokens[$cursor]['id'] === T_AS) {
                $cursor++;
                if ($cursor < $count && $tokens[$cursor]['id'] === T_STRING) {
                    $alias = $tokens[$cursor]['text'];
                }
            }
            if ($alias === '') {
                $parts = explode('\\', $fqcn);
                $alias = end($parts);
            }
            $imports[$alias] = $fqcn;
        }

        return $imports;
    }

    /**
     * Suporta os padrões de loop usados no ecossistema GouveaTech:
     * foreach (['/a' => 'm', ...] as $path => $method) { ... }
     * foreach (['/admin', '/admin/{first}'] as $path) { ... }
     *
     * @param list<array{id: int|null, text: string, line: int}> $tokens
     * @param array<string, string> $imports
     * @return array{routes: list<array{method: string, path: string, handler: string|null, name: string|null, middlewares: list<string>, file: string, line: int}>, endIndex: int}
     */
    private function parseForeachBlock(array $tokens, int $startIndex, array $imports, string $relativeFile): array
    {
        $count = count($tokens);
        if ($startIndex + 1 >= $count || $tokens[$startIndex + 1]['text'] !== '(') {
            return ['routes' => [], 'endIndex' => $startIndex];
        }

        $headerClose = $this->findMatchingDelimiter($tokens, $startIndex + 1, '(', ')');
        if ($headerClose === null) {
            return ['routes' => [], 'endIndex' => $startIndex];
        }

        $headerTokens = array_slice($tokens, $startIndex + 2, $headerClose - $startIndex - 2);
        $arrayInfo = $this->parseForeachHeader($headerTokens);

        $bodyStart = $headerClose + 1;
        if ($bodyStart >= $count || $tokens[$bodyStart]['text'] !== '{') {
            return ['routes' => [], 'endIndex' => $headerClose];
        }
        $bodyClose = $this->findMatchingDelimiter($tokens, $bodyStart, '{', '}');
        if ($bodyClose === null) {
            return ['routes' => [], 'endIndex' => $bodyStart];
        }

        if ($arrayInfo === null) {
            return ['routes' => [], 'endIndex' => $bodyClose];
        }

        $bodyRoutes = [];
        foreach ($arrayInfo['items'] as $entry) {
            $bindings = [];
            if ($arrayInfo['keyVar'] !== null && $entry['key'] !== null) {
                $bindings[$arrayInfo['keyVar']] = $entry['key'];
            }
            $bindings[$arrayInfo['valueVar']] = $entry['value'];

            for ($cursor = $bodyStart + 1; $cursor < $bodyClose; $cursor++) {
                $call = $this->matchRouterCall($tokens, $cursor);
                if ($call === null) {
                    continue;
                }
                $built = $this->buildRouteFromCall($tokens, $call, $imports, $relativeFile, $bindings);
                if ($built !== null) {
                    $bodyRoutes[] = $built['route'];
                    $cursor = min($built['endIndex'], $bodyClose);
                }
            }
        }

        return ['routes' => $bodyRoutes, 'endIndex' => $bodyClose];
    }

    /**
     * @param list<array{id: int|null, text: string, line: int}> $headerTokens
     * @return array{items: list<array{key: string|null, value: string}>, keyVar: string|null, valueVar: string}|null
     */
    private function parseForeachHeader(array $headerTokens): ?array
    {
        $asIndex = null;
        $depth = 0;
        foreach ($headerTokens as $index => $token) {
            if ($token['text'] === '[' || $token['text'] === '(') {
                $depth++;
            } elseif ($token['text'] === ']' || $token['text'] === ')') {
                $depth--;
            } elseif ($depth === 0 && $token['id'] === T_AS) {
                $asIndex = $index;
                break;
            }
        }
        if ($asIndex === null) {
            return null;
        }

        $arrayTokens = array_slice($headerTokens, 0, $asIndex);
        $targetTokens = array_slice($headerTokens, $asIndex + 1);
        if (count($arrayTokens) < 2 || $arrayTokens[0]['text'] !== '[' || $arrayTokens[count($arrayTokens) - 1]['text'] !== ']') {
            return null;
        }

        $keyVar = null;
        $valueVar = null;
        if (count($targetTokens) === 1 && $targetTokens[0]['id'] === T_VARIABLE) {
            $valueVar = $targetTokens[0]['text'];
        } elseif (
            count($targetTokens) === 3
            && $targetTokens[0]['id'] === T_VARIABLE
            && $targetTokens[1]['id'] === T_DOUBLE_ARROW
            && $targetTokens[2]['id'] === T_VARIABLE
        ) {
            $keyVar = $targetTokens[0]['text'];
            $valueVar = $targetTokens[2]['text'];
        } else {
            return null;
        }

        $inner = array_slice($arrayTokens, 1, -1);
        $items = [];
        $current = [];
        foreach ($inner as $token) {
            if ($token['text'] === ',') {
                $item = $this->parseArrayEntry($current);
                if ($item !== null) {
                    $items[] = $item;
                }
                $current = [];
                continue;
            }
            $current[] = $token;
        }
        if ($current !== []) {
            $item = $this->parseArrayEntry($current);
            if ($item !== null) {
                $items[] = $item;
            }
        }

        if ($items === []) {
            return null;
        }

        return [
            'items' => $items,
            'keyVar' => $keyVar,
            'valueVar' => $valueVar,
        ];
    }

    /**
     * @param list<array{id: int|null, text: string, line: int}> $tokens
     * @return array{key: string|null, value: string}|null
     */
    private function parseArrayEntry(array $tokens): ?array
    {
        if (count($tokens) === 1 && $tokens[0]['id'] === T_CONSTANT_ENCAPSED_STRING) {
            return [
                'key' => null,
                'value' => $this->unquoteString($tokens[0]['text']),
            ];
        }
        if (
            count($tokens) === 3
            && $tokens[0]['id'] === T_CONSTANT_ENCAPSED_STRING
            && $tokens[1]['id'] === T_DOUBLE_ARROW
            && $tokens[2]['id'] === T_CONSTANT_ENCAPSED_STRING
        ) {
            return [
                'key' => $this->unquoteString($tokens[0]['text']),
                'value' => $this->unquoteString($tokens[2]['text']),
            ];
        }

        return null;
    }

    /**
     * @param list<array{id: int|null, text: string, line: int}> $tokens
     * @return array{methodName: string, openParenIndex: int, closeParenIndex: int, line: int}|null
     */
    private function matchRouterCall(array $tokens, int $index): ?array
    {
        $count = count($tokens);
        if ($index + 3 >= $count) {
            return null;
        }
        if ($tokens[$index]['id'] !== T_VARIABLE || !in_array($tokens[$index]['text'], ['$router', '$group', '$routes'], true)) {
            return null;
        }
        if ($tokens[$index + 1]['id'] !== T_OBJECT_OPERATOR) {
            return null;
        }
        $methodToken = $tokens[$index + 2];
        $methodLower = strtolower($methodToken['text']);
        if ($methodToken['id'] !== T_STRING || (!in_array(strtoupper($methodLower), self::HTTP_METHODS, true) && $methodLower !== 'register')) {
            return null;
        }
        if ($tokens[$index + 3]['text'] !== '(') {
            return null;
        }

        $closeParen = $this->findMatchingDelimiter($tokens, $index + 3, '(', ')');
        if ($closeParen === null) {
            return null;
        }

        return [
            'methodName' => $methodLower,
            'openParenIndex' => $index + 3,
            'closeParenIndex' => $closeParen,
            'line' => $tokens[$index]['line'],
        ];
    }

    /**
     * @param list<array{id: int|null, text: string, line: int}> $tokens
     * @param array{methodName: string, openParenIndex: int, closeParenIndex: int, line: int} $call
     * @param array<string, string> $imports
     * @param array<string, string> $bindings
     * @return array{route: array{method: string, path: string, handler: string|null, name: string|null, middlewares: list<string>, file: string, line: int}, endIndex: int}|null
     */
    private function buildRouteFromCall(
        array $tokens,
        array $call,
        array $imports,
        string $relativeFile,
        array $bindings,
    ): ?array {
        $args = $this->splitTopLevelArgs($tokens, $call['openParenIndex'] + 1, $call['closeParenIndex'] - 1);
        if ($call['methodName'] === 'register') {
            if (count($args) < 3) {
                return null;
            }
            $httpMethod = $this->resolveStringToken($args[0], $bindings);
            $path = $this->resolveStringToken($args[1], $bindings);
            $handlerTokens = $args[2];
        } else {
            if (count($args) < 2) {
                return null;
            }
            $httpMethod = strtoupper($call['methodName']);
            $path = $this->resolveStringToken($args[0], $bindings);
            $handlerTokens = $args[1];
        }

        if ($httpMethod === null || !in_array(strtoupper($httpMethod), self::HTTP_METHODS, true) || $path === null) {
            return null;
        }

        $handler = $this->extractHandler($handlerTokens, $imports, $bindings);
        $name = null;
        $middlewares = [];

        $cursor = $call['closeParenIndex'] + 1;
        $count = count($tokens);
        while ($cursor + 2 < $count && $tokens[$cursor]['id'] === T_OBJECT_OPERATOR) {
            $chainMethod = strtolower($tokens[$cursor + 1]['text']);
            if ($tokens[$cursor + 2]['text'] !== '(') {
                break;
            }
            $chainClose = $this->findMatchingDelimiter($tokens, $cursor + 2, '(', ')');
            if ($chainClose === null) {
                break;
            }
            $chainArgs = $this->splitTopLevelArgs($tokens, $cursor + 3, $chainClose - 1);
            if ($chainMethod === 'name' && isset($chainArgs[0])) {
                $name = $this->resolveStringToken($chainArgs[0], $bindings);
            } elseif ($chainMethod === 'middleware') {
                foreach ($chainArgs as $argTokens) {
                    $label = $this->compactTokens($argTokens);
                    if ($label !== '') {
                        $middlewares[] = $label;
                    }
                }
            }
            $cursor = $chainClose + 1;
        }

        return [
            'route' => [
                'method' => strtoupper($httpMethod),
                'path' => $path,
                'handler' => $handler,
                'name' => $name,
                'middlewares' => $middlewares,
                'file' => $relativeFile,
                'line' => $call['line'],
            ],
            'endIndex' => $cursor - 1,
        ];
    }

    /**
     * @param list<array{id: int|null, text: string, line: int}> $tokens
     * @param array<string, string> $imports
     * @param array<string, string> $bindings
     */
    private function extractHandler(array $tokens, array $imports, array $bindings): ?string
    {
        if ($tokens === []) {
            return null;
        }

        // Padrão GouveaTech: new ControllerAction(ClassName::class, 'method')
        if ($tokens[0]['id'] === T_NEW) {
            $openParen = null;
            foreach ($tokens as $index => $token) {
                if ($token['text'] === '(') {
                    $openParen = $index;
                    break;
                }
            }
            if ($openParen !== null) {
                $closeParen = $this->findMatchingDelimiter($tokens, $openParen, '(', ')');
                if ($closeParen !== null) {
                    $args = $this->splitTopLevelArgs($tokens, $openParen + 1, $closeParen - 1);
                    if (count($args) >= 2) {
                        $className = $this->extractClassConstant($args[0], $imports);
                        $action = $this->resolveStringToken($args[1], $bindings);
                        if ($className !== null && $action !== null) {
                            return $className . '::' . $action;
                        }
                    }
                }
            }
        }

        return $this->compactTokens($tokens);
    }

    /**
     * @param list<array{id: int|null, text: string, line: int}> $tokens
     * @param array<string, string> $imports
     */
    private function extractClassConstant(array $tokens, array $imports): ?string
    {
        $classRef = $this->readClassName($tokens, 0);
        if ($classRef === null) {
            return null;
        }

        return $this->resolveClassName($classRef, $imports);
    }

    /**
     * @param list<array{id: int|null, text: string, line: int}> $tokens
     */
    private function readClassName(array $tokens, int $startIndex): ?string
    {
        $name = '';
        $count = count($tokens);
        for ($i = $startIndex; $i < $count; $i++) {
            $id = $tokens[$i]['id'];
            if (in_array($id, [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NS_SEPARATOR], true)) {
                $name .= $tokens[$i]['text'];
                continue;
            }
            break;
        }

        $name = ltrim($name, '\\');

        return $name === '' ? null : $name;
    }

    /**
     * @param array<string, string> $imports
     */
    private function resolveClassName(string $className, array $imports): string
    {
        if (str_contains($className, '\\')) {
            return $className;
        }

        return $imports[$className] ?? $className;
    }

    /**
     * @param list<array{id: int|null, text: string, line: int}> $tokens
     * @param array<string, string> $bindings
     */
    private function resolveStringToken(array $tokens, array $bindings): ?string
    {
        if (count($tokens) !== 1) {
            return null;
        }
        if ($tokens[0]['id'] === T_CONSTANT_ENCAPSED_STRING) {
            return $this->unquoteString($tokens[0]['text']);
        }
        if ($tokens[0]['id'] === T_VARIABLE && array_key_exists($tokens[0]['text'], $bindings)) {
            return $bindings[$tokens[0]['text']];
        }

        return null;
    }

    /**
     * @param list<array{id: int|null, text: string, line: int}> $tokens
     * @return list<list<array{id: int|null, text: string, line: int}>>
     */
    private function splitTopLevelArgs(array $tokens, int $start, int $end): array
    {
        if ($start > $end) {
            return [];
        }
        $args = [];
        $current = [];
        $depth = 0;

        for ($i = $start; $i <= $end; $i++) {
            $text = $tokens[$i]['text'];
            if ($text === '(' || $text === '[' || $text === '{') {
                $depth++;
            } elseif ($text === ')' || $text === ']' || $text === '}') {
                $depth--;
            } elseif ($depth === 0 && $text === ',') {
                $args[] = $current;
                $current = [];
                continue;
            }
            $current[] = $tokens[$i];
        }
        if ($current !== []) {
            $args[] = $current;
        }

        return $args;
    }

    /**
     * @param list<array{id: int|null, text: string, line: int}> $tokens
     */
    private function findMatchingDelimiter(array $tokens, int $openIndex, string $open, string $close): ?int
    {
        $depth = 0;
        $count = count($tokens);
        for ($i = $openIndex; $i < $count; $i++) {
            if ($tokens[$i]['text'] === $open) {
                $depth++;
            } elseif ($tokens[$i]['text'] === $close) {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }
            }
        }

        return null;
    }

    /**
     * @param list<array{id: int|null, text: string, line: int}> $tokens
     */
    private function compactTokens(array $tokens): string
    {
        $parts = [];
        foreach ($tokens as $token) {
            $parts[] = $token['text'];
        }

        return trim(implode('', $parts));
    }

    private function unquoteString(string $literal): string
    {
        if (strlen($literal) < 2) {
            return $literal;
        }
        $quote = $literal[0];
        $inner = substr($literal, 1, -1);
        if ($quote === "'") {
            return str_replace(["\\'", '\\\\'], ["'", '\\'], $inner);
        }

        return stripcslashes($inner);
    }

    /**
     * @return list<array{id: int|null, text: string, line: int}>
     */
    private function significantTokens(string $phpCode): array
    {
        $raw = token_get_all($phpCode);
        $tokens = [];
        $currentLine = 1;

        foreach ($raw as $entry) {
            if (is_array($entry)) {
                $currentLine = $entry[2];
                if (in_array($entry[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }
                $tokens[] = [
                    'id' => $entry[0],
                    'text' => $entry[1],
                    'line' => $entry[2],
                ];
                continue;
            }
            $tokens[] = [
                'id' => null,
                'text' => $entry,
                'line' => $currentLine,
            ];
        }

        return $tokens;
    }
}
