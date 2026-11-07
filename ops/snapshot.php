<?php

// Run through PHP stdin inside the live app. Output contains no secret values.
use Illuminate\Support\Facades\DB;

try {
    umask(0077);
    require '/var/www/html/vendor/autoload.php';
    $app = require '/var/www/html/bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    [$script, $directory, $backupId] = $argv;
    if (! preg_match('#^/dev/shm/arcane-backup\.[a-f0-9-]{36}$#D', $directory)
        || ! preg_match('/^[a-f0-9-]{36}$/D', $backupId)
        || file_exists($directory) || ! mkdir($directory, 0700)) {
        throw new RuntimeException('Invalid snapshot directory.');
    }
    $source = new SQLite3(config('database.connections.sqlite.database'), SQLITE3_OPEN_READONLY);
    $source->busyTimeout(5000);
    $snapshot = new SQLite3($directory.'/database.sqlite');
    if (! $source->backup($snapshot) || $snapshot->querySingle('PRAGMA integrity_check') !== 'ok') {
        throw new RuntimeException('SQLite snapshot failed.');
    }
    $counts = [];
    $tables = $snapshot->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name");
    while ($table = $tables->fetchArray(SQLITE3_ASSOC)) {
        $name = $table['name'];
        $counts[$name] = $snapshot->querySingle('SELECT count(*) FROM "'.str_replace('"', '""', $name).'"');
    }
    $snapshot->close();
    $source->close();
    $write = function (string $name, array $value) use ($directory): void {
        if (file_put_contents($directory.'/'.$name, json_encode($value, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT)) === false) {
            throw new RuntimeException('Snapshot metadata write failed.');
        }
    };
    $write('metadata.json', [
        'format' => 1, 'backup_id' => $backupId, 'created_at' => gmdate(DATE_ATOM),
        'database_sha256' => hash_file('sha256', $directory.'/database.sqlite'), 'table_counts' => $counts,
    ]);
    $write('runtime.json', [
        'backup_id' => $backupId, 'app_key' => config('app.key'), 'app_url' => config('app.url'),
        'operator_login' => config('migrator.operator_login'),
    ]);
    echo "SQLite snapshot and runtime key captured.\n";
} catch (Throwable $error) {
    fwrite(STDERR, "Snapshot failed; secret values were not logged.\n");
    exit(1);
}
