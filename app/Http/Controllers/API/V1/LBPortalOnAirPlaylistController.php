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

        $action = $request->input('action');
        if ($action === 'catalog') {
            $data = $request->validate([
                'action' => ['required', 'in:catalog'], 'date' => ['required', 'date_format:Y-m-d'],
                'titles' => ['present', 'array', 'max:50'], 'titles.*' => ['string', 'max:200'],
            ]);
            try {
                $payload = ['editions' => $provider->catalog($data['date'], $data['titles'])];
                $status = 200;
            } catch (EnpsWebException $exception) {
                $payload = ['error' => $exception->getMessage()];
                $status = $exception->status;
            } catch (\Throwable $exception) {
                Log::warning('Catalogul OnAir Plasma a eșuat.', ['exception_type' => get_class($exception)]);
                $payload = ['error' => 'Catalogul ENPS nu a putut fi actualizat.'];
                $status = 503;
            }
            return response()->json($payload, $status)
                ->header('Cache-Control', 'private, no-store')->header('Pragma', 'no-cache');
        }
        if ($action === 'catalog-range') {
            $data = $request->validate([
                'action' => ['required', 'in:catalog-range'], 'from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d'],
                'titles' => ['present', 'array', 'max:50'], 'titles.*' => ['string', 'max:200'],
            ]);
            try {
                $payload = ['editions' => $provider->catalogRange($data['from'], $data['to'], $data['titles'])];
                $status = 200;
            } catch (EnpsWebException $exception) {
                $payload = ['error' => $exception->getMessage()];
                $status = $exception->status;
            } catch (\Throwable $exception) {
                Log::warning('Catalogul OnAir Plasma pe interval a eșuat.', ['exception_type' => get_class($exception)]);
                $payload = ['error' => 'Catalogul ENPS nu a putut fi actualizat.'];
                $status = 503;
            }
            return response()->json($payload, $status)
                ->header('Cache-Control', 'private, no-store')->header('Pragma', 'no-cache');
        }
        $data = $request->validate([
            'action' => ['sometimes', 'in:snapshot'], 'sourceTitle' => ['required', 'string', 'max:200'],
            'date' => ['required_with:playlistId,selectionId', 'date_format:Y-m-d'], 'playlistId' => ['sometimes', 'required', 'string', 'max:100'],
            'selectionId' => ['sometimes', 'required', 'string', 'size:64', 'regex:/^[a-f0-9]{64}$/i'],
        ]);
        try {
            $snapshot = isset($data['date'])
                ? $provider->selectedSnapshot(trim($data['sourceTitle']), $data['date'], $data['playlistId'] ?? null, $data['selectionId'] ?? null)
                : $provider->currentSnapshot(trim($data['sourceTitle']));
            return response()->json(['snapshot' => $snapshot])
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
