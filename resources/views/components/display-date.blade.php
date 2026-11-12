@use('App\Support\OperatorPreferences')
@use('Illuminate\Support\Carbon')
@props(['value', 'dateOnly' => false, 'empty' => '—'])
@if (filled($value))
@php
    $preferences = (auth()->user()?->preferences ?? []) + OperatorPreferences::DEFAULTS;
    $date = Carbon::parse($value, 'UTC');
    $dateFormat = OperatorPreferences::DATE_FORMATS[$preferences['date_format']];

    if ($dateOnly) {
        $datetime = $date->toDateString();
        $label = $date->format($dateFormat);
    } else {
        $date->setTimezone($preferences['timezone']);
        $datetime = $date->toIso8601String();
        $label = $date->format($dateFormat.' '.OperatorPreferences::TIME_FORMATS[$preferences['time_format']].' T');
    }
@endphp
<time datetime="{{ $datetime }}">{{ $label }}</time>@else{{ $empty }}@endif
