<?php

declare(strict_types=1);

namespace Psalm\AgentPlugins\Tests;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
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

    private const INITIALIZE = '{"jsonrpc":"2.0","id":0,"method":"initialize","params":{"protocolVersion":"2025-06-18"}}'
        . "\n";

    private const LIST = '{"jsonrpc":"2.0","id":2,"method":"tools/list"}' . "\n";

    private const INSTALL = '{"jsonrpc":"2.0","id":3,"method":"tools/call","params":{"name":"psalm_install"}}' . "\n";

    /** A Composer that installs a Psalm whose --init writes psalm.xml, and whose MCP server echoes its input */
    private const COMPOSER = <<<'PHP'
        <?php
        file_put_contents('composer-args', implode(' ', array_slice($argv, 1)));
        mkdir('vendor/vimeo/psalm', 0777, true);
        file_put_contents('vendor/vimeo/psalm/psalm', '<?php if (in_array("--init", $argv, true)) {'
            . ' file_put_contents("psalm.xml", "<psalm errorLevel=\"3\"/>"); }');
        file_put_contents('vendor/vimeo/psalm/psalm-mcp', '<?php echo "psalm-mcp read: ", stream_get_contents(STDIN);');

        PHP;

    private string $dir;

    /** @var resource|null the launcher of start() */
    private $process = null;

    /** @var array<int, resource> */
    private array $pipes = [];

    /** What the launcher of start() printed after the last line request() returned */
    private string $output = '';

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
        if ($this->process !== null) {
            // after a failed assertion: the launcher exits once its input closes
            foreach ($this->pipes as $pipe) {
                fclose($pipe);
            }
            proc_close($this->process);
        }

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

    public function testRunsTheServersOfACheckoutOfPsalm(): void
    {
        $this->writeCheckout();

        self::assertSame("checkout\n", $this->launch($this->dir));
        self::assertSame("checkout language server\n", $this->launch($this->dir, mode: 'lsp'));
        self::assertSame("checkout\n", $this->launch($this->dir . '/src'));
    }

    public function testRunsACheckoutOfPsalmWithItsConfiguredVendorDirectory(): void
    {
        $this->writeCheckout(vendor: 'lib');
        file_put_contents($this->dir . '/composer.json', '{"name": "vimeo/psalm", "config": {"vendor-dir": "lib"}}');

        self::assertSame("checkout\n", $this->launch($this->dir));
    }

    public function testDoesNotTakeAnotherProjectWithAPsalmScriptForACheckoutOfPsalm(): void
    {
        $this->writeCheckout();
        file_put_contents($this->dir . '/composer.json', '{"name": "acme/app"}');

        $output = $this->launch($this->dir, input: self::LIST . self::CALL);

        self::assertStringContainsString('Psalm is not installed in', $output);
        self::assertStringContainsString('"name":"psalm_install"', $output);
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

    public function testOffersToInstallPsalmInAComposerProject(): void
    {
        file_put_contents($this->dir . '/composer.json', '{}');

        $output = $this->launch($this->dir, input: self::INITIALIZE . self::LIST . self::CALL);

        self::assertStringContainsString('"listChanged":true', $output);
        self::assertStringContainsString('"name":"psalm_install"', $output);
        self::assertStringContainsString('Or call psalm_install', $output);
    }

    public function testOffersToInstallPsalmOutsideAComposerProject(): void
    {
        $output = $this->launch($this->dir, input: self::LIST . self::CALL);

        self::assertStringContainsString('"name":"psalm_install"', $output);
        self::assertStringContainsString('Or call psalm_install', $output);
    }

    public function testDoesNotOfferToInstallPsalmInTheHomeDirectory(): void
    {
        $output = $this->launch($this->dir, ['HOME' => $this->dir], input: self::LIST . self::CALL);

        self::assertStringNotContainsString('psalm_install', $output);
    }

    public function testInstallsPsalmOutsideAComposerProject(): void
    {
        $bin = $this->writeComposer(self::COMPOSER);

        $output = $this->launch($this->dir, ['PATH' => $bin], input: self::INSTALL);

        self::assertStringContainsString('"isError":false', $output);
        self::assertStringContainsString('which created composer.json and composer.lock', $output);
    }

    public function testInstallsPsalmThenHandsTheClientOverToItsServer(): void
    {
        file_put_contents($this->dir . '/composer.json', '{}');
        $bin = $this->writeComposer(self::COMPOSER);

        $output = $this->launch($this->dir, ['PATH' => $bin], input: self::INSTALL . self::LIST);
        $lines = explode("\n", trim($output));

        self::assertSame('require --dev vimeo/psalm --no-interaction --no-progress --no-ansi', file_get_contents(
            $this->dir . '/composer-args',
        ));
        self::assertFileExists($this->dir . '/psalm.xml');
        self::assertCount(3, $lines, $output);
        self::assertStringContainsString('"isError":false', $lines[0]);
        self::assertStringContainsString('Created psalm.xml with `psalm --init`', $lines[0]);
        self::assertStringContainsString('errorLevel=\\"3\\"', $lines[0]);
        self::assertStringContainsString('until it is 1', $lines[0]);
        self::assertSame('{"jsonrpc":"2.0","method":"notifications/tools/list_changed"}', $lines[1]);
        // the request after the call goes to the server of the installed Psalm
        self::assertSame('psalm-mcp read: ' . trim(self::LIST), $lines[2]);
    }

    public function testHandsTheClientOverToAPsalmInstalledWhileItRuns(): void
    {
        $this->start($this->dir);

        self::assertStringContainsString('Psalm is not installed', $this->request(self::INITIALIZE . self::CALL, 2)[1]);

        // the agent or the user installs Psalm
        $this->writeProject('', 'project');
        $lines = $this->request(self::CALL, 3);

        self::assertStringContainsString('"isError":false', $lines[0]);
        self::assertStringContainsString('Psalm is installed in the project now', $lines[0]);
        self::assertSame('{"jsonrpc":"2.0","method":"notifications/tools/list_changed"}', $lines[1]);
        self::assertSame('project', $lines[2]);
        $this->stop();
    }

    public function testKeepsTheConfigOfTheProject(): void
    {
        file_put_contents($this->dir . '/composer.json', '{}');
        file_put_contents($this->dir . '/psalm.xml.dist', '');
        $bin = $this->writeComposer(self::COMPOSER);

        $output = $this->launch($this->dir, ['PATH' => $bin], input: self::INSTALL);

        self::assertStringContainsString('"isError":false', $output);
        self::assertFileDoesNotExist($this->dir . '/psalm.xml');
    }

    public function testSaysWhenTheInstalledPsalmHasNoMcpServer(): void
    {
        file_put_contents($this->dir . '/composer.json', '{}');
        $bin = $this->writeComposer(self::COMPOSER . 'unlink("vendor/vimeo/psalm/psalm-mcp");');

        $output = $this->launch($this->dir, ['PATH' => $bin], input: self::INSTALL . self::LIST . self::CALL);
        $lines = explode("\n", trim($output));

        self::assertCount(4, $lines, $output);
        self::assertStringContainsString('has no MCP server', $lines[0]);
        self::assertStringContainsString('list_changed', $lines[1]);
        self::assertStringNotContainsString('psalm_install', $lines[2]);
        self::assertStringContainsString('has no MCP server', $lines[3]);
    }

    public function testSaysWhenACheckoutOfPsalmHasNoDependencies(): void
    {
        $this->writeCheckout();
        unlink($this->dir . '/vendor/autoload.php');

        $output = $this->launch($this->dir, input: self::LIST . self::CALL);

        self::assertStringContainsString('Install them with `composer install`', $output);
        self::assertStringNotContainsString('psalm_install', $output);
    }

    public function testSaysWhenComposerFails(): void
    {
        file_put_contents($this->dir . '/composer.json', '{}');
        $bin = $this->writeComposer('<?php fwrite(STDERR, "Your requirements could not be resolved"); exit(2);');

        $output = $this->launch($this->dir, ['PATH' => $bin], input: self::INSTALL . self::LIST);

        self::assertStringContainsString('Your requirements could not be resolved', $output);
        self::assertStringContainsString('"isError":true', $output);
        self::assertStringNotContainsString('list_changed', $output);
        // it can be called again
        self::assertStringContainsString('"name":"psalm_install"', $output);
    }

    public function testSaysWhenComposerIsMissing(): void
    {
        file_put_contents($this->dir . '/composer.json', '{}');

        self::assertStringContainsString('Composer is not on the PATH', $this->launch($this->dir, input: self::INSTALL));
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

    public function testRunsTheMcpServerOfATool(): void
    {
        // an older Psalm left in vendor/ after the project moved Psalm to a bamarni-bin tool
        $this->writeProject('', 'project');
        unlink($this->dir . '/vendor/vimeo/psalm/psalm-mcp');
        $this->writeProject('vendor-bin/psalm', 'tool');

        self::assertSame("tool\n", $this->launch($this->dir));
    }

    public function testDoesNotRunAGlobalPsalmInPlaceOfThatOfTheProject(): void
    {
        $this->writeProject('project', 'project');
        unlink($this->dir . '/project/vendor/vimeo/psalm/psalm-mcp');
        $this->writeProject('global', 'global');

        $output = $this->launch($this->dir . '/project', ['COMPOSER_HOME' => $this->dir . '/global']);

        self::assertStringContainsString('has no MCP server', $output);
        self::assertStringContainsString('`composer require --dev vimeo/psalm:^7`', $output);
    }

    public function testPrintsTheSkillOfThePsalmItRuns(): void
    {
        // an older Psalm, with a skill but without an MCP server
        $this->writeProject('', 'project');
        unlink($this->dir . '/vendor/vimeo/psalm/psalm-mcp');
        $old = $this->writeSkill('vendor/vimeo/psalm');
        self::assertSame($old, $this->launch($this->dir, mode: 'skill'));

        $this->writeProject('vendor-bin/psalm', 'tool');
        $tool = $this->writeSkill('vendor-bin/psalm/vendor/vimeo/psalm');
        self::assertSame($tool, $this->launch($this->dir, mode: 'skill'));
    }

    public function testPrintsTheSkillInTheVendorDirectoryOfTheProject(): void
    {
        $this->writeProject('', 'project', 'lib');
        file_put_contents($this->dir . '/composer.json', '{"config": {"vendor-dir": "lib"}}');
        $skill = $this->writeSkill('lib/vimeo/psalm');

        self::assertSame($skill, $this->launch($this->dir, mode: 'skill'));
    }

    public function testPrintsTheSkillOfThePsalmOnThePath(): void
    {
        mkdir($this->dir . '/project');
        file_put_contents($this->dir . '/project/psalm.xml', '');
        mkdir($this->dir . '/elsewhere/bin', 0777, true);
        file_put_contents($this->dir . '/elsewhere/bin/psalm-mcp', '');
        $skill = $this->writeSkill('elsewhere/vimeo/psalm');

        self::assertSame($skill, $this->launch(
            $this->dir . '/project',
            ['PATH' => $this->dir . '/elsewhere/bin'],
            'skill',
        ));
        self::assertSame($skill, $this->launch($this->dir . '/project', ['PATH' => 'elsewhere/bin'], 'skill'));
    }

    public function testRunsThePsalmOfARelativeDirectoryOnThePath(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('Windows does not run a shell script');
        }

        mkdir($this->dir . '/project');
        file_put_contents($this->dir . '/project/psalm.xml', '');
        mkdir($this->dir . '/bin');
        file_put_contents($this->dir . '/bin/psalm-mcp', "#!/bin/sh\necho relative\n");
        chmod($this->dir . '/bin/psalm-mcp', 0755);

        self::assertSame("relative\n", $this->launch($this->dir . '/project', ['PATH' => 'bin']));
    }

    public function testPrintsNoSkillForAPharOrWithoutPsalm(): void
    {
        file_put_contents($this->dir . '/psalm.xml', '');
        self::assertSame('', $this->launch($this->dir, mode: 'skill'));

        mkdir($this->dir . '/vendor/psalm/phar', 0777, true);
        file_put_contents($this->dir . '/vendor/psalm/phar/psalm.phar', '');
        self::assertSame('', $this->launch($this->dir, mode: 'skill'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideUpdateCommands(): iterable
    {
        yield 'bamarni-bin' => ['vendor-bin/psalm', '`composer bin psalm require --dev vimeo/psalm:^7`'];
        yield 'tools' => ['tools/psalm', '`composer require --dev vimeo/psalm:^7 --working-dir=tools/psalm`'];
    }

    #[DataProvider('provideUpdateCommands')]
    public function testSaysHowToUpdateThePsalmOfATool(string $path, string $command): void
    {
        file_put_contents($this->dir . '/composer.json', '{}');
        $this->writeProject($path, 'tool');
        file_put_contents($this->dir . '/' . $path . '/composer.json', '{}');
        unlink($this->dir . '/' . $path . '/vendor/vimeo/psalm/psalm-mcp');

        self::assertStringContainsString($command, $this->launch($this->dir));
    }

    public function testSaysHowToUpdateThePsalmOfAConfiguredVendorDirectory(): void
    {
        file_put_contents($this->dir . '/composer.json', '{"config": {"vendor-dir": "lib/vendor"}}');
        $this->writeProject('', 'project', 'lib/vendor');
        unlink($this->dir . '/lib/vendor/vimeo/psalm/psalm-mcp');

        self::assertStringContainsString('`composer require --dev vimeo/psalm:^7`', $this->launch($this->dir));
    }

    public function testSaysWhenACheckoutOfPsalmHasNoMcpServer(): void
    {
        $this->writeCheckout();
        unlink($this->dir . '/psalm-mcp');

        $output = $this->launch($this->dir, input: self::LIST . self::CALL);

        self::assertStringContainsString('has no MCP server: switch to a branch of Psalm 7.25 or later', $output);
        self::assertStringNotContainsString('psalm_install', $output);
        self::assertSame("checkout language server\n", $this->launch($this->dir, mode: 'lsp'));
    }

    private function writeComposer(string $code): string
    {
        $bin = $this->dir . '/bin';
        mkdir($bin);
        file_put_contents($bin . '/composer.phar', $code);

        return $bin;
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
     * @return string what the launcher prints for the skill
     */
    private function writeSkill(string $package): string
    {
        $dir = $this->dir . '/' . $package;
        mkdir($dir . '/skills/psalm', 0777, true);
        file_put_contents($dir . '/skills/psalm/SKILL.md', '');

        return realpath($dir . '/skills/psalm/SKILL.md') . "\n";
    }

    /** A clone of vimeo/psalm, whose dependencies Composer installed */
    private function writeCheckout(string $vendor = 'vendor'): void
    {
        mkdir($this->dir . '/' . $vendor, 0777, true);
        mkdir($this->dir . '/.git');
        mkdir($this->dir . '/src');
        file_put_contents($this->dir . '/composer.json', '{"name": "vimeo/psalm"}');
        file_put_contents($this->dir . '/psalm.xml.dist', '');
        file_put_contents($this->dir . '/' . $vendor . '/autoload.php', '');
        file_put_contents($this->dir . '/psalm', '');
        file_put_contents($this->dir . '/psalm-mcp', "checkout\n");
        file_put_contents($this->dir . '/psalm-language-server', "checkout language server\n");
    }

    /**
     * Starts the launcher for a client that sends requests, reads the answers, and changes the project in between
     */
    private function start(string $project): void
    {
        $nowhere = $this->dir . '/nowhere';
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/../scripts/server.php', 'mcp', $project],
            [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
            $this->pipes,
            $this->dir,
            [
                'PATH' => '',
                'HOME' => $nowhere,
                'USERPROFILE' => $nowhere,
                'APPDATA' => $nowhere,
                'COMPOSER_HOME' => $nowhere,
                'SystemRoot' => (string) getenv('SystemRoot'),
            ],
        );
        self::assertIsResource($process);
        $this->process = $process;
        $this->output = '';
    }

    /**
     * @return list<string> the lines the launcher answers, fewer when it doesn't print them within 30 seconds, which
     *                      fails the test instead of hanging it (not on Windows, which can't select on a pipe)
     */
    private function request(string $input, int $count): array
    {
        fwrite($this->pipes[0], $input);
        fflush($this->pipes[0]);
        $deadline = microtime(true) + 30;
        while (substr_count($this->output, "\n") < $count) {
            $read = [$this->pipes[1]];
            $write = $except = null;
            $wait = max(0, $deadline - microtime(true));
            if (PHP_OS_FAMILY !== 'Windows'
                && stream_select($read, $write, $except, (int) $wait, (int) (fmod($wait, 1) * 1_000_000)) !== 1
            ) {
                break;
            }
            $chunk = fread($this->pipes[1], 8192);
            if ($chunk === false || $chunk === '') {
                break;
            }
            $this->output .= $chunk;
        }

        $lines = [];
        while (count($lines) < $count && ($end = strpos($this->output, "\n")) !== false) {
            $lines[] = rtrim(substr($this->output, 0, $end), "\r");
            $this->output = substr($this->output, $end + 1);
        }

        return $lines;
    }

    /**
     * Closes the input of the launcher, and checks that it said nothing more
     */
    private function stop(): void
    {
        fclose($this->pipes[0]);
        $rest = $this->output . stream_get_contents($this->pipes[1]);
        fclose($this->pipes[1]);
        fclose($this->pipes[2]);
        $this->pipes = [];
        self::assertIsResource($this->process);
        proc_close($this->process);
        $this->process = null;
        self::assertSame('', $rest);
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
        string $input = self::CALL,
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
        fwrite($pipes[0], $input);
        fclose($pipes[0]);
        $output = (string) stream_get_contents($pipes[1]);
        proc_close($process);

        return $output;
    }
}
