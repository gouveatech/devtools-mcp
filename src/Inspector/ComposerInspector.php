<?php

declare(strict_types=1);

namespace GouveaTech\DevToolsMcp\Inspector;

use GouveaTech\DevToolsMcp\Security\WorkspaceBoundary;
use JsonException;

/** Leitura somente texto e segura de composer.json e composer.lock. */
final class ComposerInspector
{
    public function __construct(
        private readonly WorkspaceBoundary $workspace,
    ) {
    }

    /**
     * @return array<string, mixed>|null
     */
    public function readComposerJson(): ?array
    {
        return $this->readJsonFile('composer.json');
    }

    /**
     * @return array<string, array{version: string, dev: bool}>
     */
    public function readLockedVersions(): array
    {
        $lock = $this->readJsonFile('composer.lock');
        if ($lock === null) {
            return [];
        }

        $versions = [];
        foreach (['packages' => false, 'packages-dev' => true] as $section => $isDev) {
            $entries = $lock[$section] ?? null;
            if (!is_array($entries)) {
                continue;
            }
            foreach ($entries as $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                $name = $entry['name'] ?? null;
                $version = $entry['version'] ?? null;
                if (is_string($name) && is_string($version)) {
                    $versions[$name] = [
                        'version' => $version,
                        'dev' => $isDev,
                    ];
                }
            }
        }

        ksort($versions);

        return $versions;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readJsonFile(string $relativePath): ?array
    {
        if (!$this->workspace->fileExists($relativePath)) {
            return null;
        }
        $raw = $this->workspace->readTextFile($relativePath);
        try {
            $decoded = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
        if (!is_array($decoded)) {
            return null;
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }
}
