<?php

namespace App\Support;

final class CustomOAuthImapFolders extends GoogleImapFolders
{
    public function __construct(private readonly string $host) {}

    protected function connect()
    {
        $address = app(ImapEndpoint::class)->resolve($this->host);
        $socket = @stream_socket_client('tls://'.$address.':993', $code, $error, 5, context: stream_context_create([
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $this->host, 'SNI_enabled' => true],
        ]));
        if ($socket === false) {
            throw new \RuntimeException('Could not connect to IMAP.');
        }
        return $socket;
    }
}
