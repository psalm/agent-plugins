<?php

declare(strict_types=1);

namespace Psalm\AgentPlugins\Tests;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Runs the launcher in projects whose Psalm prints a line instead of starting a server
 */
final class LauncherTest extends TestCase
{
    private const CALL = '{"jsonrpc":"2.0","id":1,"method":"tools/call","params":{"name":"psalm_check"}}' . "\n";

    private string $dir;

    protected function setUp(): void
    {
        $dir = tempnam(sys_get_temp_dir(), 'psalm-launcher-');
        self::assertIsString($dir);
        unlink($dir);
        mkdir($dir);
        $this->dir = (string) realpath($dir);
    }

    protected function tearDown(): void
    {
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        /** @var SplFileInfo $file */
        foreach ($files as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->dir);
    }

    public function testRunsThePsalmOfTheProject(): void
    {
        $this->writeProject('', 'project');

        self::assertSame("project\n", $this->launch($this->dir));
    }

    public function testRunsTheLanguageServer(): void
    {
        $this->writeProject('', 'project');
        file_put_contents($this->dir . '/vendor/vimeo/psalm/psalm-language-server', "language server\n");

        self::assertSame("language server\n", $this->launch($this->dir, mode: 'lsp'));
    }

    public function testRunsThePhar(): void
    {
        mkdir($this->dir . '/vendor/psalm/phar', 0777, true);
        file_put_contents($this->dir . '/vendor/psalm/phar/psalm.phar', '<?php echo $argv[1];');

        self::assertSame('--mcp', $this->launch($this->dir));
        self::assertSame('--language-server', $this->launch($this->dir, mode: 'lsp'));
    }

    public function testRunsThePsalmOfTheConfiguredVendorDirectory(): void
    {
        $this->writeProject('tools', 'tool', vendor: 'lib');
        file_put_contents($this->dir . '/tools/composer.json', '{"config": {"vendor-dir": "lib"}}');

        self::assertSame("tool\n", $this->launch($this->dir . '/tools'));
    }

    public function testGoesUpToTheProjectInTheRepository(): void
    {
        $this->writeProject('', 'project');
        mkdir($this->dir . '/.git');
        mkdir($this->dir . '/src/Sub', 0777, true);

        self::assertSame("project\n", $this->launch($this->dir . '/src/Sub'));
    }

    public function testDoesNotGoUpOutOfTheRepository(): void
    {
        $this->writeProject('', 'above');
        mkdir($this->dir . '/repository/.git', 0777, true);

        self::assertStringContainsString('Psalm is not installed in', $this->launch($this->dir . '/repository'));
    }

    public function testIgnoresAPlaceholderTheAgentDoesNotKnow(): void
    {
        $this->writeProject('', 'project');

        self::assertSame("project\n", $this->launch('${CLAUDE_PROJECT_DIR}'));
    }

    public function testRunsTheProjectOfTheAgent(): void
    {
        $this->writeProject('project', 'project');

        self::assertSame("project\n", $this->launch(null, ['CLAUDE_PROJECT_DIR' => $this->dir . '/project']));
    }

    public function testRunsTheProjectOfTheWorkingDirectory(): void
    {
        $this->writeProject('', 'project');

        self::assertSame("project\n", $this->launch(null));
    }

    public function testRunsTheProjectOfTheCopilotSession(): void
    {
        $this->writeProject('project', 'project');

        self::assertSame("project\n", $this->launch(null, ['COPILOT_SESSION_CWD' => $this->dir . '/project']));
    }

    public function testDoesNotTakeTheDirectoryOfThePluginForTheProject(): void
    {
        $plugin = $this->dir . '/plugin';
        mkdir($plugin . '/scripts', 0777, true);
        copy(__DIR__ . '/../scripts/server.php', $plugin . '/scripts/server.php');
        file_put_contents($plugin . '/composer.json', '{}');
        $this->writeProject('project', 'project');

        self::assertSame(
            "project\n",
            $this->launch(null, ['PWD' => $this->dir . '/project'], launcher: $plugin, cwd: $plugin),
        );
    }

    public function testFindsTheOnlyProjectOfTheRepository(): void
    {
        mkdir($this->dir . '/.git');
        $this->writeProject('backend', 'backend');
        // not the repository's
        $this->writeProject('backend/vendor', 'a dependency');
        $this->writeProject('clone', 'another repository');
        mkdir($this->dir . '/clone/.git');
        $this->writeProject('clones/clone', 'another repository');
        mkdir($this->dir . '/clones/clone/.git');

        self::assertSame("backend\n", $this->launch($this->dir));
    }

    public function testDoesNotFollowASymlinkToAProject(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('Symlinks need a privilege on Windows');
        }

        $this->writeProject('elsewhere', 'elsewhere');
        mkdir($this->dir . '/repository/.git', 0777, true);
        symlink($this->dir . '/elsewhere', $this->dir . '/repository/backend');

        self::assertStringContainsString('Psalm is not installed in', $this->launch($this->dir . '/repository'));
    }

    public function testAsksWhichProjectOfTheRepository(): void
    {
        mkdir($this->dir . '/.git');
        $this->writeProject('backend', 'backend');
        $this->writeProject('apps/api', 'api');

        self::assertStringContainsString('PSALM_PROJECT_DIR', $this->launch($this->dir));
        self::assertSame(
            "api\n",
            $this->launch($this->dir, ['PSALM_PROJECT_DIR' => $this->dir . '/apps/api']),
        );
    }

    public function testDoesNotRunAProjectBelowADirectoryThatIsNoRepository(): void
    {
        $this->writeProject('archive', 'archive');

        self::assertStringContainsString('Psalm is not installed in', $this->launch($this->dir));
    }

    public function testDoesNotReadThePathAsAPattern(): void
    {
        mkdir($this->dir . '/repository[ab]/.git', 0777, true);
        $this->writeProject('repository[ab]/backend', 'backend');
        $this->writeProject('repositorya/backend', 'another directory');

        self::assertSame("backend\n", $this->launch($this->dir . '/repository[ab]'));
    }

    public function testRunsThePsalmOfATool(): void
    {
        file_put_contents($this->dir . '/psalm.xml', '');
        $this->writeProject('tools/clone', 'another repository');
        mkdir($this->dir . '/tools/clone/.git');
        $this->writeProject('tools/psalm', 'tool');

        self::assertSame("tool\n", $this->launch($this->dir));
    }

    public function testDoesNotRunThePsalmOfASharedDirectory(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('Windows has no sticky bit');
        }

        $this->writeProject('shared', 'shared');
        chmod($this->dir . '/shared', 01777);

        self::assertStringContainsString('shared with other users', $this->launch($this->dir . '/shared'));
    }

    public function testRunsPsalmWithTheChosenPhp(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('The PHP binary of this test is a shell script');
        }

        $this->writeProject('project', 'another PHP');
        file_put_contents($this->dir . '/php', "#!/bin/sh\necho chosen\n");
        chmod($this->dir . '/php', 0755);

        self::assertSame(
            "chosen\n",
            $this->launch($this->dir . '/project', ['PSALM_PHP' => $this->dir . '/php']),
        );
    }

    public function testRunsTheBundledPharWithoutAPsalmInTheProject(): void
    {
        $bundle = $this->dir . '/bundle';
        mkdir($bundle . '/scripts', 0777, true);
        copy(__DIR__ . '/../scripts/server.php', $bundle . '/scripts/server.php');
        file_put_contents($bundle . '/psalm.phar', '<?php echo "bundled ", $argv[1];');
        mkdir($this->dir . '/project');
        file_put_contents($this->dir . '/project/psalm.xml', '');

        self::assertSame('bundled --mcp', $this->launch($this->dir . '/project', launcher: $bundle));
    }

    public function testPrefersThePsalmOfTheProjectToTheBundledPhar(): void
    {
        $bundle = $this->dir . '/bundle';
        mkdir($bundle . '/scripts', 0777, true);
        copy(__DIR__ . '/../scripts/server.php', $bundle . '/scripts/server.php');
        file_put_contents($bundle . '/psalm.phar', '<?php echo "bundled";');
        $this->writeProject('project', 'project');

        self::assertSame("project\n", $this->launch($this->dir . '/project', launcher: $bundle));
    }

    public function testSaysWhenPsalmIsNotInstalled(): void
    {
        $output = $this->launch($this->dir);

        self::assertStringContainsString('"isError":true', $output);
        self::assertStringContainsString('composer require --dev vimeo/psalm', $output);
    }

    public function testSaysWhenPsalmHasNoMcpServer(): void
    {
        $this->writeProject('', 'project');
        unlink($this->dir . '/vendor/vimeo/psalm/psalm-mcp');

        self::assertStringContainsString('has no MCP server', $this->launch($this->dir));
    }

    private function writeProject(string $path, string $line, string $vendor = 'vendor'): void
    {
        $dir = rtrim($this->dir . '/' . $path, '/');
        $package = $dir . '/' . $vendor . '/vimeo/psalm';
        mkdir($package, 0777, true);
        file_put_contents($dir . '/psalm.xml', '');
        file_put_contents($package . '/psalm', '');
        file_put_contents($package . '/psalm-mcp', $line . "\n");
    }

    /**
     * @param array<string, string> $env
     */
    private function launch(
        ?string $project,
        array $env = [],
        string $mode = 'mcp',
        string $launcher = __DIR__ . '/..',
        ?string $cwd = null,
    ): string
    {
        $nowhere = $this->dir . '/nowhere';
        $process = proc_open(
            [PHP_BINARY, $launcher . '/scripts/server.php', $mode, ...($project === null ? [] : [$project])],
            [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
            $pipes,
            $cwd ?? $this->dir,
            // no global Psalm
            $env + [
                'PATH' => '',
                'HOME' => $nowhere,
                'USERPROFILE' => $nowhere,
                'APPDATA' => $nowhere,
                'COMPOSER_HOME' => $nowhere,
                'SystemRoot' => (string) getenv('SystemRoot'),
            ],
        );
        self::assertIsResource($process);
        fwrite($pipes[0], self::CALL);
        fclose($pipes[0]);
        $output = (string) stream_get_contents($pipes[1]);
        proc_close($process);

        return $output;
    }
}
