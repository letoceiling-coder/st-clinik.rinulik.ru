<?php

namespace App\Http\Controllers\Admin;

use App\Models\DeletionRequest;
use App\Services\Offers\OptOutService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Response;

class DeletionRequestController extends AdminController
{
    public function index(): Response
    {
        $rows = DeletionRequest::query()->with(['clinic:id,name,status', 'offer:id,short_code'])
            ->latest('id')
            ->limit(200)
            ->get()
            ->map(fn (DeletionRequest $r) => [
                'id' => $r->id,
                'at' => $r->created_at?->format('d.m.Y H:i'),
                'clinic' => $r->clinic?->only(['id', 'name', 'status']) ?? ['name' => $r->clinic_name],
                'source' => $r->source,
                'status' => $r->status,
                'comment' => $r->comment,
                'execute_after' => $r->execute_after?->format('d.m.Y H:i'),
                'result' => $r->result_note,
                'ownerless' => $r->clinic?->isOwnerless() ?? false,
                'offer_code' => $r->offer?->short_code,
            ])->values();

        return $this->render('Admin/DeletionRequests', 'Отказы и удаления', [
            'requests' => $rows,
            'statuses' => DeletionRequest::STATUSES,
        ]);
    }

    public function execute(Request $request, DeletionRequest $deletionRequest, OptOutService $optOut): RedirectResponse
    {
        abort_unless($deletionRequest->status === 'pending', 422);
        $clinic = $deletionRequest->clinic;
        if ($clinic === null || ! $clinic->isOwnerless()) {
            return back()->with('error', 'Удаление доступно только для клиник без владельца.');
        }
        $optOut->executeDeletion($deletionRequest, $request->user());

        return back()->with('success', 'Запрос выполнен.');
    }

    public function reject(Request $request, DeletionRequest $deletionRequest, OptOutService $optOut): RedirectResponse
    {
        abort_unless($deletionRequest->status === 'pending', 422);
        $optOut->reject($deletionRequest, $request->user());

        return back()->with('success', 'Запрос отклонён.');
    }
}
