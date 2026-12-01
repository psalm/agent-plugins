<?php

declare(strict_types=1);

namespace Psalm\AgentPlugins\Tests;

use PHPUnit\Framework\TestCase;

final class ManifestTest extends TestCase
{
    private const ROOT = __DIR__ . '/..';

    public function testTheManifestsHaveTheSameVersion(): void
    {
        $version = self::readJson('.claude-plugin/plugin.json')['version'] ?? null;

        self::assertIsString($version);
        self::assertSame($version, self::readJson('gemini-extension.json')['version'] ?? null);
        self::assertSame($version, self::readJson('package.json')['version'] ?? null);
    }

    public function testThePluginsStartTheLauncher(): void
    {
        $plugin = self::readJson('.claude-plugin/plugin.json');
        self::assertSame(['psalm' => [
            'command' => 'php',
            'args' => ['${CLAUDE_PLUGIN_ROOT}/scripts/server.php', 'mcp', '${CLAUDE_PROJECT_DIR}'],
        ]], $plugin['mcpServers'] ?? null);
        self::assertSame(['psalm' => [
            'command' => 'php',
            'args' => ['${CLAUDE_PLUGIN_ROOT}/scripts/server.php', 'lsp', '${CLAUDE_PROJECT_DIR}'],
            'extensionToLanguage' => ['.php' => 'php'],
            'startupTimeout' => 300_000,
        ]], $plugin['lspServers'] ?? null);

        self::assertSame(['psalm' => [
            'command' => 'php',
            'args' => ['${extensionPath}/scripts/server.php', 'mcp', '${workspacePath}'],
        ]], self::readJson('gemini-extension.json')['mcpServers'] ?? null);

        self::assertStringContainsString(
            'join(root, "scripts", "server.php")',
            (string) file_get_contents(self::ROOT . '/opencode/index.js'),
        );
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function readJson(string $file): array
    {
        $data = json_decode((string) file_get_contents(self::ROOT . '/' . $file), true);
        self::assertIsArray($data);

        return $data;
    }
}
