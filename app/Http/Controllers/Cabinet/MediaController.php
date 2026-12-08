<?php

namespace App\Http\Controllers\Cabinet;

use App\Models\Clinic;
use App\Models\ClinicDocument;
use App\Models\ClinicPhoto;
use App\Models\ParsedOrganization;
use App\Services\Audit;
use App\Services\ContentRevisionService;
use App\Services\Parser\ParserOrganizationMapper;
use App\Services\ProfileMetrics;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Фотографии (публичный диск) и документы (приватный диск, только метаданные наружу). */
class MediaController extends CabinetController
{
    public const PHOTO_KINDS = ['exterior' => 'Фасад', 'interior' => 'Интерьер', 'office' => 'Кабинет', 'equipment' => 'Оборудование', 'team' => 'Команда'];

    public const DOC_TYPES = ['license' => 'Лицензия', 'certificate' => 'Сертификат', 'other' => 'Другое'];

    public function photos(Request $request, ParserOrganizationMapper $mapper): Response
    {
        $branch = $this->branch($request);

        return $this->render($request, 'Cabinet/Photos', 'Фотографии', [
            'photos' => ClinicPhoto::where('clinic_id', $branch->id)
                ->where('source', '!=', 'yandex')
                ->orderBy('sort')->orderBy('id')->get()->map(fn (ClinicPhoto $p) => [
                    'id' => $p->id, 'kind' => $p->kind, 'caption' => $p->caption, 'status' => $p->status,
                    'url' => $p->url(), 'art_seed' => $p->art_seed, 'source' => $p->source ?? 'upload',
                ]),
            'yandex_photos' => $this->yandexPhotoChoices($branch, $mapper),
            'kinds' => self::PHOTO_KINDS,
        ]);
    }

    public function addYandexPhoto(Request $request, ParserOrganizationMapper $mapper): RedirectResponse
    {
        $branch = $this->branch($request);
        $data = $request->validate(['key' => 'required|string|max:128']);

        abort_if(ClinicPhoto::where('clinic_id', $branch->id)->count() >= 30, 422, 'Достигнут лимит в 30 фотографий.');

        $choices = collect($this->yandexPhotoChoices($branch, $mapper))->keyBy('key');
        $choice = $choices->get($data['key']);
        if ($choice === null) {
            throw ValidationException::withMessages(['key' => 'Фото недоступно для добавления.']);
        }

        if (str_starts_with($data['key'], 'photo:')) {
            $photoId = (int) substr($data['key'], 6);
            $photo = ClinicPhoto::query()->where('clinic_id', $branch->id)->whereKey($photoId)->firstOrFail();
            abort_unless($photo->source === 'yandex', 422);
            $photo->update(['source' => 'upload', 'status' => 'pending']);
            app(ProfileMetrics::class)->recalcClinic($branch);
            Audit::log('photo.yandex_added', $branch, ['photo_id' => $photo->id]);

            return back()->with('success', 'Фото добавлено и отправлено на модерацию.');
        }

        $url = (string) ($choice['url'] ?? '');
        abort_unless($this->isAllowedYandexUrl($url), 422);

        $path = $this->downloadYandexPhoto($branch->id, $url);
        abort_if($path === null, 422, 'Не удалось загрузить фото.');

        ClinicPhoto::create([
            'clinic_id' => $branch->id,
            'kind' => $choice['kind'] ?? 'interior',
            'path' => $path,
            'source' => 'upload',
            'source_url' => $url,
            'status' => 'pending',
            'sort' => 100,
        ]);
        app(ProfileMetrics::class)->recalcClinic($branch);
        Audit::log('photo.yandex_added', $branch, ['source_url' => $url]);

        return back()->with('success', 'Фото добавлено и отправлено на модерацию.');
    }

    public function storePhoto(Request $request): RedirectResponse
    {
        $branch = $this->branch($request);
        $data = $request->validate([
            'photo' => 'required|image|mimes:jpg,jpeg,png,webp|max:5120|dimensions:min_width=600,min_height=400',
            'kind' => 'required|in:'.implode(',', array_keys(self::PHOTO_KINDS)),
            'caption' => 'nullable|string|max:120',
        ], [
            'photo.required' => 'Выберите файл.', 'photo.image' => 'Файл должен быть изображением.',
            'photo.mimes' => 'Допустимые форматы: JPG, PNG, WebP.', 'photo.max' => 'Размер файла — не более 5 МБ.',
            'photo.dimensions' => 'Минимальный размер изображения — 600×400 px.',
        ]);

        abort_if(ClinicPhoto::where('clinic_id', $branch->id)->count() >= 30, 422, 'Достигнут лимит в 30 фотографий.');

        $path = $request->file('photo')->store("clinic-photos/{$branch->id}", 'public');
        ClinicPhoto::create([
            'clinic_id' => $branch->id, 'kind' => $data['kind'], 'caption' => $data['caption'] ?? null,
            'path' => $path, 'status' => 'pending', 'sort' => 100,
        ]);
        Audit::log('photo.uploaded', $branch);

        return back()->with('success', 'Фото загружено и отправлено на модерацию.');
    }

    public function updatePhoto(Request $request, ClinicPhoto $photo): RedirectResponse
    {
        $this->ownedBy($request, $photo);
        $data = $request->validate([
            'kind' => 'required|in:'.implode(',', array_keys(self::PHOTO_KINDS)),
            'caption' => 'nullable|string|max:120',
            'photo' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:5120|dimensions:min_width=600,min_height=400',
        ], [
            'photo.image' => 'Файл должен быть изображением.',
            'photo.mimes' => 'Допустимые форматы: JPG, PNG, WebP.',
            'photo.max' => 'Размер файла — не более 5 МБ.',
            'photo.dimensions' => 'Минимальный размер изображения — 600×400 px.',
        ]);

        $updates = [
            'kind' => $data['kind'],
            'caption' => $data['caption'] ?? null,
        ];

        // Одобренное фото остаётся в галерее, пока модератор не проверит новую подпись или новый файл.
        $revisions = app(ContentRevisionService::class);
        if ($revisions->requiresModeration($photo)) {
            if ($request->hasFile('photo')) {
                $updates['path'] = $request->file('photo')->store("clinic-photos/{$photo->clinic_id}", 'public');
            }
            $revision = $revisions->propose($photo, 'photo', $updates, $request->user());
            Audit::log('photo.update_proposed', $photo->clinic);

            return back()->with('success', $revision ? 'Изменения фото отправлены на модерацию. До проверки в галерее прежнее фото.' : 'Изменений нет.');
        }

        if ($request->hasFile('photo')) {
            $photo->deleteStoredFile();
            $updates['path'] = $request->file('photo')->store("clinic-photos/{$photo->clinic_id}", 'public');
            $updates['disk'] = null;
            $updates['status'] = 'pending';
        }

        $photo->update($updates);
        Audit::log('photo.updated', $photo->clinic);

        return back()->with('success', $request->hasFile('photo') ? 'Фото обновлено и отправлено на модерацию.' : 'Изменения сохранены.');
    }

    public function destroyPhoto(Request $request, ClinicPhoto $photo): RedirectResponse
    {
        $this->ownedBy($request, $photo);
        $photo->deleteStoredFile();
        $photo->delete();
        app(ProfileMetrics::class)->recalcClinic($this->branch($request));

        return back()->with('success', 'Фото удалено.');
    }

    /**
     * @return list<array{key: string, url: string, kind: string}>
     */
    private function yandexPhotoChoices(Clinic $branch, ParserOrganizationMapper $mapper): array
    {
        $usedUrls = ClinicPhoto::query()
            ->where('clinic_id', $branch->id)
            ->whereNotNull('source_url')
            ->pluck('source_url')
            ->all();

        $choices = [];
        foreach (ClinicPhoto::query()->where('clinic_id', $branch->id)->where('source', 'yandex')->orderBy('sort')->orderBy('id')->get() as $photo) {
            $choices[] = [
                'key' => 'photo:'.$photo->id,
                'url' => (string) $photo->url(),
                'kind' => $photo->kind,
            ];
        }

        // Уже скачанные раньше фото Яндекса — те же кадры, что и в карточке парсера: второй раз их не предлагаем.
        if ($choices !== []) {
            return array_slice($choices, 0, 20);
        }

        $parsed = ParsedOrganization::query()->where('clinic_id', $branch->id)->first();
        $raw = $parsed?->raw ?? [];
        $mapped = $mapper->map(is_array($raw) ? $raw : []);
        $candidates = $mapped['photos'] !== []
            ? $mapped['photos']
            : ParserOrganizationMapper::flatPhotoUrls(is_array($raw) ? $raw : []);

        foreach ($candidates as $item) {
            $url = $item['url'] ?? '';
            if (! is_string($url) || $url === '' || ! str_starts_with($url, 'https://')) {
                continue;
            }
            if (in_array($url, $usedUrls, true)) {
                continue;
            }
            $choices[] = [
                'key' => 'url:'.sha1($url),
                'url' => $url,
                'kind' => $item['kind'] ?? 'interior',
            ];
        }

        return array_slice($choices, 0, 20);
    }

    private function isAllowedYandexUrl(string $url): bool
    {
        if (! str_starts_with($url, 'https://')) {
            return false;
        }
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        return str_ends_with($host, '.yandex.net') || str_ends_with($host, '.yandex.ru');
    }

    private function downloadYandexPhoto(int $clinicId, string $url): ?string
    {
        if (! $this->isAllowedYandexUrl($url)) {
            return null;
        }

        try {
            $response = Http::timeout(20)
                ->withHeaders(['Accept' => 'image/*', 'User-Agent' => 'MirKlinikCabinet/1.0'])
                ->get($url);
        } catch (\Throwable) {
            return null;
        }

        if (! $response->successful()) {
            return null;
        }

        $body = $response->body();
        if ($body === '' || strlen($body) > 8 * 1024 * 1024) {
            return null;
        }

        if (@getimagesizefromstring($body) === false) {
            return null;
        }

        $name = 'yandex-'.Str::lower(Str::random(12)).'.jpg';
        $path = "clinic-photos/{$clinicId}/{$name}";
        Storage::disk('public')->put($path, $body);

        return $path;
    }

    // --- документы ------------------------------------------------------

    public function documents(Request $request): Response
    {
        $branch = $this->branch($request);

        return $this->render($request, 'Cabinet/Documents', 'Документы', [
            'documents' => ClinicDocument::where('clinic_id', $branch->id)->latest()->get()->map(fn (ClinicDocument $d) => [
                'id' => $d->id, 'type' => $d->type, 'title' => $d->title, 'number' => $d->number,
                'issued_at' => $d->issued_at?->toDateString(), 'expires_at' => $d->expires_at?->toDateString(),
                'status' => $d->status, 'reviewer_note' => $d->reviewer_note, 'has_file' => (bool) $d->path,
            ]),
            'types' => self::DOC_TYPES,
        ]);
    }

    public function storeDocument(Request $request): RedirectResponse
    {
        $branch = $this->branch($request);
        $data = $request->validate([
            'type' => 'required|in:'.implode(',', array_keys(self::DOC_TYPES)),
            'title' => 'required|string|max:160',
            'number' => 'nullable|string|max:80',
            'issued_at' => 'nullable|date|before_or_equal:today',
            'expires_at' => 'nullable|date|after:issued_at',
            'file' => 'required|file|mimes:pdf,jpg,jpeg,png|max:8192',
        ], [
            'title.required' => 'Укажите название документа.', 'file.required' => 'Приложите скан или фото документа.',
            'file.mimes' => 'Допустимые форматы: PDF, JPG, PNG.', 'file.max' => 'Размер файла — не более 8 МБ.',
        ]);

        $path = $request->file('file')->store("clinic-docs/{$branch->id}", 'local');
        unset($data['file']);
        ClinicDocument::create($data + ['clinic_id' => $branch->id, 'path' => $path, 'status' => 'pending']);
        Audit::log('document.uploaded', $branch, ['type' => $data['type']]);

        return back()->with('success', 'Документ загружен и отправлен на проверку. В каталоге публикуются только номер и статус проверки.');
    }

    public function destroyDocument(Request $request, ClinicDocument $document): RedirectResponse
    {
        $this->ownedBy($request, $document);
        if ($document->path) {
            Storage::disk('local')->delete($document->path);
        }
        $document->delete();
        app(ProfileMetrics::class)->recalcClinic($this->branch($request));

        return back()->with('success', 'Документ удалён.');
    }

    public function downloadDocument(Request $request, ClinicDocument $document): StreamedResponse
    {
        $this->ownedBy($request, $document);
        abort_unless($document->path && Storage::disk('local')->exists($document->path), 404);

        return Storage::disk('local')->download($document->path);
    }
}
