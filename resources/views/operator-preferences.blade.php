@extends('operator-layout')
@use('App\Support\OperatorPreferences')
@section('title', 'Preferences')
@section('content')
@php($example = new DateTimeImmutable('2026-11-23 14:30:00', new DateTimeZone('UTC')))
<div class="page-heading"><h1>Preferences</h1></div>

<div class="operator-flow settings-flow">
    @if (session('operator_notice'))
        <p class="notice notice-success" role="status">{{ session('operator_notice') }}</p>
    @endif
    <form method="post" action="{{ route('operator.preferences.save', absolute: false) }}" class="operator-card form-card">
        @csrf
        <h2>Appearance</h2>
        <div class="form-field">
            <label for="theme">Theme</label>
            <select id="theme" name="theme" aria-describedby="theme-hint @error('theme') theme-error @enderror"
                    @unless($errors->any()) data-theme-fallback @endunless @error('theme') aria-invalid="true" @enderror>
                @foreach (OperatorPreferences::THEMES as $value => $label)
                    <option value="{{ $value }}" @selected(old('theme', $preferences['theme']) === $value)>{{ $label }}</option>
                @endforeach
            </select>
            <p class="field-hint" id="theme-hint">System follows your device’s appearance setting.</p>
            @error('theme')<p class="field-error" id="theme-error" role="alert">{{ $message }}</p>@enderror
        </div>

        <h2>Regional settings</h2>
        <div class="settings-grid">
            <div class="form-field">
                <label for="date-format">Date format</label>
                <select id="date-format" name="date_format" @error('date_format') aria-invalid="true" aria-describedby="date-format-error" @enderror>
                    @foreach (OperatorPreferences::DATE_FORMATS as $value => $format)
                        <option value="{{ $value }}" @selected(old('date_format', $preferences['date_format']) === $value)>{{ $example->format($format) }}</option>
                    @endforeach
                </select>
                @error('date_format')<p class="field-error" id="date-format-error" role="alert">{{ $message }}</p>@enderror
            </div>
            <div class="form-field">
                <label for="time-format">Clock format</label>
                <select id="time-format" name="time_format" @error('time_format') aria-invalid="true" aria-describedby="time-format-error" @enderror>
                    @foreach (OperatorPreferences::TIME_FORMATS as $value => $format)
                        <option value="{{ $value }}" @selected(old('time_format', $preferences['time_format']) === $value)>{{ $example->format($format) }}</option>
                    @endforeach
                </select>
                @error('time_format')<p class="field-error" id="time-format-error" role="alert">{{ $message }}</p>@enderror
            </div>
        </div>
        <div class="form-field">
            <label for="timezone">Time zone</label>
            <select id="timezone" name="timezone" aria-describedby="timezone-hint @error('timezone') timezone-error @enderror"
                    @error('timezone') aria-invalid="true" @enderror>
                <option value="UTC" @selected(old('timezone', $preferences['timezone']) === 'UTC')>UTC</option>
                @foreach ($timezones as $timezone)
                    @continue($timezone === 'UTC')
                    <option value="{{ $timezone }}" @selected(old('timezone', $preferences['timezone']) === $timezone)>{{ str_replace('_', ' ', $timezone) }}</option>
                @endforeach
            </select>
            <p class="field-hint" id="timezone-hint">Applies to workspace timestamps, including migration activity and email delivery history.</p>
            @error('timezone')<p class="field-error" id="timezone-error" role="alert">{{ $message }}</p>@enderror
        </div>
        <div class="form-actions"><button type="submit">Save preferences</button></div>
    </form>
</div>
@endsection
