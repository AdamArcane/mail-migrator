<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

final class MigrationDestination
{
    private const HOST = '/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?\z/i';

    private const LOGIN = '/\A[A-Za-z0-9][\x21-\x7e]*\z/';

    public static function rules(): array
    {
        return [
            'host' => ['required', 'string', 'max:253', 'regex:'.self::HOST],
            'login' => ['required', 'string', 'max:254', 'regex:'.self::LOGIN],
            'password' => ['required', 'string', 'max:1024', 'regex:/\A[^\r\n\x00]+\z/'],
        ];
    }

    public static function validEndpoint(string $host, string $login): bool
    {
        return strlen($host) <= 253 && preg_match(self::HOST, $host)
            && strlen($login) <= 254 && preg_match(self::LOGIN, $login);
    }

    public static function savedConnection(object $job, array $scope): ?object
    {
        foreach (array_unique(array_filter([$job->destination_draft_id ?? null, $job->destination_mailbox_id ?? null])) as $id) {
            $connection = MailboxConnection::find($id);
            if (MailboxConnection::destinationUsable($connection) && MailboxConnection::matchesDestination($connection, $scope)) {
                return $connection;
            }
        }

        if (! ($scope['managed_destination'] ?? false)) {
            return null;
        }
        $oauth = ($scope['destination_provider'] ?? 'imap') !== 'imap';
        $saved = MailboxConnection::saved()->first(fn ($account) => ! $account->reconnect && MailboxConnection::matchesDestination($account, $scope));
        if ($saved === null) {
            return null;
        }

        if ($oauth) {
            $connection = MailboxConnection::find($saved->connection_id);

            return MailboxConnection::destinationUsable($connection) && MailboxConnection::matchesDestination($connection, $scope)
                ? $connection : null;
        }

        $password = DB::table('saved_destinations')->where('id', $saved->id)
            ->where('host', $saved->host)->where('login', $saved->login)->whereNotNull('encrypted_password');
        if (MailboxConnection::available()) {
            $password->where('provider', 'imap')->where('security', $saved->security);
        }

        return $password->first(['encrypted_password']);
    }

    public static function save(string $host, string $login, string $encrypted): void
    {
        MailboxConnection::save((object) [
            'host' => $host, 'login' => $login, 'provider' => 'imap', 'security' => 'tls', 'encrypted_password' => $encrypted,
        ]);
    }
}
