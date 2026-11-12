@isset($migrationName)<p><strong>{{ $migrationName }}</strong></p>@endisset
<form method="post" action="{{ route('operator.follow-up.start', ['id' => $migrationId], false) }}">
    @csrf
    <div class="form-field">
        <label for="{{ $durationFieldId }}">Monitoring duration (hours)</label>
        <input type="number" id="{{ $durationFieldId }}" name="monitoring_hours" min="1" max="{{ $followUpSettings['max_monitoring_hours'] }}" value="{{ old('monitoring_hours', $followUpSettings['default_monitoring_hours']) }}" required>
        @error('monitoring_hours')<p class="field-error" role="alert">{{ $message }}</p>@enderror
    </div>
    <button type="submit" name="follow_up" value="monitor" class="button button-secondary">Start monitoring</button>
</form>
