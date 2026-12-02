<?php

declare(strict_types=1);

// Offline integration checks. All transfers use temporary directories.
function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function removeTree(string $path): void
{
    if (is_link($path) || is_file($path)) {
        unlink($path);
    } elseif (is_dir($path)) {
        foreach (scandir($path) as $name) {
            if ($name !== '.' && $name !== '..') {
                removeTree($path . '/' . $name);
            }
        }
        rmdir($path);
    }
}

/** Capture to files so large stdout/stderr cannot fill a pipe and block a test. */
function execute(array $command, string $cwd, array $environment, string $input = '', int $timeout = 10): array
{
    $streams = [tmpfile(), tmpfile(), tmpfile()];
    check(!in_array(false, $streams, true), 'Could not create capture files.');
    $process = null;
    try {
        fwrite($streams[0], $input);
        rewind($streams[0]);
        $process = proc_open($command, $streams, $pipes, $cwd, $environment);
        check(is_resource($process), 'Could not start test process.');
        $deadline = microtime(true) + $timeout;
        do {
            $status = proc_get_status($process);
            if (!$status['running']) {
                break;
            }
            if (microtime(true) >= $deadline) {
                proc_terminate($process, 9);
                throw new RuntimeException('Timed out: ' . implode(' ', $command));
            }
            usleep(10000);
        } while (true);
        $closedCode = proc_close($process);
        $process = null;
        rewind($streams[1]);
        rewind($streams[2]);
        return [
            'code' => $status['exitcode'] >= 0 ? $status['exitcode'] : $closedCode,
            'stdout' => stream_get_contents($streams[1]),
            'stderr' => stream_get_contents($streams[2]),
        ];
    } finally {
        if (is_resource($process)) {
            proc_terminate($process, 9);
            proc_close($process);
        }
        foreach ($streams as $stream) {
            fclose($stream);
        }
    }
}

function ok(array $result): void
{
    check($result['code'] === 0, $result['stdout'] . $result['stderr']);
}

function invocation(string $record): array
{
    return json_decode(file_get_contents($record), true, flags: JSON_THROW_ON_ERROR);
}

$package = dirname(__DIR__);
$cli = $package . '/bin/site-sync';
$base = realpath(sys_get_temp_dir()) . '/site-sync-tests-' . bin2hex(random_bytes(8));
mkdir($base);
$exitCode = 0;
try {
    $project = $base . '/project with spaces';
    mkdir($project);
    $mockbin = $base . '/mockbin';
    mkdir($mockbin);
    $record = $base . '/rsync.json';
    $mock = $mockbin . '/rsync';
    file_put_contents($mock, <<<'MOCK'
#!/usr/bin/env php
<?php
file_put_contents(getenv('SYNC_RECORD'), json_encode([
    'args' => array_slice($argv, 1),
    'cwd' => getcwd(),
    'old_args' => getenv('RSYNC_OLD_ARGS'),
    'protect_args' => getenv('RSYNC_PROTECT_ARGS'),
], JSON_THROW_ON_ERROR));
if (getenv('SYNC_STRESS')) {
    fwrite(STDERR, str_repeat('E', 1048576));
}
exit((int) (getenv('SYNC_EXIT') ?: 0));
MOCK);
    chmod($mock, 0755);
    $environment = array_replace(getenv(), [
        'PATH' => $mockbin . ':' . getenv('PATH'),
        'SYNC_RECORD' => $record,
    ]);
    $run = function (array $args, string $answer = '', ?string $cwd = null, array $extra = [], ?string $binary = null) use ($cli, $project, $environment, $record): array {
        if (file_exists($record)) {
            unlink($record);
        }
        return execute([PHP_BINARY, $binary ?? $cli, ...$args], $cwd ?? $project, array_replace($environment, $extra), $answer);
    };
    $notCalled = function () use ($record): void {
        check(!file_exists($record), 'rsync must not run for a rejected operation.');
    };

    ok($run(['--help']));
    $answers = implode("\n", ['yes', '127.0.0.1', '', 'example.test', 'no', 'content with spaces', 'remote content', '', '', '', '', 'yes']) . "\n";
    ok($run(['init'], $answers));
    $config = $project . '/site-sync.php';
    $original = file_get_contents($config);
    $generatedConfig = require $config;
    check($generatedConfig['paths']['logs'] === ['local' => 'site/logs', 'remote' => 'site/logs'], 'KirbyLog defaults are incorrect.');
    check(str_contains($original, "'staging' => null"), 'Staging should be optional.');
    check(str_contains($original, 'return [') && !str_contains($original, 'array ('), 'Configuration must use short array syntax.');
    check($run(['init'])['code'] === 1, 'init must not overwrite configuration.');
    check(file_get_contents($config) === $original, 'init modified existing configuration.');
    ok($run(['init', '--edit'], str_repeat("\n", 11) . "no\n"));
    check(file_get_contents($config) === $original, 'Declined edit changed configuration.');
    ok($run(['init', '--edit'], str_repeat("\n", 11) . "yes\n"));
    check(file_get_contents($config) === $original, 'Defaults did not preserve configuration.');
    $legacyConfig = require $config;
    unset($legacyConfig['paths']['logs']);
    file_put_contents($config, "<?php return " . var_export($legacyConfig, true) . ";\n");
    ok($run(['init', '--edit'], str_repeat("\n", 11) . "yes\n"));
    check(file_get_contents($config) === $original, 'Editing a legacy config must preserve values, add logs defaults and use short arrays.');
    ok($run(['init', '--edit'], str_repeat("\n", 4) . "yes\n127.0.0.2\n\nstaging.test\n" . str_repeat("\n", 6) . "yes\n"));
    // A staging-only project can be created, edited and synchronized without production.
    $stagingProject = $base . '/staging-only';
    mkdir($stagingProject);
    $stagingComposer = $stagingProject . '/composer.json';
    file_put_contents($stagingComposer, '{"scripts":{"test":"echo original"}}' . "\n");
    $stagingAnswers = "no\nyes\n127.0.0.2\n\nstaging.test\n" . str_repeat("\n", 7) . "yes\n";
    ok($run(['init'], $stagingAnswers, $stagingProject));
    $stagingFile = $stagingProject . '/site-sync.php';
    $stagingConfig = require $stagingFile;
    check($stagingConfig['environments']['production'] === null, 'Production should be optional.');
    check($stagingConfig['environments']['staging']['host'] === '127.0.0.2', 'Staging-only wizard failed.');
    $stagingScripts = json_decode(file_get_contents($stagingComposer), true, flags: JSON_THROW_ON_ERROR)['scripts'];
    check(array_keys($stagingScripts) === [
        'test', 'sync', 'pull-staging-content', 'push-staging-content',
        'pull-staging-accounts', 'push-staging-accounts', 'pull-staging-logs',
    ], 'Staging-only setup generated the wrong Composer shortcuts.');
    $stagingOriginal = file_get_contents($stagingFile);
    ok($run(['init', '--edit'], str_repeat("\n", 12) . "yes\n", $stagingProject));
    check(file_get_contents($stagingFile) === $stagingOriginal, 'Edit defaults enabled absent production.');
    mkdir($stagingProject . '/content');
    ok($run(['pull', 'staging', 'content', '--dry-run'], cwd: $stagingProject));
    foreach (['pull', 'push'] as $direction) {
        $result = $run([$direction, 'production', 'content', '--dry-run'], cwd: $stagingProject);
        check($result['code'] === 1 && str_contains($result['stderr'], 'production is not configured'), 'Unconfigured production was accepted.');
        $notCalled();
    }
    check($run(['init', '--edit'], "no\nno\n", $stagingProject)['code'] === 1, 'Empty environments should be rejected.');
    check(file_get_contents($stagingFile) === $stagingOriginal, 'Rejected edit changed configuration.');
    check($run(['init', '--edit'], "maybe\n", $stagingProject)['code'] === 1, 'Invalid environment choice accepted.');
    check(file_get_contents($stagingFile) === $stagingOriginal, 'Invalid choice changed configuration.');
    ok($run(['init', '--edit'], "yes\n127.0.0.1\n\nexample.test\n" . str_repeat("\n", 11) . "yes\n", $stagingProject));
    $stagingConfig = require $stagingFile;
    check($stagingConfig['environments']['production']['host'] === '127.0.0.1', 'Could not add production later.');
    check($stagingConfig['environments']['staging']['host'] === '127.0.0.2', 'Adding production changed staging.');
    $bothComposer = file_get_contents($stagingComposer);
    ok($run(['init', '--edit'], "\n127.0.0.3\n" . str_repeat("\n", 13) . "yes\n", $stagingProject));
    check((require $stagingFile)['environments']['production']['host'] === '127.0.0.3', 'Production host was not updated.');
    check(file_get_contents($stagingComposer) === $bothComposer, 'Updating the production host changed Composer shortcuts.');

    $bothSettings = json_decode($bothComposer, true, flags: JSON_THROW_ON_ERROR);
    $bothSettings['scripts']['pull-staging-content'] = 'echo custom staging pull';
    file_put_contents($stagingComposer, json_encode($bothSettings, JSON_THROW_ON_ERROR));
    $disableStaging = str_repeat("\n", 4) . "no\n" . str_repeat("\n", 7);
    ok($run(['init', '--edit'], $disableStaging . "yes\n", $stagingProject));
    check((require $stagingFile)['environments']['staging'] === null, 'Staging was not disabled.');
    foreach (['push-staging-content', 'pull-staging-accounts', 'push-staging-accounts', 'pull-staging-logs'] as $name) {
        unset($bothSettings['scripts'][$name]);
    }
    $productionComposer = file_get_contents($stagingComposer);
    check(json_decode($productionComposer, true, flags: JSON_THROW_ON_ERROR) === $bothSettings, 'Disabling staging did not preserve exactly the expected Composer scripts.');
    ok($run(['init', '--edit'], $disableStaging . "yes\n", $stagingProject));
    check(file_get_contents($stagingComposer) === $productionComposer, 'Composer cleanup must be idempotent.');

    // Add aliases to an existing staging-only configuration, preserving unrelated
    // settings, empty JSON objects and scripts whose names are already occupied.
    $aliasProject = $base . '/alias-project';
    mkdir($aliasProject);
    file_put_contents($aliasProject . '/site-sync.php', $stagingOriginal);
    $composerOriginal = "{\n  \"name\": \"test/aliases\",\n  \"config\": {},\n  \"scripts\": {\n    \"test\": \"echo original\",\n    \"sync\": \"echo custom sync\",\n    \"pull-staging-content\": \"echo custom pull\"\n  }\n}\n";
    file_put_contents($aliasProject . '/composer.json', $composerOriginal);
    ok($run(['aliases'], "no\n", $aliasProject));
    check(file_get_contents($aliasProject . '/composer.json') === $composerOriginal, 'Declining aliases modified composer.json.');
    $aliasResult = $run(['aliases'], "\n", $aliasProject);
    ok($aliasResult);
    check(str_contains($aliasResult['stdout'], 'Keeping existing Composer script: sync'), 'Alias conflict was not reported.');
    $aliasSource = file_get_contents($aliasProject . '/composer.json');
    $aliasComposer = json_decode($aliasSource, false, flags: JSON_THROW_ON_ERROR);
    check($aliasComposer->config instanceof stdClass, 'Empty JSON object changed type.');
    check($aliasComposer->scripts->test === 'echo original' && $aliasComposer->scripts->sync === 'echo custom sync', 'Existing scripts were replaced.');
    check($aliasComposer->scripts->{'pull-staging-content'} === 'echo custom pull', 'Conflicting shortcut was replaced.');
    check(isset($aliasComposer->scripts->{'push-staging-accounts'}) && !isset($aliasComposer->scripts->{'push-production-accounts'}), 'Shortcuts must match configured environments.');
    check(isset($aliasComposer->scripts->{'pull-staging-logs'}) && !isset($aliasComposer->scripts->{'push-staging-logs'}, $aliasComposer->scripts->{'pull-production-logs'}), 'Log shortcuts must allow configured pulls only.');
    check(str_contains($aliasSource, "\n  \"scripts\""), 'Composer indentation was not preserved.');
    ok($run(['aliases'], cwd: $aliasProject));
    check(file_get_contents($aliasProject . '/composer.json') === $aliasSource, 'Alias generation must be idempotent.');
    // Reject malformed Composer data before changing the existing config.
    file_put_contents($aliasProject . '/composer.json', '{invalid json');
    check($run(['init', '--edit'], str_repeat("\n", 12), $aliasProject)['code'] === 1, 'Malformed composer.json was accepted.');
    check(file_get_contents($aliasProject . '/site-sync.php') === $stagingOriginal, 'Failed alias preparation changed the config.');
    check(file_get_contents($aliasProject . '/composer.json') === '{invalid json', 'Malformed JSON was overwritten.');
    // Decline aliases but still save the wizard configuration.
    file_put_contents($aliasProject . '/composer.json', $composerOriginal);
    ok($run(['init', '--edit'], str_repeat("\n", 11) . "no\nyes\n", $aliasProject));
    check(file_get_contents($aliasProject . '/composer.json') === $composerOriginal, 'Wizard ignored declined aliases.');
    // Scalar strings containing PHP punctuation must survive short-array export.
    $specialRoot = "site with 'quote and [brackets] array ( and \\slash";
    ok($run(['init', '--edit'], "no\nyes\n\n\n{$specialRoot}\n" . str_repeat("\n", 6) . "no\nyes\n", $aliasProject));
    $specialConfig = require $aliasProject . '/site-sync.php';
    check($specialConfig['environments']['staging']['root'] === $specialRoot, 'Array formatting changed a scalar string.');
    ok($run(['init', '--edit'], str_repeat("\n", 9) . "local logs/files\nremote logs/files\nno\nyes\n", $aliasProject));
    $customLogsConfig = require $aliasProject . '/site-sync.php';
    check($customLogsConfig['paths']['logs'] === ['local' => 'local logs/files', 'remote' => 'remote logs/files'], 'Wizard did not accept separate logs overrides.');
    ok($run(['init', '--edit'], str_repeat("\n", 11) . "no\nyes\n", $aliasProject));
    $preservedLogsConfig = require $aliasProject . '/site-sync.php';
    check($preservedLogsConfig['paths']['logs'] === $customLogsConfig['paths']['logs'], 'Editing reset custom log paths.');
    mkdir($project . '/content with spaces');
    mkdir($project . '/site/accounts', 0777, true);
    mkdir($project . '/site/logs');
    $nested = $project . '/site/nested';
    mkdir($nested);
    foreach (['pull', 'push'] as $direction) {
        foreach (['production', 'staging'] as $target) {
            foreach (['content', 'accounts', 'logs'] as $name) {
                if ($name === 'logs' && $direction === 'push') {
                    foreach ([[], ['--dry-run']] as $options) {
                        $rejected = $run([$direction, $target, $name, ...$options], "yes yes yes\n", $nested);
                        check($rejected['code'] === 1 && str_contains($rejected['stderr'], 'pull only'), 'Logs push should be rejected.');
                        $notCalled();
                    }
                    continue;
                }
                $answer = $direction === 'push' && $target === 'production' ? "yes yes yes\n" : "yes\n";
                ok($run([$direction, $target, $name], $answer, $nested));
                $call = invocation($record);
                check($call['cwd'] === $project, 'Project discovery failed.');
                check($call['old_args'] === '1' && $call['protect_args'] === '0', 'Remote quoting environment is incorrect.');
                $local = $project . '/' . (['content' => 'content with spaces', 'accounts' => 'site/accounts', 'logs' => 'site/logs'][$name]) . '/';
                $operands = array_slice($call['args'], -2);
                check($operands[$direction === 'push' ? 0 : 1] === $local, 'Local path or transfer direction is incorrect.');
                check(in_array('--delete', $call['args'], true) === ($name !== 'logs'), 'Deletion behavior is incorrect for this path.');
                check(str_contains($operands[$direction === 'push' ? 1 : 0], $target === 'production' ? '127.0.0.1' : '127.0.0.2'), 'Wrong remote host.');
            }
        }
    }
    ok($run(['push', 'production', 'content'], "yes\n"));
    $notCalled();
    ok($run(['pull', 'production', 'content'], "no\n"));
    $notCalled();
    check($run(['push', 'production', 'content'])['code'] === 1, 'EOF must not authorize a transfer.');
    $notCalled();
    ok($run(['push', 'production', 'content', '--dry-run', '--project', $project], cwd: $base));
    check(in_array('--dry-run', invocation($record)['args'], true), 'Missing --dry-run.');
    $stress = $run(['pull', 'production', 'content', '--dry-run'], extra: ['SYNC_STRESS' => '1']);
    ok($stress);
    check(strlen($stress['stderr']) === 1048576, 'stderr output was truncated.');
    $result = $run(['pull', 'production', 'content', '--dry-run'], extra: ['SYNC_EXIT' => '23']);
    check($result['code'] === 1 && str_contains($result['stderr'], 'exit code: 23'), 'rsync failure was not reported.');
    check(!str_contains($result['stdout'], 'Preview completed.'), 'Failure reported success.');
    foreach ([['pull', 'production', 'missing'], ['pull', 'unknown', 'content'], ['--unknown'], ['pull', 'production', 'content', '--project=' . $base . '/missing']] as $args) {
        check($run($args)['code'] === 1, 'Invalid arguments were accepted.');
        $notCalled();
    }
    file_put_contents($config, str_replace("'local' => 'content with spaces'", "'local' => '../outside'", file_get_contents($config)));
    check($run(['push', 'production', 'content'], "yes yes yes\n")['code'] === 1, 'Path traversal was accepted.');
    $notCalled();
    file_put_contents($config, str_replace("'local' => '../outside'", "'local' => 'linked'", file_get_contents($config)));
    mkdir($base . '/outside');
    symlink($base . '/outside', $project . '/linked');
    check($run(['push', 'production', 'content'], "yes yes yes\n")['code'] === 1, 'External symlink was accepted.');
    $notCalled();
    file_put_contents($config, $original);
    check($run(['pull', 'staging', 'content'], "yes\n")['code'] === 1, 'Unconfigured staging was accepted.');
    $notCalled();
    rmdir($project . '/content with spaces');
    check($run(['push', 'production', 'content'], "yes yes yes\n")['code'] === 1, 'Missing source was accepted.');
    $notCalled();
    ok($run(['pull', 'production', 'content'], "no\n"));
    $notCalled();
    check(!file_exists($project . '/content with spaces'), 'Cancelled pull created a directory.');
    ok($run(['pull', 'production', 'content', '--dry-run']));
    check(!file_exists($project . '/content with spaces'), 'Preview created a project directory.');
    $previewTarget = array_slice(invocation($record)['args'], -1)[0];
    check(!is_dir($previewTarget), 'Temporary preview target was not cleaned up.');
    $failedPreview = $run(['pull', 'production', 'content', '--dry-run'], extra: ['SYNC_EXIT' => '23']);
    check($failedPreview['code'] === 1, 'Failed preview returned success.');
    check(!is_dir(array_slice(invocation($record)['args'], -1)[0]), 'Failed preview leaked its temporary directory.');
    check(!file_exists($project . '/content with spaces'), 'Failed preview created a project directory.');
    ok($run(['pull', 'production', 'content'], "yes\n"));
    check(is_dir($project . '/content with spaces'), 'Confirmed pull did not create its destination.');
    // Missing nested destinations must be resolved without escaping via ancestors.
    file_put_contents($config, str_replace("'local' => 'content with spaces'", "'local' => 'new parent/nested content'", $original));
    ok($run(['pull', 'production', 'content', '--dry-run']));
    check(!file_exists($project . '/new parent'), 'Nested preview created parent directories.');
    ok($run(['pull', 'production', 'content'], "yes\n"));
    check(is_dir($project . '/new parent/nested content'), 'Pull did not create parent directories.');
    file_put_contents($project . '/blocked', 'a file');
    symlink($base . '/missing-link-target', $project . '/broken-link');
    foreach (['blocked/content', 'broken-link/content', 'linked/new-content'] as $blockedPath) {
        file_put_contents($config, str_replace("'local' => 'content with spaces'", "'local' => '{$blockedPath}'", $original));
        check($run(['pull', 'production', 'content'], "yes\n")['code'] === 1, 'Pull accepted a blocked or external ancestor.');
        $notCalled();
    }
    check(!file_exists($base . '/outside/new-content'), 'Pull created a directory outside the project.');
    file_put_contents($config, $original);

    // Real Composer bin proxy in a consumer, using an offline path repository.
    $consumer = $base . '/consumer';
    mkdir($consumer);
    file_put_contents($consumer . '/composer.json', json_encode([
        'name' => 'test/consumer',
        'repositories' => [
            ['type' => 'path', 'url' => $package, 'options' => ['symlink' => false]],
            ['packagist.org' => false],
        ],
        'require-dev' => ['iperstudio/site-sync' => '*@dev'],
    ], JSON_THROW_ON_ERROR));
    ok(execute(['composer', 'install', '--no-interaction', '--no-plugins', '--no-scripts'], $consumer, $environment, timeout: 30));
    $proxy = $consumer . '/vendor/bin/site-sync';
    ok($run(['--help'], cwd: $consumer, binary: $proxy));
    ok($run(['pull', 'production', 'content', '--dry-run', '--project=' . $project], cwd: $consumer, binary: $proxy));
    check(array_slice(invocation($record)['args'], -1)[0] === $project . '/content with spaces/', 'Composer proxy selected the wrong root.');
    file_put_contents($consumer . '/site-sync.php', $original);
    mkdir($consumer . '/content with spaces');
    mkdir($consumer . '/site/accounts', 0777, true);
    mkdir($consumer . '/site/logs');
    // Empty response selects the default yes for Composer shortcuts.
    ok($run(['init', '--edit'], str_repeat("\n", 12) . "yes\n", $consumer, binary: $proxy));
    $consumerComposer = json_decode(file_get_contents($consumer . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);
    check($consumerComposer['scripts']['sync'] === ['Composer\\Config::disableProcessTimeout', 'site-sync'], 'General shortcut not generated.');
    $consumerConfig = file_get_contents($consumer . '/site-sync.php');
    $consumerJson = file_get_contents($consumer . '/composer.json');
    ok($run(['init', '--edit'], str_repeat("\n", 12) . "no\n", $consumer, binary: $proxy));
    check(file_get_contents($consumer . '/site-sync.php') === $consumerConfig && file_get_contents($consumer . '/composer.json') === $consumerJson, 'Declining save modified a project file.');
    ok(execute(['composer', 'sync', 'pull', 'production', 'content', '--', '--dry-run'], $consumer, $environment));
    check(array_slice(invocation($record)['args'], -1)[0] === $consumer . '/content with spaces/', 'General Composer shortcut selected the wrong project.');
    ok(execute(['composer', 'pull-production-accounts', '--', '--dry-run'], $consumer, $environment));
    check(array_slice(invocation($record)['args'], -1)[0] === $consumer . '/site/accounts/', 'Specific Composer shortcut selected the wrong path.');
    ok(execute(['composer', 'pull-production-logs', '--', '--dry-run'], $consumer, $environment));
    $logCall = invocation($record);
    $logOperands = array_slice($logCall['args'], -2);
    check($logOperands[1] === $consumer . '/site/logs/', 'Logs shortcut selected the wrong local path.');
    check(str_contains($logOperands[0], 'example.test/site/logs/'), 'Logs shortcut selected the wrong remote path.');
    check(!in_array('--delete', $logCall['args'], true), 'Logs shortcut must not delete archived files.');
    $consumerComposer = json_decode(file_get_contents($consumer . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);
    check(!isset($consumerComposer['scripts']['push-production-logs']), 'Generated a logs push shortcut.');
    // A shortcut generated by an older release must also be unable to upload logs.
    $consumerComposer['scripts']['push-production-logs'] = 'site-sync push production logs';
    file_put_contents($consumer . '/composer.json', json_encode($consumerComposer, JSON_THROW_ON_ERROR));
    unlink($record);
    $oldShortcut = execute(['composer', 'push-production-logs', '--', '--dry-run'], $consumer, $environment);
    check($oldShortcut['code'] !== 0 && str_contains($oldShortcut['stderr'], 'pull only'), 'Legacy logs push shortcut was allowed.');
    $notCalled();

    // Real rsync protocol with a local shell replacing SSH; no network connection.
    $transport = $base . '/local-ssh';
    file_put_contents($transport, <<<'TRANSPORT'
#!/usr/bin/env php
<?php
$index = array_search('rsync', $argv, true);
if ($index === false) {
    fwrite(STDERR, "Missing rsync server command.\n");
    exit(1);
}
$process = proc_open(['sh', '-c', implode(' ', array_slice($argv, $index))], [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes);
exit(is_resource($process) ? proc_close($process) : 1);
TRANSPORT);
    chmod($transport, 0755);
    $remoteRoot = $base . "/remote site with 'quote";
    $remoteContent = $remoteRoot . '/content with spaces';
    mkdir($remoteContent, 0777, true);
    $localContent = $project . '/content with spaces';
    file_put_contents($localContent . '/example.txt', 'local version');
    file_put_contents($remoteContent . '/obsolete.txt', 'delete me');
    file_put_contents($config, "<?php return " . var_export([
        'environments' => ['production' => ['host' => 'localhost', 'user' => 'ploi', 'root' => $remoteRoot]],
        'paths' => ['content' => ['local' => 'content with spaces', 'remote' => 'content with spaces']],
    ], true) . ";\n");
    $realEnvironment = array_replace(getenv(), ['RSYNC_RSH' => $transport, 'RSYNC_PROTECT_ARGS' => '1']);
    $realRun = fn (array $args, string $answer = ''): array => execute([PHP_BINARY, $cli, ...$args], $project, $realEnvironment, $answer);
    ok($realRun(['push', 'production', 'content', '--dry-run']));
    check(file_exists($remoteContent . '/obsolete.txt') && !file_exists($remoteContent . '/example.txt'), 'Dry run changed destination files.');
    ok($realRun(['push', 'production', 'content'], "yes yes yes\n"));
    check(file_get_contents($remoteContent . '/example.txt') === 'local version', 'Push did not copy content.');
    check(!file_exists($remoteContent . '/obsolete.txt'), 'Push did not delete obsolete content.');
    unlink($remoteContent . '/example.txt');
    file_put_contents($remoteContent . '/from-remote.txt', 'remote version');
    ok($realRun(['pull', 'production', 'content'], "yes\n"));
    check(file_get_contents($localContent . '/from-remote.txt') === 'remote version', 'Pull did not copy content.');
    check(!file_exists($localContent . '/example.txt'), 'Pull did not delete obsolete content.');
    // First pull with the real rsync, including several missing local parents.
    $firstPullConfig = require $config;
    $firstPullConfig['paths']['content']['local'] = 'first download/nested/content';
    file_put_contents($config, "<?php return " . var_export($firstPullConfig, true) . ";\n");
    ok($realRun(['pull', 'production', 'content', '--dry-run']));
    check(!file_exists($project . '/first download'), 'Real rsync preview created missing parents.');
    ok($realRun(['pull', 'production', 'content'], "no\n"));
    check(!file_exists($project . '/first download'), 'Cancelled first pull created missing parents.');
    ok($realRun(['pull', 'production', 'content'], "yes\n"));
    check(file_get_contents($project . '/first download/nested/content/from-remote.txt') === 'remote version', 'First pull did not create and populate its destination.');
    // Exercise logs with different local/remote paths and automatic first-pull creation.
    $remoteLogs = $remoteRoot . '/custom logs';
    mkdir($remoteLogs);
    file_put_contents($remoteLogs . '/test.log', 'remote log entry');
    $firstPullConfig['paths']['logs'] = ['local' => 'local logs/files', 'remote' => 'custom logs'];
    file_put_contents($config, "<?php return " . var_export($firstPullConfig, true) . ";\n");
    ok($realRun(['pull', 'production', 'logs', '--dry-run']));
    check(!file_exists($project . '/local logs'), 'Logs preview created directories.');
    ok($realRun(['pull', 'production', 'logs'], "yes\n"));
    check(file_get_contents($project . '/local logs/files/test.log') === 'remote log entry', 'Logs pull did not use the configured paths.');
    file_put_contents($project . '/local logs/files/local.log', 'local log entry');
    file_put_contents($remoteLogs . '/test.log', 'remote log entry with a new line');
    ok($realRun(['pull', 'production', 'logs'], "yes\n"));
    check(file_get_contents($project . '/local logs/files/test.log') === 'remote log entry with a new line', 'Active log was not updated from the server.');
    check(file_get_contents($project . '/local logs/files/local.log') === 'local log entry', 'Logs pull deleted a local-only file.');
    unlink($remoteLogs . '/test.log');
    file_put_contents($remoteLogs . '/next-day.log', 'next day entries');
    ok($realRun(['pull', 'production', 'logs', '--dry-run']));
    check(!file_exists($project . '/local logs/files/next-day.log'), 'Logs preview downloaded a file.');
    ok($realRun(['pull', 'production', 'logs'], "yes\n"));
    check(file_get_contents($project . '/local logs/files/test.log') === 'remote log entry with a new line', 'Logs pull deleted a rotated log.');
    check(file_get_contents($project . '/local logs/files/next-day.log') === 'next day entries', 'Logs pull did not add a new log.');
    $blockedPush = $realRun(['push', 'production', 'logs'], "yes yes yes\n");
    check($blockedPush['code'] === 1 && str_contains($blockedPush['stderr'], 'pull only'), 'Real logs push was not rejected.');
    check(!file_exists($remoteLogs . '/local.log'), 'Rejected logs push modified the server directory.');
    echo "PASS: wizard, edit, discovery, Composer proxy, confirmations, dry-run, failures and real rsync transfers.\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'FAIL: ' . $error->getMessage() . "\n");
    $exitCode = 1;
} finally {
    removeTree($base);
}
exit($exitCode);
