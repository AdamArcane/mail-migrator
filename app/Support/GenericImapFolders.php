<?php

namespace App\Support;

class GenericImapFolders extends GoogleImapFolders
{
    public function __construct(private ImapEndpoint $endpoint) {}

    public function discover(string $host, string $login, string $password = '', int $port = 993, string $security = 'tls'): array
    {
        if (! ImapEndpoint::valid($host, $port, $security, $login) || $password === ''
            || strlen($password) > 1024 || preg_match('/[\x00-\x1f\x7f]/', $password)) {
            throw new \RuntimeException('Invalid IMAP connection settings.');
        }
        $address = $this->endpoint->resolve($host);
        $socket = $this->connectEndpoint($host, $address, $port, $security);
        $deadline = microtime(true) + 15;
        try {
            try {
                if (! preg_match('/^\* OK(?: |$)/i', $this->readLine($socket, $deadline))) {
                    throw new \RuntimeException();
                }
            } catch (\RuntimeException) {
                throw new \RuntimeException('IMAP server did not complete greeting.');
            }
            if ($security === 'starttls') {
                try {
                    $this->send($socket, 'A0 STARTTLS');
                    $this->complete($socket, 'A0', $deadline);
                    $this->setReadTimeout($socket, $deadline);
                    if (! $this->enableTls($socket)) throw new \RuntimeException();
                } catch (\RuntimeException) {
                    throw new \RuntimeException('IMAP STARTTLS check failed.');
                }
            }
            // No credentials are sent until encryption and certificate checks succeed.
            $quote = fn (string $value) => '"'.strtr($value, ['\\' => '\\\\', '"' => '\\"']).'"';
            try {
                $this->send($socket, 'A1 LOGIN '.$quote($login).' '.$quote($password));
                $this->complete($socket, 'A1', $deadline);
            } catch (\RuntimeException) {
                throw new \RuntimeException('IMAP login check failed.');
            }
            try {
                return $this->listFolders($socket, $deadline);
            } catch (\RuntimeException) {
                throw new \RuntimeException('IMAP folder listing failed.');
            }
        } finally {
            fclose($socket);
        }
    }

    protected function connectEndpoint(string $host, string $address, int $port, string $security)
    {
        // Resolve once, validate every returned A record, then pin the connection
        // to that address while verifying the original hostname and SNI.
        $context = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true,
            'peer_name' => $host, 'SNI_enabled' => true]]);
        $socket = @stream_socket_client(($security === 'tls' ? 'tls' : 'tcp').'://'.$address.':'.$port,
            $code, $error, 5, context: $context);
        if ($socket === false) throw new \RuntimeException('Could not connect to IMAP.');
        return $socket;
    }

    protected function enableTls($socket): bool
    {
        return @stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT) === true;
    }
}
