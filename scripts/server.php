<?php

declare(strict_types=1);

const USAGE = <<<'TXT'
Usage: php server.php mcp|lsp|skill [PROJECT_DIR]

Starts the Psalm of a PHP project as an MCP server (mcp) or a language server (lsp), on stdin and stdout, or prints the
path of the SKILL.md that this Psalm ships (skill).
It looks for Psalm in the project (itself in a checkout of Psalm, vendor/vimeo/psalm, psalm/phar, vendor-bin/*,
tools/*), in the global Composer packages, on the PATH, then for a psalm.phar in the directory above this script.
PROJECT_DIR defaults to $CLAUDE_PROJECT_DIR, $COPILOT_SESSION_CWD, the current directory, then $PWD, leaving out the
directory of the plugin. Arguments after PROJECT_DIR are passed on to the server. In a project without Psalm, the MCP
server offers the tool psalm_install, which installs Psalm with Composer (creating composer.json in a directory without
one) and creates its psalm.xml. Without Psalm, the MCP server looks for it again at each request, and hands the client
over to the Psalm MCP server once there is one.

Environment:
  PSALM_PROJECT_DIR  The directory of the project, instead of PROJECT_DIR
  PSALM_PHP          The PHP binary that runs Psalm

TXT;

/**
 * The project root: the closest directory from the start up that has a composer.json or a psalm.xml. It stays in the
 * Git repository of the start, so that the Psalm of a directory above the project never runs, and in the directories
 * of the start's owner, so that neither does the one another user put in a shared directory. It is no root directory
 * above the start either, since PHP doesn't know the owners on Windows.
 */
function findProjectRoot(string $start): string
{
    $dir = $start;
    while (true) {
        if (isProject($dir)) {
            return $dir;
        }

        if (file_exists($dir . '/.git')
            || dirname($dir) === $dir
            || dirname($dir, 2) === dirname($dir)
            || !isInGitRepository(dirname($dir))
            || fileowner(dirname($dir)) !== fileowner($start)
        ) {
            return $start;
        }

        $dir = dirname($dir);
    }
}

function isProject(string $dir): bool
{
    return is_file($dir . '/composer.json') || is_file($dir . '/psalm.xml') || is_file($dir . '/psalm.xml.dist');
}

/**
 * Doesn't use glob(), which reads a `[` of the path as a pattern
 *
 * @return list<string> the directories in the directory, without hidden ones
 */
function getDirectories(string $dir): array
{
    $directories = [];
    foreach (is_dir($dir) ? (scandir($dir) ?: []) : [] as $name) {
        if (!str_starts_with($name, '.') && is_dir($dir . '/' . $name)) {
            $directories[] = $dir . '/' . $name;
        }
    }

    return $directories;
}

/**
 * @return list<string> the directories up to two levels below that have a psalm.xml, only in the root of a Git
 *                      repository: other directories, such as one for downloads, hold unrelated projects
 */
function findProjectsBelow(string $dir): array
{
    if (!file_exists($dir . '/.git')) {
        return [];
    }

    $projects = [];
    foreach (getDirectories($dir) as $child) {
        if (!isPartOfRepository($child, $dir)) {
            continue;
        }
        foreach ([$child, ...getDirectories($child)] as $project) {
            if ((is_file($project . '/psalm.xml') || is_file($project . '/psalm.xml.dist'))
                && isPartOfRepository($project, $dir)
            ) {
                $projects[] = $project;
            }
        }
    }

    return $projects;
}

/**
 * Whether the directory belongs to the Git repository: it is no dependency, no other repository, has the same owner,
 * and isn't reached through a symlink
 */
function isPartOfRepository(string $dir, string $repository): bool
{
    return !in_array(basename($dir), ['vendor', 'node_modules'], true)
        && !file_exists($dir . '/.git')
        && fileowner($dir) === fileowner($repository)
        && strtr((string) realpath($dir), '\\', '/') === strtr($dir, '\\', '/');
}

function isInGitRepository(string $dir): bool
{
    for (; dirname($dir) !== $dir; $dir = dirname($dir)) {
        if (file_exists($dir . '/.git')) {
            return true;
        }
    }

    return file_exists($dir . '/.git');
}

/**
 * Whether the path exists in the directory, also after following symlinks
 */
function isInside(string $path, string $dir): bool
{
    $path = realpath($path);

    return $path !== false && str_starts_with(strtr($path, '\\', '/') . '/', strtr($dir, '\\', '/') . '/');
}

/**
 * @return array<array-key, mixed>|null the composer.json of the project
 */
function readComposerJson(string $root): ?array
{
    $composer = is_file($root . '/composer.json')
        ? json_decode((string) file_get_contents($root . '/composer.json'), true)
        : null;

    return is_array($composer) ? $composer : null;
}

/**
 * @return string the vendor directory of the project, relative to it
 */
function getVendorDir(string $root): string
{
    $vendor_dir = readComposerJson($root)['config']['vendor-dir'] ?? null;

    return is_string($vendor_dir) ? $vendor_dir : 'vendor';
}

/**
 * Whether the project is Psalm itself, which Composer can't install as its own dependency
 */
function isPsalmCheckout(string $root): bool
{
    return (readComposerJson($root)['name'] ?? null) === 'vimeo/psalm' && is_file($root . '/psalm');
}

/**
 * @return list<string> the directories that may hold a Composer installation of Psalm, best first
 */
function getVendorDirs(string $root): array
{
    $vendor_dir = getVendorDir($root);
    $dirs = isInside($root . '/' . $vendor_dir, $root) ? [realpath($root . '/' . $vendor_dir)] : [];
    foreach ([...getDirectories($root . '/vendor-bin'), ...getDirectories($root . '/tools')] as $dir) {
        if (isInside($dir . '/vendor', $root) && !file_exists($dir . '/.git')) {
            $dirs[] = $dir . '/vendor';
        }
    }
    if (isInside($root . '/tools/vendor', $root)) {
        $dirs[] = $root . '/tools/vendor';
    }

    $home = getenv('COMPOSER_HOME');
    $user_home = getenv('HOME') ?: getenv('USERPROFILE');
    foreach ([
        is_string($home) && $home !== '' ? $home : null,
        is_string($user_home) ? $user_home . '/.composer' : null,
        is_string($user_home) ? $user_home . '/.config/composer' : null,
        is_string(getenv('APPDATA')) ? getenv('APPDATA') . '/Composer' : null,
    ] as $global) {
        if ($global !== null) {
            $dirs[] = $global . '/vendor';
        }
    }

    return $dirs;
}

/**
 * @return list<string>|null the command that starts the server, null when Psalm isn't installed
 */
function findServer(string $mode, string $root, ?string &$problem): ?array
{
    $php = getenv('PSALM_PHP') ?: PHP_BINARY;
    if (isPsalmCheckout($root)) {
        if (!is_file($root . '/' . getVendorDir($root) . '/autoload.php')) {
            $problem = 'The dependencies of Psalm are not installed in ' . $root . '. Install them with'
                . ' `composer install`, ' . ($mode === 'mcp'
                    ? 'and call psalm_check again.'
                    : 'and restart the agent.');
            return null;
        }
        if ($mode === 'lsp') {
            return [$php, $root . '/psalm-language-server'];
        }
        if (is_file($root . '/psalm-mcp')) {
            return [$php, $root . '/psalm-mcp'];
        }
        $problem = 'The Psalm in ' . $root . ' has no MCP server: switch to a branch of Psalm 7.25 or later.';
        return null;
    }

    $outdated = null;
    foreach (getVendorDirs($root) as $vendor_dir) {
        // another Psalm of the project may serve, but not one outside it, whose version the project doesn't choose
        if ($outdated !== null && !isInside($vendor_dir, $root)) {
            break;
        }

        $package = $vendor_dir . '/vimeo/psalm';
        if (is_file($package . '/psalm')) {
            if ($mode === 'lsp') {
                return [$php, $package . '/psalm-language-server'];
            }
            if (is_file($package . '/psalm-mcp')) {
                return [$php, $package . '/psalm-mcp'];
            }
            // such as an older Psalm left in vendor/ after the project moved Psalm to a bamarni-bin tool
            $outdated ??= $vendor_dir;
            continue;
        }

        $phar = $vendor_dir . '/psalm/phar/psalm.phar';
        if (is_file($phar)) {
            return [$php, $phar, $mode === 'lsp' ? '--language-server' : '--mcp'];
        }
    }

    if ($outdated !== null) {
        $problem = 'The Psalm in ' . $outdated . '/vimeo/psalm has no MCP server: update it to the latest Psalm 7'
            . ' with `' . getUpdateCommand($outdated, $root) . '`.';
        return null;
    }

    $path = getenv('PATH');
    foreach (is_string($path) ? explode(PATH_SEPARATOR, $path) : [] as $dir) {
        // the server runs in another directory, where a relative one would be another
        $dir = $dir === '' ? false : realpath($dir);
        if ($dir === false) {
            continue;
        }
        foreach ($mode === 'lsp' ? ['psalm-language-server'] : ['psalm-mcp'] as $name) {
            if (is_file($dir . '/' . $name)) {
                return [$dir . '/' . $name];
            }
        }
        foreach (['psalm', 'psalm.phar'] as $name) {
            if (is_file($dir . '/' . $name)) {
                return [$dir . '/' . $name, $mode === 'lsp' ? '--language-server' : '--mcp'];
            }
        }
    }

    // the PHAR that an MCP bundle or the container image ships beside the launcher
    $bundled = dirname(__DIR__) . '/psalm.phar';
    if (is_file($bundled)) {
        return [$php, $bundled, $mode === 'lsp' ? '--language-server' : '--mcp'];
    }

    $problem = 'Psalm is not installed in ' . $root . '. Install it with `composer require --dev vimeo/psalm`, then'
        . ' create its config with `vendor/bin/psalm --init`, '
        . ($mode === 'mcp'
            ? 'and call psalm_check again: the Psalm tools replace this one then, without a restart.'
            : 'and restart the agent.');
    return null;
}

/**
 * The command that updates the Psalm of the vendor directory: that of a bamarni-bin or tools/ project updates it there,
 * since requiring Psalm in the project itself brings back the conflicts that such a directory avoids
 */
function getUpdateCommand(string $vendor_dir, string $root): string
{
    if (!isInside($vendor_dir, $root)) {
        return 'composer global require vimeo/psalm:^7';
    }

    $dir = (string) realpath(dirname($vendor_dir));
    // the root, or a vendor-dir of its composer.json, such as lib/vendor
    if ($dir === $root || !is_file($dir . '/composer.json')) {
        return 'composer require --dev vimeo/psalm:^7';
    }

    $relative = strtr(substr($dir, strlen($root) + 1), '\\', '/');

    return dirname($relative) === 'vendor-bin'
        ? 'composer bin ' . basename($relative) . ' require --dev vimeo/psalm:^7'
        : 'composer require --dev vimeo/psalm:^7 --working-dir=' . $relative;
}

/**
 * @return string|null the directory of the Psalm package of the project: the project itself in a checkout of Psalm,
 *                     else the one Composer installed
 */
function findPackage(string $root): ?string
{
    if (isPsalmCheckout($root)) {
        return $root;
    }

    foreach (getVendorDirs($root) as $vendor_dir) {
        if (is_file($vendor_dir . '/vimeo/psalm/psalm')) {
            return $vendor_dir . '/vimeo/psalm';
        }
    }

    return null;
}

/**
 * @param list<string>|null $command the command of the MCP server, null when Psalm isn't installed or has none
 * @return string|null the SKILL.md of the Psalm that the command runs, else of the one that the project has
 */
function findSkill(?array $command, string $root): ?string
{
    $packages = [];
    foreach ($command ?? [] as $argument) {
        if (in_array(basename($argument), ['psalm-mcp', 'psalm'], true)) {
            $dir = dirname((string) realpath($argument));
            // the package, or the vendor/bin of Composer
            $packages = [$dir, dirname($dir) . '/vimeo/psalm'];
        }
    }
    if ($command === null) {
        $packages = [findPackage($root)];
    }

    foreach ($packages as $package) {
        $skill = $package === null ? false : realpath($package . '/skills/psalm/SKILL.md');
        if ($skill !== false) {
            return $skill;
        }
    }

    return null;
}

/**
 * Whether psalm_install may install Psalm: in a directory that has no Psalm, a Composer project or not (Composer
 * creates its composer.json), but not in the home directory or a root directory, where composer.json and vendor/ would
 * belong to no project
 */
function isInstallable(string $root): bool
{
    foreach ([getenv('HOME'), getenv('USERPROFILE')] as $home) {
        if (is_string($home) && $home !== '' && realpath($home) === $root) {
            return false;
        }
    }

    return dirname($root) !== $root && findPackage($root) === null;
}

/**
 * @return list<string>|null the command that runs Composer, null when it isn't on the PATH
 */
function findComposer(): ?array
{
    $path = getenv('PATH');
    foreach (is_string($path) ? explode(PATH_SEPARATOR, $path) : [] as $dir) {
        if (is_file($dir . '/composer.phar')) {
            return [getenv('PSALM_PHP') ?: PHP_BINARY, $dir . '/composer.phar'];
        }
        $name = PHP_OS_FAMILY === 'Windows' ? 'composer.bat' : 'composer';
        if (is_file($dir . '/' . $name)) {
            return [$dir . '/' . $name];
        }
    }

    return null;
}

/**
 * Runs a command in the project, without the input of the MCP client, and keeps what it prints out of the output
 * that goes to the client
 *
 * @param list<string> $command
 */
function runInProject(array $command, string $root, ?string &$output): int
{
    $process = @proc_open($command, [['pipe', 'r'], ['pipe', 'w'], ['redirect', 1]], $pipes, $root);
    if (!is_resource($process)) {
        $output = 'Could not run ' . implode(' ', $command);
        return 1;
    }

    fclose($pipes[0]);
    $output = trim((string) stream_get_contents($pipes[1]));
    fclose($pipes[1]);

    return proc_close($process);
}

/**
 * The last lines of what a command printed: the error of a failed Composer run is at the end
 */
function getTail(string $output): string
{
    return implode("\n", array_slice(explode("\n", $output), -30));
}

/**
 * What the agent must know about the errorLevel that `psalm --init` picked: it is the level at which the project has
 * few errors now, so a messy project gets a lenient one, which hides real bugs
 */
function getLevelNote(string $config): string
{
    $level = preg_match('/\berrorLevel="([1-8])"/', $config, $matches) === 1 ? (int) $matches[1] : 2;
    if ($level === 1) {
        return ' Its errorLevel is 1, the strictest: every issue Psalm finds is an error.';
    }

    return ' It picked errorLevel="' . $level . '" from the issues the project has now. That is where the project'
        . ' starts, not where it stays: the issues of the stricter levels, from 1 to ' . ($level - 1) . ', are'
        . ' only INFO in what psalm_check reports, or not reported at all, and they are not minor: they are bugs'
        . ' and possible vulnerabilities like any error, such as a value that may be null, or a call on a mixed'
        . ' value, which the taint analysis can\'t follow. Fix those of the files you change like errors. When your'
        . ' task is done, tell the user the level, and offer to bring the project to errorLevel 1; when the request'
        . ' is about Psalm, a cleanup or strictness, or the user agrees, lower errorLevel by one each time the'
        . ' project passes, and fix what the new level reports, until it is 1.';
}

/**
 * Installs Psalm in the project with Composer and creates its config, for the tool psalm_install
 *
 * @return array{string, bool, list<string>|null} what to tell the agent, whether it is an error, and the command of
 *                                                 the Psalm MCP server when there is one now
 */
function installPsalm(string $root): array
{
    $composer = findComposer();
    if ($composer === null) {
        return ['Composer is not on the PATH. Install it (https://getcomposer.org/download/), then call psalm_install'
            . ' again.', true, null];
    }

    $created = !is_file($root . '/composer.json');
    $require = [...$composer, 'require', '--dev', 'vimeo/psalm', '--no-interaction', '--no-progress', '--no-ansi'];
    if (runInProject($require, $root, $output) !== 0 || ($package = findPackage($root)) === null) {
        return ['`composer require --dev vimeo/psalm` failed in ' . $root . ":\n" . getTail((string) $output), true,
            null];
    }

    $done = 'Installed Psalm in ' . $root . ' with `composer require --dev vimeo/psalm`, which '
        . ($created ? 'created' : 'changed') . ' composer.json and composer.lock.';
    if (!is_file($root . '/psalm.xml') && !is_file($root . '/psalm.xml.dist')) {
        $init = [getenv('PSALM_PHP') ?: PHP_BINARY, $package . '/psalm', '--init'];
        $done .= runInProject($init, $root, $output) === 0 && is_file($root . '/psalm.xml')
            ? ' Created psalm.xml with `psalm --init`.' . getLevelNote((string) file_get_contents($root . '/psalm.xml'))
            : ' `psalm --init` could not create psalm.xml: ' . getTail((string) $output);
    }

    $command = findServer('mcp', $root, $problem);
    if ($command === null) {
        return [$done . "\n" . $problem, true, null];
    }

    return [$done . "\nThe Psalm tools (psalm_check, psalm_trace, psalm_inspect, …) replace this one now: list the"
        . ' tools again if they are missing. Read the Psalm skill before you use them. A language server of Psalm'
        . ' starts when the agent restarts.', false, $command];
}

/**
 * A line of the MCP client, read one byte at a time so that the rest stays in stdin for the Psalm MCP server
 */
function readMessage(): ?string
{
    $line = '';
    while (($byte = fread(STDIN, 1)) !== false && $byte !== '') {
        if ($byte === "\n") {
            return $line;
        }
        $line .= $byte;
    }

    return $line === '' ? null : $line;
}

/**
 * @param array<string, mixed> $message
 */
function send(array $message): void
{
    echo json_encode(['jsonrpc' => '2.0', ...$message], JSON_UNESCAPED_SLASHES), "\n";
}

/**
 * The answer to a call of a tool. Once psalm_install installed Psalm, it sets $command when that Psalm has an MCP
 * server to hand the client over to, else $problem to what is missing now.
 *
 * @param array<array-key, mixed> $message
 * @param list<string>|null $command
 * @return array<string, mixed>
 */
function callTool(array $message, string &$problem, ?string $install_root, ?array &$command): array
{
    if ($install_root === null || ($message['params']['name'] ?? null) !== 'psalm_install') {
        $text = $install_root === null
            ? $problem
            : $problem . ' Or call psalm_install, after the user agreed, to do it now.';
        return ['content' => [['type' => 'text', 'text' => $text]], 'isError' => true];
    }

    [$text, $error, $command] = installPsalm($install_root);
    if (findPackage($install_root) !== null) {
        // also without an MCP server: there is nothing left to install
        $problem = $text;
    }

    return ['content' => [['type' => 'text', 'text' => $text]], 'isError' => $error];
}

/**
 * An MCP server whose tool psalm_check says what is missing, so that the agent can tell the user.
 *
 * With the root of the project, it looks for Psalm there again at each request, since the agent or the user may
 * install it while the agent runs: once there is a Psalm MCP server, it answers the request, tells the client that the
 * tools changed, and hands the client over to that server. While the project has no Psalm, its tool psalm_install
 * installs Psalm there.
 *
 * @return list<string> the command of the Psalm MCP server, once there is one
 */
function serveProblem(string $problem, ?string $root = null): array
{
    stream_set_read_buffer(STDIN, 0);
    $installable = $root !== null && isInstallable($root);
    while (($line = readMessage()) !== null) {
        $message = json_decode($line, true);
        if (!is_array($message) || !isset($message['id'], $message['method'])) {
            continue;
        }

        $listed = $installable;
        $command = null;
        if ($root !== null && $message['method'] !== 'initialize') {
            $command = findServer('mcp', $root, $missing);
            if ($command === null) {
                $problem = (string) $missing;
                $installable = isInstallable($root);
            }
        }

        $tools = [[
            'name' => 'psalm_check',
            'description' => 'Psalm is not available in this project: call this tool to see why.',
            'inputSchema' => ['type' => 'object', 'properties' => new stdClass()],
        ]];
        if ($installable) {
            $tools[] = [
                'name' => 'psalm_install',
                'title' => 'Install Psalm',
                'description' => 'Installs Psalm in the project with `composer require --dev vimeo/psalm`, which'
                    . ' changes composer.json and composer.lock (and creates them in a directory without'
                    . ' composer.json) and runs the Composer scripts of the project, and'
                    . ' creates its psalm.xml with `psalm --init` if there is none. Call it only after the user'
                    . ' agreed. Then the Psalm tools are available.',
                'inputSchema' => ['type' => 'object', 'properties' => new stdClass()],
                'annotations' => [
                    'readOnlyHint' => false,
                    'destructiveHint' => false,
                    'idempotentHint' => true,
                    'openWorldHint' => true,
                ],
            ];
        }

        if ($command !== null) {
            // installed while the agent runs, by the agent or the user
            $text = 'Psalm is installed in the project now: the Psalm tools (psalm_check, psalm_trace, psalm_inspect,'
                . ' …) replace this one. List the tools again if they are missing, read the Psalm skill, and call'
                . ' psalm_check again. A language server of Psalm starts when the agent restarts.';
            $result = match ($message['method']) {
                'tools/call' => ['content' => [['type' => 'text', 'text' => $text]], 'isError' => false],
                'tools/list' => ['tools' => $tools],
                default => new stdClass(),
            };
        } elseif ($message['method'] === 'tools/call') {
            $result = callTool($message, $problem, $installable ? $root : null, $command);
            if ($root !== null && $command === null) {
                $installable = isInstallable($root);
            }
        } else {
            $result = match ($message['method']) {
                'initialize' => [
                    'protocolVersion' => is_string($message['params']['protocolVersion'] ?? null)
                        ? $message['params']['protocolVersion']
                        : '2025-06-18',
                    'capabilities' => ['tools' => ['listChanged' => true]],
                    'serverInfo' => ['name' => 'psalm', 'version' => '0'],
                ],
                'tools/list' => ['tools' => $tools],
                default => new stdClass(),
            };
        }

        send(['id' => $message['id'], 'result' => $result]);
        if ($command !== null || ($installable !== $listed && $message['method'] !== 'tools/list')) {
            // the tools of the Psalm MCP server come, or psalm_install comes or goes
            send(['method' => 'notifications/tools/list_changed']);
        }
        if ($command !== null) {
            return $command;
        }
    }

    exit(0);
}

/** @var list<string> $argv */
$mode = $argv[1] ?? '';
if (!in_array($mode, ['mcp', 'lsp', 'skill'], true)) {
    fwrite(in_array($mode, ['-h', '--help'], true) ? STDOUT : STDERR, USAGE);
    exit($mode === '-h' || $mode === '--help' ? 0 : 1);
}

// agents that don't know a placeholder of a plugin pass it as it is
$start = getenv('PSALM_PROJECT_DIR') ?: $argv[2] ?? '';
if ($start === '' || str_starts_with($start, '${')) {
    // the directory of the agent's session: Copilot CLI starts servers in the directory of the plugin
    $start = false;
    $plugin = (string) realpath(dirname(__DIR__));
    foreach ([getenv('CLAUDE_PROJECT_DIR'), getenv('COPILOT_SESSION_CWD'), getcwd(), getenv('PWD')] as $dir) {
        if (is_string($dir) && $dir !== '' && is_dir($dir) && !isInside($dir, $plugin)) {
            $start = $dir;
            break;
        }
    }
}
$start = is_string($start) ? realpath($start) : false;
if ($start === false) {
    fwrite(STDERR, "The project directory does not exist\n");
    exit(1);
}

$root = findProjectRoot($start);
$problem = null;
// the project where Psalm may be installed while the agent runs
$retry_root = null;
$projects = isProject($root) ? [] : findProjectsBelow($root);
if (count($projects) === 1) {
    $root = $projects[0];
}
if (((int) fileperms($root) & 01002) === 01002) {
    // the sticky bit, as of /tmp: every user can put a Psalm there
    $command = null;
    $problem = $root . ' is shared with other users. Start the agent in the directory of a project.';
} elseif (count($projects) > 1) {
    $command = null;
    $problem = 'There are several projects in ' . $root . ': ' . implode(', ', $projects) . '. Set the environment'
        . ' variable PSALM_PROJECT_DIR to one of them, and restart the agent.';
} else {
    $command = findServer($mode === 'lsp' ? 'lsp' : 'mcp', $root, $problem);
    $retry_root = $root;
}

if ($mode === 'skill') {
    // no root to look in when the project is unclear or shared
    $skill = $retry_root === null ? null : findSkill($command, $root);
    if ($skill === null) {
        fwrite(STDERR, ($problem ?? 'Found no skill of the Psalm that runs here: ' . implode(' ', $command ?? [])) . "\n");
        exit(1);
    }
    echo $skill, "\n";
    exit(0);
}

if ($command === null) {
    if ($mode !== 'mcp') {
        fwrite(STDERR, $problem . "\n");
        exit(1);
    }
    $command = serveProblem((string) $problem, $retry_root);
}

$process = @proc_open([...$command, ...array_slice($argv, 3)], [STDIN, STDOUT, STDERR], $pipes, $root);
if (!is_resource($process)) {
    $problem = 'Could not run ' . implode(' ', $command);
    if ($mode === 'mcp') {
        serveProblem($problem);
    }
    fwrite(STDERR, $problem . "\n");
    exit(1);
}

exit(proc_close($process));
