<?php

namespace App\Support;

use Illuminate\Validation\ValidationException;

final class FolderPlan
{
    public const MAX_BYTES = 524288;

    public static function fromEditor(?string $root, string $json, array $folders): array
    {
        if (array_any($folders, fn (string $folder) => str_contains($folder, '='))) {
            throw ValidationException::withMessages(['folder_overrides' => 'The folder planner cannot map a source folder whose name contains =. Deselect it before running preflight.']);
        }
        $plan = ['root' => $root ?? '', 'overrides' => json_decode($json, true, 8)];
        if (strlen($json) > self::MAX_BYTES || ! self::validEditor($plan, $folders)) {
            throw ValidationException::withMessages(['folder_overrides' => 'Use nonempty folder names separated by /. Each override must belong to a selected folder. Replace saved exact paths before adding a destination root.']);
        }
        return $plan;
    }

    public static function validEditor(mixed $plan, array $folders): bool
    {
        if (! is_array($plan) || ! is_string($plan['root'] ?? null)
            || ($plan['root'] !== '' && ! self::validPath($plan['root']))
            || ! is_array($plan['overrides'] ?? null) || ! array_is_list($plan['overrides'])
            || count($plan['overrides']) > count($folders)) {
            return false;
        }
        $seen = [];
        foreach ($plan['overrides'] as $row) {
            if (! is_array($row) || ! in_array($row['source'] ?? null, $folders, true)
                || isset($seen[$row['source']]) || ! is_string($row['path'] ?? null) || ! is_bool($row['exact'] ?? null)) {
                return false;
            }
            if ($row['exact']
                ? ($plan['root'] !== '' || ! SourceFolders::validName($row['path']) || str_contains($row['path'], '='))
                : ! self::validPath($row['path'])) {
                return false;
            }
            $seen[$row['source']] = true;
        }
        return true;
    }

    private static function validPath(string $path): bool
    {
        return SourceFolders::validName($path) && mb_check_encoding($path, 'UTF-8')
            && array_all(explode('/', $path), fn (string $part) => $part !== '' && trim($part) === $part);
    }

    public static function validResolved(mixed $plan, array $folders): bool
    {
        if (! is_array($plan) || ! is_string($plan['separator'] ?? null) || ! preg_match('/^[\x21-\x7e]$/D', $plan['separator'])
            || ! is_string($plan['namespace'] ?? null) || preg_match('/[^\x20-\x7e]/', $plan['namespace'])
            || ! is_array($plan['paths'] ?? null) || ! array_is_list($plan['paths']) || count($plan['paths']) !== count($folders)) {
            return false;
        }
        $targets = [];
        foreach ($plan['paths'] as $index => $row) {
            if (! is_array($row) || ($row['source'] ?? null) !== $folders[$index]
                || str_contains($row['source'], '=') || ! is_string($row['target'] ?? null)
                || ! SourceFolders::validName($row['target']) || ! is_bool($row['exists'] ?? null)) {
                return false;
            }
            $target = mb_strtolower(SourceFolders::displayName($row['target']), 'UTF-8');
            if (isset($targets[$target])) return false;
            $targets[$target] = true;
        }
        return true;
    }
}
