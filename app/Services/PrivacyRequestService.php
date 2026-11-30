<?php

namespace App\Services;

use App\Models\PrivacyRequest;
use App\Models\User;
use App\Notifications\PrivacyRequestNotification;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PrivacyRequestService
{
    public function __construct(private readonly ConsentRecorder $consents) {}

    /** @param array<string,mixed> $input */
    public function validate(array $input): array
    {
        $validator = Validator::make($input, [
            'name' => ['required', 'string', 'max:120'],
            'contact' => ['required', 'string', 'max:120'],
            'kind' => ['required', 'string', Rule::in(array_keys(PrivacyRequest::KINDS))],
            'message' => ['required', 'string', 'max:2000'],
            'consent' => ['accepted'],
            'website' => ['prohibited'],
        ], [
            'name.required' => 'Укажите имя.',
            'name.max' => 'Имя — не более 120 символов.',
            'contact.required' => 'Укажите телефон или e-mail, который вы использовали на сайте.',
            'contact.max' => 'Контакт — не более 120 символов.',
            'kind.required' => 'Выберите вид обращения.',
            'kind.in' => 'Выберите вид обращения из списка.',
            'message.required' => 'Опишите суть обращения.',
            'message.max' => 'Текст — не более 2000 символов.',
            'consent.accepted' => 'Необходимо согласие на обработку персональных данных.',
        ]);

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        return $validator->validated();
    }

    /** @param array<string,mixed> $data */
    public function create(array $data, ?User $user = null): PrivacyRequest
    {
        $request = PrivacyRequest::query()->create([
            'name' => trim($data['name']),
            'contact' => trim($data['contact']),
            'kind' => $data['kind'],
            'message' => trim($data['message']),
            'ip_hash' => hash('sha256', (request()->ip() ?? '').config('app.key')),
        ]);

        $this->consents->record('privacy_request', $request, $user, 'privacy_request');

        app(PlatformStaffNotifier::class)->notify(
            'admin.users',
            'privacy_request',
            'Обращение о персональных данных',
            "Новое обращение №{$request->id}.",
            '/admin/privacy-requests',
        );

        try {
            Notification::send($this->handlers(), new PrivacyRequestNotification($request->id));
        } catch (\Throwable $e) {
            report($e);
        }

        $email = trim((string) config('legal.requests_email'));
        if ($email !== '') {
            try {
                $kind = PrivacyRequest::KINDS[$request->kind] ?? $request->kind;
                $body = "Обращение №{$request->id}\n"
                    ."Вид: {$kind}\n"
                    ."Имя: {$request->name}\n"
                    ."Контакт: {$request->contact}\n\n"
                    .$request->message;
                Mail::raw($body, fn ($message) => $message->to($email)->subject("Обращение о персональных данных №{$request->id}"));
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $request;
    }

    /** @return Collection<int, User> те же сотрудники, что получают уведомление на сайте */
    private function handlers(): Collection
    {
        return User::query()
            ->whereNotIn('role', ['user', 'clinic_owner'])
            ->where('status', 'active')
            ->with('roleModel')
            ->get()
            ->filter(fn (User $user) => $user->hasPermission('admin.users'));
    }
}
