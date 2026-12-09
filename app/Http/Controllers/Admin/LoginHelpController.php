<?php

namespace App\Http\Controllers\Admin;

use App\Models\LoginHelpRequest;
use App\Services\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Response;

class LoginHelpController extends AdminController
{
    public function index(): Response
    {
        $page = LoginHelpRequest::query()->with('user:id,name,email')->latest()->paginate(15)->withQueryString();

        return $this->render('Admin/LoginHelpRequests', 'Не получается войти', [
            'requests' => $page->through(fn (LoginHelpRequest $row) => [
                'id' => $row->id,
                'name' => $row->name,
                'clinic' => $row->clinic,
                'contact' => $row->contact,
                'message' => $row->message,
                'user' => $row->user ? ['id' => $row->user->id, 'name' => $row->user->name, 'email' => $row->user->email] : null,
                'resolved_at' => $row->resolved_at?->format('d.m.Y H:i'),
                'created_at' => $row->created_at?->format('d.m.Y H:i'),
            ])->toArray(),
        ]);
    }

    public function resolve(Request $request, LoginHelpRequest $loginHelpRequest): RedirectResponse
    {
        abort_if($loginHelpRequest->resolved_at !== null, 422);
        $loginHelpRequest->update(['resolved_at' => now()]);
        Audit::log('login_help.resolved', $loginHelpRequest, ['user_id' => $request->user()->id]);

        return back()->with('success', 'Обращение отмечено как обработанное.');
    }
}
