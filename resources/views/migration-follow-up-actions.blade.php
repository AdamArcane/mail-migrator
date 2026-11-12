<div class="preflight-ready">
    <p>Mailbox access is retained until <x-display-date :value="$job->credentials_retained_until" />.</p>
    <form method="post" action="{{ route('operator.follow-up.start', ['id' => $job->id], false) }}">
        @csrf
        <button type="submit" name="follow_up" value="rerun" class="button button-secondary">Rerun migration</button>
    </form>
    <form method="post" action="{{ route('operator.follow-up.start', ['id' => $job->id], false) }}">
        @csrf
        <div class="form-field">
            <label for="follow-up-hours">Monitoring duration (hours)</label>
            <input type="number" id="follow-up-hours" name="monitoring_hours" min="1" max="{{ $followUpSettings['max_monitoring_hours'] }}" value="{{ old('monitoring_hours', $followUpSettings['default_monitoring_hours']) }}" required>
            @error('monitoring_hours')<p class="field-error" role="alert">{{ $message }}</p>@enderror
        </div>
        <button type="submit" name="follow_up" value="monitor" class="button button-secondary">Start monitoring</button>
    </form>
</div>
