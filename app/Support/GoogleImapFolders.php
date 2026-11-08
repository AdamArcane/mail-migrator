<?php

namespace App\Support;

use RuntimeException;

class GoogleImapFolders
{
    public function discover(string $email, string $token): array
    {
        $socket = $this->connect();
        $deadline = microtime(true) + 15;

        try {
            if (! str_starts_with($this->readLine($socket, $deadline), '* OK ')) {
                throw new RuntimeException('Google IMAP did not accept the connection.');
            }

            $credentials = base64_encode("user={$email}\x01auth=Bearer {$token}\x01\x01");
            $this->send($socket, "A1 AUTHENTICATE XOAUTH2 {$credentials}");
            $this->complete($socket, 'A1', $deadline);

            return $this->listFolders($socket, $deadline);
        } finally {
            fclose($socket);
        }
    }

    protected function listFolders($socket, float $deadline): array
    {
        // LIST returns mailbox names and hierarchy delimiters without opening a mailbox.
        $this->send($socket, 'A2 LIST "" "*"');
        $folders = [];
        $nameBytes = 0;
        $this->complete($socket, 'A2', $deadline, function (string $line) use ($socket, $deadline, &$folders, &$nameBytes): void {
            if (! preg_match('/^\* LIST \(([^)]*)\) (NIL|"..?") (.+)$/iD', $line, $match)) {
                return;
            }

            $name = $match[3];
            if (preg_match('/^\{([0-9]{1,4})\}$/D', $name, $literal)) {
                $length = (int) $literal[1];
                $this->setReadTimeout($socket, $deadline);
                $name = stream_get_contents($socket, $length);
                if ($name === false || strlen($name) !== $length || $this->readLine($socket, $deadline) !== '') {
                    throw new RuntimeException('Google IMAP returned an incomplete mailbox name.');
                }
            } elseif (str_starts_with($name, '"') && str_ends_with($name, '"')) {
                $name = $this->unquote($name);
            }

            if ($name !== '' && mb_check_encoding($name, 'UTF-8')) {
                $nameBytes += strlen($name);
                if (count($folders) >= 5000 || $nameBytes > 1048576) {
                    throw new RuntimeException('IMAP returned too many mailbox names.');
                }
                $flags = explode(' ', strtolower($match[1]));
                $folders[] = [
                    'name' => $name,
                    'delimiter' => strcasecmp($match[2], 'NIL') === 0 ? null : $this->unquote($match[2]),
                    'selectable' => ! array_intersect(['\noselect', '\nonexistent'], $flags),
                ];
            }
        });

        return $folders;
    }

    protected function unquote(string $value): string
    {
        return strtr(substr($value, 1, -1), ['\\\\' => '\\', '\\"' => '"']);
    }

    /** @return resource */
    protected function connect()
    {
        $socket = @stream_socket_client('tls://imap.gmail.com:993', $code, $error, 5, context: stream_context_create([
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => 'imap.gmail.com'],
        ]));
        if ($socket === false) {
            throw new RuntimeException('Could not connect to Google IMAP.');
        }

        return $socket;
    }

    protected function complete($socket, string $tag, float $deadline, ?callable $untagged = null): void
    {
        for ($count = 0; $count < 20000; $count++) {
            $line = $this->readLine($socket, $deadline);
            if (str_starts_with($line, $tag.' ')) {
                if (str_starts_with($line, $tag.' OK ')) {
                    return;
                }

                break;
            }
            if ($tag === 'A1' && str_starts_with($line, '+')) {
                // Gmail requests an empty response after an XOAUTH2 authentication error.
                $this->send($socket, '');
            }
            if ($untagged !== null) {
                $untagged($line);
            }
        }

        throw new RuntimeException('Google IMAP did not complete the folder check.');
    }

    protected function readLine($socket, float $deadline): string
    {
        $this->setReadTimeout($socket, $deadline);
        $line = @fgets($socket, 8193);
        if ($line === false || ! str_ends_with($line, "\r\n")) {
            throw new RuntimeException('Google IMAP returned an incomplete response.');
        }

        return substr($line, 0, -2);
    }

    protected function setReadTimeout($socket, float $deadline): void
    {
        $remaining = (int) (($deadline - microtime(true)) * 1000000);
        if ($remaining <= 0) {
            throw new RuntimeException('Google IMAP folder discovery timed out.');
        }

        stream_set_timeout($socket, intdiv($remaining, 1000000), $remaining % 1000000);
    }

    protected function send($socket, string $command): void
    {
        $line = $command."\r\n";
        if (@fwrite($socket, $line) !== strlen($line)) {
            throw new RuntimeException('Could not send a Google IMAP command.');
        }
    }
}
