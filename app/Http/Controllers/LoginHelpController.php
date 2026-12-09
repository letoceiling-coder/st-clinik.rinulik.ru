<?php

namespace App\Http\Controllers;

use App\Models\LoginHelpRequest;
use App\Models\User;
use App\Services\Auth\RecoveryContacts;
use App\Services\ConsentRecorder;
use App\Services\PlatformStaffNotifier;
use App\Services\Seo;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Response;

/** «Не получается войти»: обращение в поддержку с телефоном или e-mail аккаунта или клиники. */
class LoginHelpController extends Controller
{
    public function show(Seo $seo): Response
    {
        return $this->page('Auth/LoginHelp', [], $seo->private('Не получается войти'));
    }

    public function store(Request $request, RecoveryContacts $contacts, ConsentRecorder $consents, PlatformStaffNotifier $notifier): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'clinic' => ['nullable', 'string', 'max:200'],
            'contact' => ['required', 'string', 'max:120'],
            'message' => ['nullable', 'string', 'max:2000'],
            'consent' => ['accepted'],
            'website' => ['prohibited'],
        ], [
            'name.required' => 'Укажите имя.',
            'contact.required' => 'Укажите телефон или e-mail, по которому с вами связаться.',
            'consent.accepted' => 'Необходимо согласие на обработку персональных данных.',
        ]);

        $helpRequest = LoginHelpRequest::query()->create([
            'name' => trim($data['name']),
            'clinic' => filled($data['clinic'] ?? null) ? trim($data['clinic']) : null,
            'contact' => trim($data['contact']),
            'message' => filled($data['message'] ?? null) ? trim($data['message']) : null,
            'user_id' => $this->matchUser(trim($data['contact']), $contacts)?->id,
            'ip_hash' => hash('sha256', ($request->ip() ?? '').config('app.key')),
        ]);

        $consents->record('login_help', $helpRequest, $request->user(), 'login_help');
        $notifier->notify('admin.users', 'login_help', 'Не получается войти', "Обращение №{$helpRequest->id}: {$helpRequest->name}.", route('admin.login-help'));

        return back()->with('success', 'Обращение принято. Поддержка проверит данные и пришлёт ссылку для входа в подтверждённый канал клиники или свяжется с вами.');
    }

    private function matchUser(string $contact, RecoveryContacts $contacts): ?User
    {
        if (str_contains($contact, '@')) {
            return User::query()->whereRaw('lower(email) = ?', [mb_strtolower($contact)])->first();
        }

        return $contacts->ownersByPhone($contact)->first()['user'] ?? null;
    }
}
