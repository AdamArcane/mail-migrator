<div class="preflight-ready">
    <p>Mailbox access is retained until <x-display-date :value="$job->credentials_retained_until" />.</p>
    <form method="post" action="{{ route('operator.follow-up.start', ['id' => $job->id], false) }}">
        @csrf
        <button type="submit" name="follow_up" value="rerun" class="button button-secondary">Rerun migration</button>
    </form>
    @include('migration-monitoring-form', ['migrationId' => $job->id, 'durationFieldId' => 'follow-up-hours'])
</div>
