@if (($copyScope['date_from'] ?? null) || ($copyScope['date_through'] ?? null))
    <p><strong>Message dates:</strong> {{ $copyScope['date_from'] ?? 'Any' }} through {{ $copyScope['date_through'] ?? 'Any' }}</p>
@endif
@if (! empty($copyScope['folder_mapping']))
    <p><strong>Folder mapping:</strong> @foreach ($copyScope['folder_mapping'] as $source => $target){{ \App\Support\SourceFolders::displayName($source) }} → {{ \App\Support\SourceFolders::displayName($target) }}@if (! $loop->last), @endif @endforeach</p>
@endif
@if (($copyScope['source_provider'] ?? 'google') === 'google')
    <p><strong>Gmail labels:</strong> {{ ($copyScope['gmail_labels'] ?? 'folders') === 'skip_duplicates' ? 'Copy messages once across selected labels' : 'Copy each selected label as a folder' }}</p>
@endif
