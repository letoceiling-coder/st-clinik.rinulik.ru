<?php

namespace App\Http\Controllers;

use App\Models\PrivacyRequest;
use App\Services\PrivacyRequestService;
use App\Services\Seo;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Response;

class PrivacyRequestController extends Controller
{
    public function show(Seo $seo): Response
    {
        $kinds = collect(PrivacyRequest::KINDS)->map(fn (string $label, string $value) => ['value' => $value, 'label' => $label])->values();

        return $this->page('PrivacyRequest/Show', [
            'kinds' => $kinds,
        ], $seo->private('Обращение о персональных данных'));
    }

    public function store(Request $request, PrivacyRequestService $service): RedirectResponse
    {
        $data = $service->validate($request->all());
        $service->create($data, $request->user());

        return back()->with('success', 'Обращение принято. Ответ будет направлен в течение 10 рабочих дней.');
    }
}
