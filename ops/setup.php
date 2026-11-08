<?php

// Setup only: never replace existing environment files, keys or database data.
declare(strict_types=1);

$root = dirname(__DIR__);
chdir($root);

try {
    $port = filter_var($argv[1] ?? 8080, FILTER_VALIDATE_INT);
    if ($port === false || $port < 1024 || $port > 65535) {
        throw new RuntimeException('Invalid setup port.');
    }
    if (is_file($root.'/bootstrap/cache/config.php')) {
        throw new RuntimeException('Clear cached configuration deliberately before setup.');
    }
    foreach (['bootstrap/cache', 'storage/framework/views', 'storage/framework/sessions', 'storage/framework/cache/data', 'storage/framework/runtime', 'storage/framework/worker', 'storage/logs'] as $directory) {
        if (! is_dir($root.'/'.$directory) && ! mkdir($root.'/'.$directory, 0700, true)) {
            throw new RuntimeException('Could not create missing runtime directories.');
        }
    }
    $environment = $root.'/.env';
    $defaultDatabase = $root.'/database/database.sqlite';
    $newEnvironment = ! file_exists($environment) && ! is_link($environment);
    if ($newEnvironment) {
        $sidecars = array_filter(['-wal', '-shm', '-journal'], static fn (string $suffix): bool => file_exists($defaultDatabase.$suffix));
        if ((is_file($defaultDatabase) && filesize($defaultDatabase) > 0) || $sidecars !== []) {
            throw new RuntimeException('An existing database was found without .env. Restore its matching configuration/key; setup will not generate a replacement.');
        }
        if (getenv('DB_DATABASE') !== false && getenv('DB_DATABASE') !== $defaultDatabase) {
            throw new RuntimeException('DB_DATABASE is already exported. Supply the matching .env or unset that override before fresh setup.');
        }
        $template = file_get_contents($root.'/.env.example');
        foreach ([
            'APP_ENV' => 'local',
            'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)),
            'APP_URL' => 'http://localhost:'.$port,
            'DB_DATABASE' => $defaultDatabase,
        ] as $key => $value) {
            $replacement = $key.'="'.addcslashes($value, "\\\"\$").'"';
            $template = preg_replace_callback('/^'.preg_quote($key, '/').'=.*/m', static fn () => $replacement, $template, 1);
        }
        $file = fopen($environment, 'x');
        if ($file === false) {
            throw new RuntimeException('Could not exclusively create .env; no existing file was replaced.');
        }
        chmod($environment, 0600);
        fwrite($file, $template);
        fclose($file);
        echo "Created a private .env and a new application key.\n";
    }

    require $root.'/vendor/autoload.php';
    $app = require $root.'/bootstrap/app.php';
    $kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
    $kernel->bootstrap();
    if (! is_string(config('app.key')) || config('app.key') === '') {
        throw new RuntimeException('Existing configuration has no APP_KEY. Setup will not change it; restore the matching key or generate one explicitly for a new installation.');
    }
    $app->make('encrypter');
    $database = config('database.connections.sqlite.database');
    if (! is_string($database) || $database === ':memory:' || ! str_starts_with($database, '/')) {
        throw new RuntimeException('Native setup needs an absolute persistent SQLite DB_DATABASE path. Existing configuration was preserved.');
    }
    if (! file_exists($database)) {
        if (! $newEnvironment || $database !== $defaultDatabase) {
            throw new RuntimeException('The configured existing database is missing. Restore it or explicitly create a new database; setup will not silently substitute an empty one.');
        }
        $file = fopen($database, 'x');
        if ($file === false) {
            throw new RuntimeException('Could not exclusively create the new database.');
        }
        chmod($database, 0600);
        fclose($file);
    }
    $tables = $app['db']->connection()->select("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'");
    $migrator = $app->make('migrator');
    if ($tables !== []) {
        if (! $migrator->repositoryExists()) {
            throw new RuntimeException('The configured database already contains data but no migration history. Setup will not alter it.');
        }
        $files = $migrator->getMigrationFiles([$root.'/database/migrations']);
        $pending = array_diff(array_keys($files), $migrator->getRepository()->getRan());
        if ($pending !== []) {
            throw new RuntimeException('The existing database has pending migrations. Review and run php artisan migrate explicitly while the app is stopped; setup did not apply them.');
        }
        echo "Existing configuration, key and database preserved; schema is current.\n";
    } else {
        if ($kernel->call('migrate', ['--force' => true]) !== 0) {
            throw new RuntimeException('Fresh database migration failed; inspect it before rerunning setup.');
        }
        echo "Initialized the empty SQLite database.\n";
    }
} catch (Throwable $error) {
    fwrite(STDERR, 'Setup stopped: '.$error->getMessage()."\n");
    exit(1);
}
