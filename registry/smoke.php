<?php

declare(strict_types=1);

const USAGE = <<<'TXT'
Usage: php registry/smoke.php COMMAND [ARGS...]

Creates a PHP project without Psalm, starts the MCP server with COMMAND in it ({project} in the arguments is replaced
with its directory), checks a file of the project with psalm_check, and fails unless the server answers without an
error.

TXT;

/** @var list<string> $argv */
if (count($argv) < 2) {
    fwrite(STDERR, USAGE);
    exit(1);
}

$project = sys_get_temp_dir() . '/psalm-smoke-' . bin2hex(random_bytes(4));
mkdir($project . '/src', 0777, true);
$project = (string) realpath($project);
file_put_contents($project . '/psalm.xml', <<<'XML'
<?xml version="1.0"?>
<psalm errorLevel="1">
    <projectFiles>
        <directory name="src"/>
    </projectFiles>
</psalm>
XML);
file_put_contents($project . '/src/a.php', "<?php\n\nfunction double(int \$i): int\n{\n    return \$i * 2;\n}\n");

$command = array_map(static fn(string $arg): string => str_replace('{project}', $project, $arg), array_slice($argv, 1));
$process = proc_open($command, [['pipe', 'r'], ['pipe', 'w'], STDERR], $pipes, $project);
if (!is_resource($process)) {
    fwrite(STDERR, "Could not start the server\n");
    exit(1);
}

foreach ([
    ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => [
        'protocolVersion' => '2025-06-18',
        'capabilities' => new stdClass(),
        'clientInfo' => ['name' => 'smoke', 'version' => '1'],
    ]],
    ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
    ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => [
        'name' => 'psalm_check',
        'arguments' => ['paths' => ['src/a.php']],
    ]],
] as $message) {
    fwrite($pipes[0], json_encode($message) . "\n");
}

while (($line = fgets($pipes[1])) !== false) {
    $message = json_decode($line, true);
    if (!is_array($message) || ($message['id'] ?? null) !== 2) {
        continue;
    }

    fclose($pipes[0]);
    proc_terminate($process);
    if (isset($message['error']) || ($message['result']['isError'] ?? false)) {
        fwrite(STDERR, $line);
        exit(1);
    }
    echo "The MCP server checked src/a.php\n";
    exit(0);
}

fwrite(STDERR, "The MCP server exited without answering\n");
exit(1);
