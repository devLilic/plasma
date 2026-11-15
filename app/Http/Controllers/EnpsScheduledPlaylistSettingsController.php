<?php

namespace App\Http\Controllers;

use App\Services\Enps\EnpsScheduledPlaylistSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class EnpsScheduledPlaylistSettingsController extends Controller
{
    public function updateImport(Request $request, EnpsScheduledPlaylistSettings $settings): RedirectResponse
    {
        $validated = $request->validate([
            'titles' => ['required', 'array', 'max:30'],
            'titles.*' => ['required', 'string', 'max:200'],
            'runAt' => ['required', 'date_format:H:i'],
        ]);

        $settings->saveImportSettings($validated['titles'], $validated['runAt']);

        return back()->with('status', 'enps-scheduled-import-updated');
    }

    public function updateWeekdayLineup(Request $request, EnpsScheduledPlaylistSettings $settings): RedirectResponse
    {
        $rules = ['weekdays' => ['required', 'array']];
        foreach (EnpsScheduledPlaylistSettings::WEEKDAYS as $day) {
            $rules["weekdays.{$day}"] = ['present', 'array', 'max:30'];
            $rules["weekdays.{$day}.*"] = [
                'string',
                'max:200',
                Rule::in($settings->importSettings()['titles']),
            ];
        }
        $validated = $request->validate($rules);

        $settings->saveWeekdayLineups($validated['weekdays']);

        return back()->with('status', 'enps-weekday-lineup-updated');
    }
}
