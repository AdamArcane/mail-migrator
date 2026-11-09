<?php

namespace Tests;

use App\Support\GenericImapFolders;
use App\Support\ImapEndpoint;
use App\Support\SourceConnectionDiagnostic;
use PHPUnit\Framework\TestCase;

final class GenericImapFoldersTest extends TestCase
{
    private function service(string $response, bool $tls = true): array
    {
        [$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        fwrite($server, $response);
        $endpoint = $this->createStub(ImapEndpoint::class);
        $endpoint->method('resolve')->willReturn('8.8.8.8');
        $service = new class($endpoint, $client, $tls) extends GenericImapFolders {
            public array $connected = [];
            public function __construct($endpoint, private $socket, private bool $tls) { parent::__construct($endpoint); }
            protected function connectEndpoint(string $host, string $address, int $port, string $security) {
                $this->connected = [$host, $address, $port, $security];
                return $this->socket;
            }
            protected function enableTls($socket): bool { return $this->tls; }
        };
        return [$service, $server];
    }

    public function test_login_is_quoted_and_folder_names_are_returned_without_opening_mailboxes(): void
    {
        [$service, $server] = $this->service("* OK ready\r\nA1 OK logged in\r\n* LIST () \"/\" \"INBOX\"\r\nA2 OK listed\r\n");
        $folders = $service->discover('imap.example.com', 'CaseUser', 'pass"word');
        $commands = stream_get_contents($server);
        fclose($server);
        $this->assertSame(['imap.example.com', '8.8.8.8', 993, 'tls'], $service->connected);
        $this->assertSame('INBOX', $folders[0]['name']);
        $this->assertStringContainsString('A1 LOGIN "CaseUser" "pass\\"word"', $commands);
        $this->assertStringNotContainsString('SELECT', $commands);
    }

    public function test_failed_starttls_never_sends_the_password(): void
    {
        [$service, $server] = $this->service("* OK ready\r\nA0 OK start TLS\r\n", false);
        try {
            $service->discover('imap.example.com', 'CaseUser', 'private-password', 143, 'starttls');
            $this->fail('TLS failure was accepted.');
        } catch (\RuntimeException) {
            $commands = stream_get_contents($server);
            $this->assertStringContainsString('A0 STARTTLS', $commands);
            $this->assertStringNotContainsString('LOGIN', $commands);
            $this->assertStringNotContainsString('private-password', $commands);
        } finally { fclose($server); }
    }

    public function test_login_rejection_is_classified_without_retaining_the_server_response(): void
    {
        [$service, $server] = $this->service("* OK ready\r\nA1 NO private server details\r\n");
        try {
            $service->discover('imap.example.com', 'CaseUser', 'private-password');
            $this->fail('Rejected login was accepted.');
        } catch (\RuntimeException $error) {
            $this->assertSame('login_failed', SourceConnectionDiagnostic::reason($error));
            $this->assertStringNotContainsString('private server details', $error->getMessage());
        } finally {
            fclose($server);
        }
    }
}
