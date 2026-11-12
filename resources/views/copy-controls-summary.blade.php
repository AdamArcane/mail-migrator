@if (($copyScope['date_from'] ?? null) || ($copyScope['date_through'] ?? null))
    <p><strong>Message dates:</strong> <x-display-date :value="$copyScope['date_from'] ?? null" :date-only="true" empty="Any" /> through <x-display-date :value="$copyScope['date_through'] ?? null" :date-only="true" empty="Any" /></p>
@endif
@if (! empty($copyScope['folder_mapping']))
    <p><strong>Folder mapping:</strong> @foreach ($copyScope['folder_mapping'] as $source => $target){{ \App\Support\SourceFolders::displayName($source) }} → {{ \App\Support\SourceFolders::displayName($target) }}@if (! $loop->last), @endif @endforeach</p>
@endif
@if (! empty($copyScope['folder_tree']['root']))
    <p><strong>Destination root:</strong> {{ $copyScope['folder_tree']['root'] }}</p>
@endif
@if (! empty($copyScope['folder_tree']['overrides']))
    <p><strong>Folder overrides:</strong> @foreach ($copyScope['folder_tree']['overrides'] as $override){{ \App\Support\SourceFolders::displayName($override['source']) }} → {{ $override['exact'] ? \App\Support\SourceFolders::displayName($override['path']) : $override['path'] }}@if (! $loop->last), @endif @endforeach</p>
@endif
@if (($copyScope['source_provider'] ?? 'google') === 'google')
    <p><strong>Gmail labels:</strong> {{ ($copyScope['gmail_labels'] ?? 'folders') === 'skip_duplicates' ? 'Copy messages once across selected labels' : 'Copy each selected label as a folder' }}</p>
@endif
