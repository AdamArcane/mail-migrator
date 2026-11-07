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

    public static function save(string $host, string $login, string $encrypted): void
    {
        DB::table('saved_destinations')->upsert([
            'host' => $host, 'login' => $login, 'encrypted_password' => $encrypted,
        ], ['login', 'host'], ['encrypted_password']);
    }
}
