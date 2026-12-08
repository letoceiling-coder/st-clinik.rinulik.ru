<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Clinic;
use App\Models\ClinicStatEvent;
use App\Services\Clinics\ClinicStatRecorder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ClinicStatController extends Controller
{
    public function store(Request $request, int $clinicId, ClinicStatRecorder $recorder): JsonResponse
    {
        $data = $request->validate([
            'event' => ['required', 'string', Rule::in([
                ClinicStatEvent::PHONE,
                ClinicStatEvent::FAVORITE,
                ClinicStatEvent::COMPARE,
            ])],
        ]);

        if (! Clinic::published()->whereKey($clinicId)->exists()) {
            abort(404);
        }

        $recorder->record($clinicId, $data['event']);

        return response()->json(['ok' => true]);
    }
}
