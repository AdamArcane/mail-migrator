<p><strong>Connected source mailbox:</strong> {{ $job->google_authorized_email ?? 'Waiting for the recipient to choose and authorize a mailbox' }}</p>
<div class="scope-summary" aria-label="Recipient note">
    <p><strong>Recipient note:</strong></p>
    @if ($job->recipient_note)
        <p class="recipient-note-text">{{ $job->recipient_note }}</p>
    @else
        <p>No note provided yet.</p>
    @endif
</div>
@if ($job->source_provider === 'imap' && $job->imap_host)
    <p><strong>Source server:</strong> {{ $job->imap_host }} · {{ strtoupper($job->imap_security) }} · Port {{ $job->imap_port }}</p>
@endif
