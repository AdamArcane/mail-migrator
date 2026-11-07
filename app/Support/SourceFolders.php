<?php

namespace App\Support;

final class SourceFolders
{
    public const MAX_SELECTION = 500;

    public static function validName(string $name): bool
    {
        return $name !== '' && strlen($name) <= 8192
            && ! preg_match('/[\x00-\x1f\x7f]/', $name);
    }

    public static function tree(array $mailboxes): array
    {
        usort($mailboxes, fn (array $a, array $b) => strnatcasecmp($a['name'], $b['name']));
        $tree = [];
        foreach ($mailboxes as $mailbox) {
            $delimiter = $mailbox['delimiter'];
            $parts = $delimiter === null || $delimiter === ''
                ? [$mailbox['name']] : explode($delimiter, $mailbox['name']);
            $children = &$tree;
            foreach ($parts as $part) {
                $key = 'part:'.$part;
                $children[$key] ??= ['label' => self::displayName($part), 'name' => null, 'children' => []];
                $node = &$children[$key];
                $children = &$node['children'];
            }
            if ($mailbox['selectable'] && self::validName($mailbox['name'])) {
                $node['name'] = $mailbox['name'];
            }
            unset($node, $children);
        }

        return $tree;
    }

    public static function displayName(string $name): string
    {
        return str_contains($name, '&') && mb_check_encoding($name, 'UTF7-IMAP')
            ? mb_convert_encoding($name, 'UTF-8', 'UTF7-IMAP') : $name;
    }
}
