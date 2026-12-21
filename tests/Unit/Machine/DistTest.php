<?php

use KobaltDigital\Waakr\Machine\Agent;
use Symfony\Component\Process\Process;

/*
 * The phar install.sh and self-update download is the one committed in
 * machine/dist, so it has to hold the code as it is now. Rebuild it with
 * `php -d phar.readonly=0 machine/build.php`.
 */

$root = dirname(__DIR__, 3);
$phar = "{$root}/machine/dist/waakr-machine.phar";

it('holds the current machine agent', function () use ($root, $phar) {
    $sources = ['src/Host.php' => "{$root}/src/Host.php"];

    foreach (glob("{$root}/machine/src/*.php") as $file) {
        $sources['machine/'.basename($file)] = $file;
    }

    $archive = new Phar($phar);

    foreach ($sources as $name => $file) {
        expect(isset($archive[$name]))->toBeTrue("{$name} is missing from the phar; rebuild it.")
            ->and(file_get_contents($archive[$name]->getPathname()))->toBe(file_get_contents($file), "{$name} in the phar is out of date; rebuild it.");
    }

    $script = preg_replace('/^#!.*\n/', '', file_get_contents("{$root}/machine/bin/waakr-machine"));

    expect($archive['bin/waakr-machine']->getContent())->toBe($script)
        ->and(trim(file_get_contents("{$phar}.sha256")))->toBe(hash_file('sha256', $phar).'  waakr-machine.phar');
});

it('runs without Composer under either release filename', function (string $name) use ($phar): void {
    $directory = storage_path('release');
    mkdir($directory, 0700, true);
    copy($phar, "{$directory}/{$name}.phar");

    $process = new Process([PHP_BINARY, "{$directory}/{$name}.phar", 'version']);
    $process->mustRun();

    expect(trim($process->getOutput()))->toBe(Agent::VERSION);
})->with(['waakr-machine', 'pingpong-machine']);

function machineInstaller(array $environment, array $arguments = [], string $prefix = 'WAAKR', string $version = '1.13.0'): Process
{
    $home = storage_path('installer');
    $dist = "{$home}/dist";
    mkdir($dist, 0700, true);

    $binary = strtolower($prefix).'-machine.phar';
    file_put_contents("{$dist}/{$binary}", '<?php if ($argv[1] === "version") { echo "'.$version.'"; }');
    file_put_contents("{$dist}/{$binary}.sha256", hash_file('sha256', "{$dist}/{$binary}")."  {$binary}\n");
    file_put_contents("{$home}/cron", "@daily backup\n");

    $install = <<<'BASH'
        id() { echo 1000; }
        curl() { cp "${2#file://}" "$4"; }
        crontab() {
            if [ "$1" = -l ]; then cat "$HOME/cron"; else cat > "$HOME/cron.new"; mv "$HOME/cron.new" "$HOME/cron"; fi
        }
        source "$0"
        BASH;

    return new Process([
        'env', '-i', 'PATH=/usr/bin:/bin', "HOME={$home}",
        "{$prefix}_DIST=file://{$dist}",
        "{$prefix}_PHP=".PHP_BINARY,
        ...$environment,
        'bash', '-c', $install, dirname(__DIR__, 3).'/machine/install.sh',
        ...$arguments,
    ]);
}

it('uses the production measurement host on fresh installs unless explicitly overridden', function (array $environment, array $arguments, string $expected): void {
    machineInstaller(['WAAKR_KEY=test-key', ...$environment], $arguments)->mustRun();

    $file = storage_path('installer/.config/waakr-machine/config.json');
    expect(json_decode(file_get_contents($file), true))->toBe(['url' => $expected, 'key' => 'test-key'])
        ->and(fileperms($file) & 0777)->toBe(0600);
})->with([
    'production default' => [[], [], 'https://ping.waakr.com'],
    'original environment' => [['PINGPONG_URL=https://legacy.example'], [], 'https://legacy.example'],
    'Waakr environment' => [['PINGPONG_URL=https://legacy.example', 'WAAKR_URL=https://stage.example'], [], 'https://stage.example'],
    'command line' => [['WAAKR_URL=https://stage.example'], ['--url', 'https://custom.example'], 'https://custom.example'],
]);

it('keeps the existing destination and state when rotating only the key', function (string $name): void {
    $file = storage_path("installer/.config/{$name}/config.json");
    mkdir(dirname($file), 0700, true);
    $config = ['url' => 'https://custom.example/site', 'key' => 'old-key', 'state_dir' => '/var/state', 'mode' => 'user'];
    file_put_contents($file, json_encode($config));

    machineInstaller(['WAAKR_KEY=rotated'])->mustRun();

    expect(json_decode(file_get_contents($file), true))->toBe([...$config, 'key' => 'rotated']);
})->with(['waakr-machine', 'pingpong-machine']);

it('never silently redirects an incomplete installation to production', function (string $contents): void {
    $file = storage_path('installer/.config/waakr-machine/config.json');
    mkdir(dirname($file), 0700, true);
    file_put_contents($file, $contents);

    $installer = machineInstaller(['WAAKR_KEY=rotated']);

    expect($installer->run())->not->toBe(0)
        ->and(file_get_contents($file))->toBe($contents)
        ->and(file_get_contents(storage_path('installer/cron')))->toBe("@daily backup\n")
        ->and(is_file(storage_path('installer/.local/lib/waakr-machine/waakr-machine.phar')))->toBeFalse();
})->with(['{', '{}', '{"url":""}']);

it('rejects missing credentials and empty destination arguments', function (array $environment, array $arguments, string $option): void {
    $installer = machineInstaller($environment, $arguments);

    expect($installer->run())->not->toBe(0)
        ->and($installer->getErrorOutput())->toContain($option)
        ->and(is_file(storage_path('installer/.config/waakr-machine/config.json')))->toBeFalse();
})->with([
    'missing key' => [[], [], '--key'],
    'empty URL' => [['WAAKR_KEY=test-key'], ['--url', ''], '--url'],
]);

it('installs once per user and keeps an existing installation on its original paths', function (bool $existing, string $prefix, string $name, string $version = '1.13.0'): void {
    $home = storage_path('installer');
    $file = "{$home}/.config/{$name}/config.json";
    if ($existing) {
        mkdir(dirname($file), 0700, true);
        file_put_contents($file, '{}');
    }

    $process = machineInstaller(["{$prefix}_URL=https://api.example", "{$prefix}_KEY=test-key"], prefix: $prefix, version: $version);

    if ($version === '1.12.0' && $name === 'waakr-machine') {
        expect($process->run())->not->toBe(0)
            ->and($process->getErrorOutput())->toContain('1.13.0 or newer')
            ->and(file_get_contents($file))->toBe('{}')
            ->and(file_get_contents("{$home}/cron"))->toBe("@daily backup\n");

        return;
    }

    $process->mustRun();
    $process->mustRun();

    $cron = file_get_contents("{$home}/cron");
    expect(json_decode(file_get_contents($file), true))->toBe(['url' => 'https://api.example', 'key' => 'test-key'])
        ->and($cron)->toContain('@daily backup', "{$name}.phar tick", "{$name}.phar self-update")
        ->and(substr_count($cron, '.phar tick'))->toBe(1)
        ->and(substr_count($cron, '.phar self-update'))->toBe(1);
})->with([
    'new' => [false, 'WAAKR', 'waakr-machine'],
    'legacy mirror' => [false, 'PINGPONG', 'pingpong-machine', '1.12.0'],
    'incompatible downgrade' => [true, 'PINGPONG', 'waakr-machine', '1.12.0'],
    'existing PingPong' => [true, 'PINGPONG', 'pingpong-machine'],
    'existing PingPong with Waakr mirror' => [true, 'WAAKR', 'pingpong-machine'],
    'existing Waakr with PingPong mirror' => [true, 'PINGPONG', 'waakr-machine'],
]);
