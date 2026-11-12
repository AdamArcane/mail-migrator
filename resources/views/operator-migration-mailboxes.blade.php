<aside class="migration-context" aria-label="Migration details">
    <section class="operator-card migration-mailboxes" aria-labelledby="migration-mailboxes-heading">
        <h2 id="migration-mailboxes-heading">Mailboxes</h2>
        <dl>
            <div>
                <dt>Source</dt>
                <dd>{{ $scope['source'] ?? $job->google_authorized_email ?? $job->expected_source_email ?? 'Waiting for connection' }}</dd>
                @if ($sourceHost = $scope['source_host'] ?? $job->imap_host ?? null)
                    <dd class="field-hint">{{ $sourceHost }}</dd>
                @endif
            </div>
            <div>
                <dt>Destination</dt>
                <dd>{{ $scope['destination'] ?? 'Choose during setup' }}</dd>
                @if (isset($scope['destination_host']))
                    <dd class="field-hint">{{ $scope['destination_host'] }}</dd>
                @endif
            </div>
        </dl>
    </section>

    @if (isset($scope['folders']))
        <x-migration-panel-section title="Copy scope">
            <x-slot:summary>{{ count($scope['folders']) }} {{ Str::plural('folder', count($scope['folders'])) }}</x-slot:summary>
            <ul class="migration-scope-folders" aria-label="Selected folders">
                @foreach ($scope['folders'] as $folder)
                    <li>{{ \App\Support\SourceFolders::displayName($folder) }}</li>
                @endforeach
            </ul>
            @include('copy-controls-summary', ['copyScope' => $scope])
        </x-migration-panel-section>
    @endif

    @if ($job->recipient_note)
        <x-migration-panel-section title="Recipient note">
            <p class="recipient-note-text">{{ $job->recipient_note }}</p>
        </x-migration-panel-section>
    @endif
</aside>
