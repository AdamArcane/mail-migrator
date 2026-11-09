<?php

namespace App\Support;

use Illuminate\Validation\ValidationException;

final class CopyControls
{
    public static function fromInput(array $input, array $selected, bool $google): array
    {
        $mapping = [];
        $targets = [];
        foreach (self::lines($input['folder_mapping'] ?? '', 'folder_mapping') as $line) {
            $parts = explode('=', $line, 2);
            if (count($parts) !== 2) {
                throw ValidationException::withMessages(['folder_mapping' => 'Enter one source=destination folder pair per line.']);
            }
            [$source, $destination] = $parts;
            if (! in_array($source, $selected, true) || ! SourceFolders::validName($destination)
                || str_contains($destination, '=') || isset($mapping[$source])) {
                throw ValidationException::withMessages(['folder_mapping' => 'Use each included source folder once and a valid destination folder name.']);
            }
            $mapping[$source] = $destination;
        }
        foreach ($selected as $source) {
            $target = $mapping[$source] ?? $source;
            if (isset($targets[$target])) {
                throw ValidationException::withMessages(['folder_mapping' => 'Each included folder must have a different destination.']);
            }
            $targets[$target] = true;
        }

        $from = self::date($input['date_from'] ?? null, 'date_from');
        $through = self::date($input['date_through'] ?? null, 'date_through');
        if ($from !== null && $through !== null && $from > $through) {
            throw ValidationException::withMessages(['date_through' => 'The end date must be on or after the start date.']);
        }
        $gmail = $input['gmail_labels'] ?? 'folders';
        if (! in_array($gmail, $google ? ['folders', 'skip_duplicates'] : ['folders'], true)) {
            throw ValidationException::withMessages(['gmail_labels' => 'Choose an available Gmail label option.']);
        }
        return ['date_from' => $from, 'date_through' => $through,
            'folder_mapping' => $mapping, 'gmail_labels' => $gmail];
    }

    public static function valid(array $scope): bool
    {
        try {
            $controls = self::fromInput([
                'date_from' => $scope['date_from'] ?? null,
                'date_through' => $scope['date_through'] ?? null,
                'folder_mapping' => implode("\n", array_map(fn ($source, $target) => $source.'='.$target,
                    array_keys($scope['folder_mapping'] ?? []), array_values($scope['folder_mapping'] ?? []))),
                'gmail_labels' => $scope['gmail_labels'] ?? 'folders',
            ], $scope['folders'], ($scope['source_provider'] ?? 'google') === 'google');
            return ! array_key_exists('exclude_folders', $scope)
                && $controls['folder_mapping'] === ($scope['folder_mapping'] ?? []);
        } catch (\Throwable) {
            return false;
        }
    }

    private static function lines(string $value, string $field): array
    {
        if (strlen($value) > 32768) {
            throw ValidationException::withMessages([$field => 'This list is too long.']);
        }
        $lines = array_values(array_filter(preg_split('/\r\n|\n|\r/', $value), fn ($line) => trim($line) !== ''));
        if (count($lines) > SourceFolders::MAX_SELECTION || count($lines) !== count(array_unique($lines))) {
            throw ValidationException::withMessages([$field => 'Use no more than 500 distinct folder lines.']);
        }
        return $lines;
    }

    private static function date(?string $value, string $field): ?string
    {
        if ($value === null || $value === '') return null;
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if ($date === false || $date->format('Y-m-d') !== $value || $value < '1900-01-01' || $value > '9998-12-31') {
            throw ValidationException::withMessages([$field => 'Enter a valid date.']);
        }
        return $value;
    }
}
