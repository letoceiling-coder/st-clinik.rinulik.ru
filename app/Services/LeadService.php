<?php

namespace App\Services;

use App\Models\Clinic;
use App\Models\Lead;
use App\Models\User;
use App\Models\UserNotification;
use App\Rules\RussianPhone;
use App\Services\Organization\ClinicStaffNotifier;
use App\Support\ClinicNotificationEvents;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Заявка на запись. Принимаем минимум: имя, телефон, пожелания по времени.
 * Диагнозы и мед. документы не принимаются (SensitiveTextGuard).
 */
class LeadService
{
    public function __construct(
        private readonly SensitiveTextGuard $guard,
        private readonly ConsentRecorder $consents,
    ) {}

    /** @param array<string,mixed> $input */
    public function validate(array $input): array
    {
        $validator = Validator::make($input, [
            'clinic' => ['required', 'string', Rule::exists('clinics', 'slug')->where('status', 'published')],
            'doctor_id' => ['nullable', 'integer', 'exists:doctors,id'],
            'service_id' => ['nullable', 'integer', 'exists:services,id'],
            'concern_id' => ['nullable', 'integer', 'exists:concerns,id'],
            'name' => ['required', 'string', 'min:2', 'max:60', "regex:/^[\p{L}\s'\-\.]+$/u"],
            'phone' => ['required', 'string', 'max:32', new RussianPhone],
            'preferred_date' => ['nullable', 'date', 'after_or_equal:today', 'before:+60 days'],
            'preferred_time' => ['nullable', Rule::in(['утро', 'день', 'вечер'])],
            'comment' => ['nullable', 'string', 'max:300'],
            'is_child' => ['boolean'],
            'consent' => ['accepted'],
            'website' => ['prohibited'],
        ], [
            'clinic.required' => 'Выберите клинику.',
            'name.required' => 'Укажите имя.',
            'name.regex' => 'Имя может содержать только буквы.',
            'phone.required' => 'Укажите телефон.',
            'phone.regex' => 'Введите телефон в формате +7 (900) 000-00-00.',
            'preferred_date.after_or_equal' => 'Дата не может быть в прошлом.',
            'preferred_date.before' => 'Запись доступна не далее чем на 60 дней вперёд.',
            'consent.accepted' => 'Необходимо согласие на обработку персональных данных.',
            'comment.max' => 'Комментарий — не более 300 символов.',
        ]);

        $validator->after(function ($v) use ($input) {
            foreach (['comment', 'name'] as $field) {
                if (! empty($input[$field]) && ($message = $this->guard->blockingMessage((string) $input[$field]))) {
                    $v->errors()->add($field, $message);
                }
            }
        });

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        return $validator->validated();
    }

    /** @param array<string,mixed> $data validated */
    public function create(
        array $data,
        ?User $user,
        string $source = 'clinic_page',
        ?int $assistantConversationId = null,
        bool $assistantBroadcast = false,
    ): Lead {
        $clinic = Clinic::where('slug', $data['clinic'])->firstOrFail();

        $lead = Lead::create([
            'user_id' => $user?->id,
            'clinic_id' => $clinic->id,
            'doctor_id' => $this->doctorBelongs($data['doctor_id'] ?? null, $clinic) ? $data['doctor_id'] : null,
            'service_id' => $data['service_id'] ?? null,
            'concern_id' => $data['concern_id'] ?? null,
            'name' => trim($data['name']),
            'phone' => preg_replace('/\s+/', ' ', trim($data['phone'])),
            'preferred_date' => $data['preferred_date'] ?? null,
            'preferred_time' => $data['preferred_time'] ?? null,
            'comment' => $data['comment'] ?? null,
            'is_child' => (bool) ($data['is_child'] ?? false),
            'source' => $source,
            'assistant_broadcast' => $assistantBroadcast,
            'assistant_conversation_id' => $assistantConversationId,
            'status' => 'new',
            'consent_at' => now(),
            'consent_version' => config('legal.consent_version'),
            'ip_hash' => hash('sha256', (request()->ip() ?? '').config('app.key')),
        ]);

        $this->consents->record('lead', $lead, $user, $source);

        // У клиники нет владельца — заявку некому принять в кабинете: её получают операторы платформы.
        if (! $assistantBroadcast && $clinic->organization?->owner_id === null) {
            app(PlatformStaffNotifier::class)->notify(
                'admin.appointments',
                'lead_unclaimed',
                'Заявка в клинику без владельца',
                "Новая заявка в «{$clinic->name}». У клиники нет кабинета — свяжитесь с клиникой и пациентом.",
                '/admin/leads/unclaimed',
            );
        } elseif (! $assistantBroadcast && $clinic->organization !== null) {
            // Всем сотрудникам с доступом к заявкам — в кабинет и в их каналы (MAX, push, почта): чем быстрее звонок, тем больше записей.
            app(ClinicStaffNotifier::class)->notify(
                $clinic->organization,
                ClinicNotificationEvents::LEAD_NEW,
                'lead_new',
                'Новая заявка',
                "Заявка в «{$clinic->name}» от {$lead->name}, {$lead->phone}. Перезвоните как можно скорее.",
                '/clinic-cabinet/leads',
            );
        }
        if ($user) {
            UserNotification::create([
                'user_id' => $user->id, 'type' => 'lead_status', 'title' => 'Заявка отправлена',
                'body' => "Клиника «{$clinic->name}» свяжется с вами для подтверждения записи.", 'url' => '/account/leads',
            ]);
        }

        return $lead;
    }

    private function doctorBelongs(mixed $doctorId, Clinic $clinic): bool
    {
        return $doctorId && $clinic->doctors()->whereKey($doctorId)->exists();
    }
}
