<?php

namespace App\Support;

use Illuminate\Console\Command;
use Symfony\Component\Process\Process;

final class DevelopmentRuntime
{
    private array $processes = [];
    private array $identities = [];
    private bool $stopping = false;

    private function directory(): string
    {
        $directory = storage_path('framework/runtime');
        if (! is_dir($directory)) {
            mkdir($directory, 0700, true);
        }
        return $directory;
    }

    private function identity(int $pid): ?string
    {
        $file = '/proc/'.$pid.'/stat';
        if (! is_readable($file)) {
            return null;
        }
        $stat = file_get_contents($file);
        $fields = explode(' ', substr($stat, strrpos($stat, ')') + 2));
        return ($fields[0] ?? '') === 'Z' ? null : ($fields[19] ?? null);
    }

    private function state(): ?array
    {
        $file = $this->directory().'/development.json';
        clearstatcache(true, $file);
        $state = is_file($file) ? json_decode(file_get_contents($file), true) : null;
        return is_array($state) && $this->identity($state['pid']) === $state['identity'] ? $state : null;
    }

    public function command(Command $command): int
    {
        $action = $command->argument('action');
        if (! in_array($action, ['start', 'run', 'stop', 'restart', 'status'], true)) {
            $command->error('Use start, stop, restart or status.');
            return 2;
        }
        $state = $this->state();
        if ($action === 'restart') {
            if ($state) {
                posix_kill($state['pid'], SIGTERM);
                $command->info('Waiting for the previous runtime and any active migration to finish.');
                while ($this->state()) {
                    usleep(200000);
                }
            }
            $state = null;
            $action = 'start';
        }
        if ($action === 'status') {
            $command->line($state ? 'Development runtime '.$state['status'].' (PID '.$state['pid'].').' : 'Development runtime stopped.');
            return $state ? 0 : 1;
        }
        if ($action === 'stop') {
            if ($state) {
                posix_kill($state['pid'], SIGTERM);
                $command->info('Stop requested. Scheduling stops first; an active migration is allowed to finish.');
            } else {
                $command->info('Development runtime already stopped.');
            }
            return 0;
        }
        if ($state) {
            $command->error('Development runtime is already running.');
            return 1;
        }
        $host = $command->option('host');
        $port = filter_var($command->option('port'), FILTER_VALIDATE_INT);
        if (! filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) || $port < 1024 || $port > 65535) {
            $command->error('Use an IPv4 address and a port from 1024 to 65535.');
            return 2;
        }
        if ($command->option('background') && $action !== 'run') {
            $parts = [PHP_BINARY, base_path('artisan'), 'migrator:dev', 'run', '--host='.$host, '--port='.$port];
            $starter = new Process(['python3', base_path('ops/background.py'), storage_path('logs/dev.log'), ...$parts], base_path());
            $starter->mustRun();
            for ($i = 0; $i < 100; $i++) {
                usleep(100000);
                if ($this->state()) {
                    $command->info('Development runtime started. Logs: storage/logs/dev.log');
                    return 0;
                }
            }
            $command->error('Startup failed; inspect storage/logs/dev.log.');
            return 1;
        }

        $lock = fopen($this->directory().'/development.lock', 'ce');
        if (! flock($lock, LOCK_EX | LOCK_NB)) {
            $command->error('Another development runtime is starting or running.');
            return 1;
        }
        $context = stream_context_create(['socket' => ['so_reuseaddr' => true]]);
        $socket = @stream_socket_server('tcp://'.$host.':'.$port, $errorCode, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
        if ($socket === false) {
            $command->error('The web port is already in use. Stop the existing web server or choose --port.');
            return 1;
        }
        fclose($socket);
        $workerRoot = config('migrator.worker_root');
        if (! is_dir($workerRoot)) {
            mkdir($workerRoot, 0700, true);
        }
        chmod($workerRoot, 0700);
        $environment = ['ARCANE_WORKER_ROOT' => $workerRoot, 'ARCANE_WORKER_RUNTIME' => config('migrator.worker_runtime')];
        pcntl_async_signals(true);
        pcntl_signal(SIGTERM, fn () => $this->stopping = true);
        pcntl_signal(SIGINT, fn () => $this->stopping = true);
        $commands = [
            // The CLI web server omits process env from $_SERVER. Laravel reads the storage override from $_ENV.
            'web' => [PHP_BINARY, '-d', 'variables_order=EGPCS', '-d', 'opcache.enable=0', '-S', $host.':'.$port,
                '-t', public_path(), base_path('ops/dev-router.php')],
            'queue' => [PHP_BINARY, base_path('artisan'), 'queue:listen', 'database', '--queue=migrations', '--sleep=3', '--tries=1', '--timeout=25400'],
            'scheduler' => [PHP_BINARY, base_path('artisan'), 'schedule:work'],
        ];
        $exit = 0;
        try {
            foreach ($commands as $role => $arguments) {
                $process = new Process(['setsid', ...$arguments], base_path(), $environment + ['PHP_CLI_SERVER_WORKERS' => '4']);
                $process->setTimeout(null);
                if ($role === 'web') {
                    // Request URLs must not enter combined development logs.
                    $process->disableOutput();
                    $process->start();
                } else {
                    $process->start(static function (string $type, string $text) use ($role): void {
                        file_put_contents(storage_path('logs/dev-workers.log'), '['.$role.'] '.$text, FILE_APPEND);
                    });
                }
                $this->processes[$role] = $process;
                $this->identities[$role] = ['pid' => $process->getPid(), 'identity' => $this->identity($process->getPid())];
            }
            usleep(500000);
            foreach ($this->processes as $role => $process) {
                if (! $process->isRunning()) {
                    throw new \RuntimeException($role.' exited during startup.');
                }
            }
            RuntimeHealth::heartbeat('queue');
            RuntimeHealth::heartbeat('scheduler');
            $this->writeState('running');
            $command->info('Web: http://'.$host.':'.$port.' | Laravel queue and scheduler running. Ctrl+C stops all.');
            while (! $this->stopping) {
                foreach ($this->processes as $role => $process) {
                    if ($role !== 'web') {
                        $process->getIncrementalOutput();
                        $process->getIncrementalErrorOutput();
                    }
                    if (! $process->isRunning()) {
                        throw new \RuntimeException($role.' exited; stopping the development runtime.');
                    }
                }
                usleep(200000);
            }
        } catch (\Throwable $error) {
            $command->error($error->getMessage());
            $exit = 1;
        } finally {
            $this->writeState('stopping');
            $this->stopProcess('scheduler');
            $workerLock = fopen($workerRoot.'/worker.lock', 'ce');
            $command->info('Waiting for any active migration to finish before stopping workers.');
            while (! flock($workerLock, LOCK_EX | LOCK_NB)) {
                usleep(200000);
            }
            $this->stopProcess('queue');
            fclose($workerLock);
            $this->stopProcess('web');
            @unlink($this->directory().'/development.json');
            @unlink($this->directory().'/queue.heartbeat');
            @unlink($this->directory().'/scheduler.heartbeat');
            fclose($lock);
        }
        return $exit;
    }

    private function writeState(string $status): void
    {
        $state = ['pid' => getmypid(), 'identity' => $this->identity(getmypid()), 'status' => $status, 'components' => $this->identities];
        $temporary = tempnam($this->directory(), '.state-');
        file_put_contents($temporary, json_encode($state, JSON_THROW_ON_ERROR));
        rename($temporary, $this->directory().'/development.json');
    }

    private function stopProcess(string $role): void
    {
        $process = $this->processes[$role] ?? null;
        if (! $process) {
            return;
        }
        $record = $this->identities[$role];
        $pid = $record['pid'];
        $current = $this->identity($pid);
        if ($current !== null && $current !== $record['identity']) {
            throw new \RuntimeException('Process identity changed; refusing to signal an unrelated process.');
        }
        @posix_kill(-$pid, SIGTERM);
        for ($i = 0; $i < 30 && $process->isRunning(); $i++) {
            usleep(100000);
        }
        // Also kill surviving group members if the group leader exited first.
        @posix_kill(-$pid, SIGKILL);
        try {
            $process->wait();
        } catch (\Symfony\Component\Process\Exception\ProcessSignaledException) {
            // Termination signals are expected when stopping managed components.
        }
    }
}
