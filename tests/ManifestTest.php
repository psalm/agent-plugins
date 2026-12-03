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
        self::assertSame($version, self::readJson('.cursor-plugin/plugin.json')['version'] ?? null);
        self::assertSame($version, self::readJson('plugin.json')['version'] ?? null);
    }

    public function testTheAgentPluginsManifestDescribesThePluginAsTheClaudeOneDoes(): void
    {
        $plugin = self::readJson('.claude-plugin/plugin.json');
        $fields = ['name', 'version', 'description', 'author', 'homepage', 'repository', 'license', 'keywords'];

        self::assertSame(
            ['$schema' => 'https://agent-plugins.org/schemas/1.0.0/plugin.schema.json']
                + array_intersect_key($plugin, array_flip($fields)),
            self::readJson('plugin.json'),
        );
    }

    public function testThePluginsStartTheLauncher(): void
    {
        $plugin = self::readJson('.claude-plugin/plugin.json');
        self::assertSame(['psalm' => [
            'command' => 'php',
            'args' => ['${CLAUDE_PLUGIN_ROOT}/scripts/server.php', 'mcp'],
        ]], $plugin['mcpServers'] ?? null);
        self::assertSame(['psalm' => [
            'command' => 'php',
            'args' => ['${CLAUDE_PLUGIN_ROOT}/scripts/server.php', 'lsp'],
            'extensionToLanguage' => ['.php' => 'php'],
            'startupTimeout' => 300_000,
        ]], $plugin['lspServers'] ?? null);

        // Copilot CLI loads these instead of .claude-plugin/plugin.json, as the root plugin.json is an Agent Plugin's
        self::assertSame([
            '$schema' => 'https://agent-plugins.org/schemas/1.0.0/mcp.schema.json',
            'mcpServers' => ['psalm' => [
                'type' => 'stdio',
                'command' => 'php',
                'args' => ['${PLUGIN_ROOT}/scripts/server.php', 'mcp'],
            ]],
        ], self::readJson('mcp.json'));
        self::assertSame(['lspServers' => ['psalm' => [
            'command' => 'php',
            'args' => ['scripts/server.php', 'lsp'],
            'cwd' => '${PLUGIN_ROOT}',
            'fileExtensions' => ['.php' => 'php'],
        ]]], self::readJson('com.github.copilot/lsp.json'));

        self::assertSame(['psalm' => [
            'command' => 'php',
            'args' => ['${extensionPath}/scripts/server.php', 'mcp', '${workspacePath}'],
        ]], self::readJson('gemini-extension.json')['mcpServers'] ?? null);

        self::assertSame(['psalm' => [
            'command' => 'php',
            'args' => ['${CURSOR_PLUGIN_ROOT}/scripts/server.php', 'mcp', '${workspaceFolder}'],
        ]], self::readJson('.cursor-plugin/plugin.json')['mcpServers'] ?? null);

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
