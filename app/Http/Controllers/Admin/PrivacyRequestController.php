<?php

namespace App\Http\Controllers\Admin;

use App\Models\PrivacyRequest;
use App\Services\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Response;

class PrivacyRequestController extends AdminController
{
    public function index(Request $request): Response
    {
        $page = PrivacyRequest::query()->latest()->paginate(15)->withQueryString();

        return $this->render('Admin/PrivacyRequests', 'Обращения о персональных данных', [
            'requests' => $page->through(fn (PrivacyRequest $row) => [
                'id' => $row->id,
                'name' => $row->name,
                'contact' => $row->contact,
                'kind' => PrivacyRequest::KINDS[$row->kind] ?? $row->kind,
                'message' => $row->message,
                'resolved' => $row->isResolved(),
                'resolved_at' => $row->resolved_at?->format('d.m.Y H:i'),
                'created_at' => $row->created_at?->format('d.m.Y H:i'),
            ])->toArray(),
        ]);
    }

    public function resolve(Request $request, PrivacyRequest $privacyRequest): RedirectResponse
    {
        abort_if($privacyRequest->isResolved(), 422);

        $privacyRequest->update(['resolved_at' => now()]);

        Audit::log('privacy_request.resolved', $privacyRequest, ['user_id' => $request->user()->id]);

        return back()->with('success', 'Обращение отмечено как обработанное.');
    }
}
