<?php

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

function verify(bool $condition, string $label): void
{
    echo ($condition ? 'PASS: ' : 'FAIL: ').$label.PHP_EOL;
    if (! $condition) {
        throw new RuntimeException('Restore verification failed.');
    }
}

try {
    $metadata = json_decode(file_get_contents('/restore-data/metadata.json'), true, flags: JSON_THROW_ON_ERROR);
    $runtime = json_decode(file_get_contents('/restore-secrets/runtime.json'), true, flags: JSON_THROW_ON_ERROR);
    verify($metadata['format'] === 1 && $metadata['backup_id'] === $runtime['backup_id'], 'Database and secrets belong to the same backup');
    verify(hash_equals($metadata['database_sha256'], hash_file('sha256', '/restore-data/database.sqlite')), 'Restored database checksum');
    verify(hash_equals($metadata['source_sha256'], hash_file('sha256', '/restore-data/source.tar')), 'Restored source archive checksum');
    if (isset($metadata['operations_sha256'])) {
        verify(hash_equals($metadata['operations_sha256'], hash_file('sha256', '/restore-data/operations.tar')), 'Restored host operations archive checksum');
    }
    foreach ($metadata['secret_files'] as $file => $hash) {
        verify(! str_starts_with($file, '/') && ! in_array('..', explode('/', $file), true)
            && is_file('/restore-secrets/'.$file)
            && hash_equals($hash, hash_file('sha256', '/restore-secrets/'.$file)), 'Restored secret file checksum');
    }
    $db = new SQLite3('/restore-data/database.sqlite', SQLITE3_OPEN_READONLY);
    verify($db->querySingle('PRAGMA integrity_check') === 'ok', 'SQLite integrity');
    verify($db->query('PRAGMA foreign_key_check')->fetchArray() === false, 'SQLite foreign keys');
    $db->close();
    require '/var/www/html/vendor/autoload.php';
    $app = require '/var/www/html/bootstrap/app.php';
    $kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    mkdir('/tmp/views', 0700);
    config([
        'database.connections.sqlite.database' => '/restore-data/database.sqlite',
        'app.key' => $runtime['app_key'], 'app.url' => $runtime['app_url'], 'app.debug' => false,
        'migrator.operator_login' => $runtime['operator_login'], 'session.driver' => 'array',
        'view.compiled' => '/tmp/views', 'logging.default' => 'stderr',
    ]);
    DB::purge('sqlite');
    $app->forgetInstance('encrypter');
    Crypt::clearResolvedInstance('encrypter');
    foreach ($metadata['table_counts'] as $table => $count) {
        verify(DB::table($table)->count() === $count, 'Restored row count: '.$table);
    }
    $decrypted = 0;
    $passwords = 0;
    foreach (DB::table('saved_destinations')->cursor() as $account) {
        Crypt::decryptString($account->encrypted_password);
        $decrypted++;
        $passwords++;
    }
    foreach (DB::table('migration_requests')->cursor() as $request) {
        foreach (['google_token', 'destination_password', 'operator_invitation_token'] as $field) {
            if ($request->$field !== null) {
                $value = Crypt::decryptString($request->$field);
                if ($field === 'operator_invitation_token') {
                    verify(hash_equals($request->invitation_hash, hash('sha256', $value)), 'Invitation token matches its saved hash');
                }
                unset($value);
                $decrypted++;
                if ($field === 'destination_password') {
                    $passwords++;
                }
            }
        }
    }
    verify($decrypted > 0, 'Matching app key decrypts saved encrypted fields');
    echo 'Verified '.$passwords.' encrypted destination credential(s).'.PHP_EOL;
    if (\Illuminate\Support\Facades\Schema::hasTable('notification_settings')) {
        $smtpPassword = DB::table('notification_settings')->where('id', 1)->value('smtp_password');
        if ($smtpPassword !== null) {
            Crypt::decryptString($smtpPassword);
            verify(true, 'Restored SMTP credential decrypts with the matching app key');
        }
        $pathsForSettings = ['/operator/settings', '/operator/settings/notifications'];
    }
    $paths = ['/operator', '/operator/destinations'];
    $paths = array_merge($paths, $pathsForSettings ?? []);
    $completed = DB::table('migration_requests')->where('google_oauth', true)->where('status', 'test_succeeded')->value('id');
    if ($completed !== null) {
        $paths[] = '/operator/requests/'.$completed;
    }
    foreach ($paths as $path) {
        $request = Illuminate\Http\Request::create(rtrim($runtime['app_url'], '/').$path, 'GET', server: [
            'HTTP_TAILSCALE_USER_LOGIN' => $runtime['operator_login'],
        ]);
        $response = $kernel->handle($request);
        verify($response->getStatusCode() === 200, 'Restored operator page '.($path === '/operator' ? 'dashboard' : ($path === '/operator/destinations' ? 'destinations' : 'migration details')));
        if (str_starts_with($path, '/operator/requests/')) {
            verify(str_contains($response->getContent(), 'Migration complete'), 'Completed migration result visible');
        }
    }
    echo "Restored migration history and encrypted credentials verified without mailbox access.\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'Restore check failed ('.get_class($error)."). Secret values were not logged.\n");
    exit(1);
}
