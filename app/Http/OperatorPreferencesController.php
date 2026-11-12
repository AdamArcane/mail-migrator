<?php

namespace App\Http;

use App\Support\OperatorPreferences;
use DateTimeZone;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class OperatorPreferencesController
{
    public function edit(Request $request)
    {
        return view('operator-preferences', [
            'preferences' => ($request->user()->preferences ?? []) + OperatorPreferences::DEFAULTS,
            'timezones' => DateTimeZone::listIdentifiers(),
        ]);
    }

    public function update(Request $request)
    {
        $preferences = $request->validate([
            'date_format' => ['required', 'string', Rule::in(array_keys(OperatorPreferences::DATE_FORMATS))],
            'time_format' => ['required', 'string', Rule::in(array_keys(OperatorPreferences::TIME_FORMATS))],
            'timezone' => ['required', 'string', 'timezone'],
            'theme' => ['required', 'string', Rule::in(array_keys(OperatorPreferences::THEMES))],
        ]);

        $operator = $request->user();
        $operator->preferences = $preferences + ($operator->preferences ?? []);
        $operator->save();

        return redirect()->route('operator.preferences')->with('operator_notice', 'Preferences saved.');
    }
}
