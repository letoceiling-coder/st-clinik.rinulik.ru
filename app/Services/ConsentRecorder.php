<?php

namespace App\Services;

use App\Models\CmsPage;
use App\Models\ConsentRecord;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

class ConsentRecorder
{
    public function record(
        string $purpose,
        ?Model $subject,
        ?User $user = null,
        string $form = 'web',
        string $documentSlug = 'consent',
        ?Request $request = null,
    ): ConsentRecord {
        $request ??= request();
        $version = (string) config('legal.consent_version');

        return ConsentRecord::query()->create([
            'subject_type' => $subject?->getMorphClass(),
            'subject_id' => $subject?->getKey(),
            'user_id' => $user?->id,
            'purpose' => $purpose,
            'document_slug' => $documentSlug,
            'document_version' => $version,
            'document_hash' => $this->documentHash($documentSlug),
            'form' => $form,
            'ip_hash' => $this->ipHash($request),
            'user_agent' => $request?->userAgent() ? mb_substr((string) $request->userAgent(), 0, 255) : null,
            'granted_at' => now(),
        ]);
    }

    public function hasActive(string $purpose, Model $subject): bool
    {
        return ConsentRecord::query()
            ->where('subject_type', $subject->getMorphClass())
            ->where('subject_id', $subject->getKey())
            ->where('purpose', $purpose)
            ->whereNull('revoked_at')
            ->exists();
    }

    public function revoke(string $purpose, Model $subject): void
    {
        ConsentRecord::query()
            ->where('subject_type', $subject->getMorphClass())
            ->where('subject_id', $subject->getKey())
            ->where('purpose', $purpose)
            ->whereNull('revoked_at')
            ->update(['revoked_at' => now()]);
    }

    private function documentHash(string $slug): ?string
    {
        $body = CmsPage::query()->where('slug', $slug)->value('body');

        return is_string($body) && $body !== '' ? hash('sha256', $body) : null;
    }

    private function ipHash(?Request $request): ?string
    {
        if ($request === null) {
            return null;
        }

        return hash('sha256', ((string) $request->ip()).config('app.key'));
    }
}
