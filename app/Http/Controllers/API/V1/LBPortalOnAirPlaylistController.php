<?php

namespace App\Http\Controllers\API\V1;

use App\Http\Controllers\Controller;
use App\Services\Enps\EnpsOnAirPlaylistProvider;
use App\Services\Enps\EnpsWebException;
use App\Services\LBPortal\LBPortalConnectionSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class LBPortalOnAirPlaylistController extends Controller
{
    public function __invoke(Request $request, LBPortalConnectionSettings $connection, EnpsOnAirPlaylistProvider $provider): JsonResponse
    {
        abort_unless($connection->authorizes($request->bearerToken()), 401, 'Unauthorized.');

        $data = $request->validate(['sourceTitle' => ['required', 'string', 'max:200']]);
        try {
            return response()->json(['snapshot' => $provider->currentSnapshot(trim($data['sourceTitle']))])
                ->header('Cache-Control', 'private, no-store')->header('Pragma', 'no-cache');
        } catch (EnpsWebException $exception) {
            return response()->json(['error' => $exception->getMessage()], $exception->status)
                ->header('Cache-Control', 'no-store');
        } catch (\Throwable $exception) {
            Log::warning('Cererea OnAir Plasma a eșuat.', ['exception_type' => get_class($exception)]);
            return response()->json(['error' => 'Playlistul Plasma nu a putut fi actualizat. Datele salvate anterior au fost păstrate.'], 503)
                ->header('Cache-Control', 'no-store');
        }
    }
}
