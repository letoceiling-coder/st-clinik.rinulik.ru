<?php

namespace App\Services\Parser;

use App\Models\City;
use App\Models\Clinic;
use App\Models\OrganizationContact;
use App\Models\OutreachSuppression;
use App\Models\ParsedOrganization;
use App\Models\ParserTask;
use App\Models\Region;
use App\Rules\RussianPhone;
use App\Services\Offers\ContactValidator;
use App\Support\Text;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Записывает карточки парсера в промежуточную таблицу. Клиники на сайте не создаёт и не меняет.
 */
class ParsedOrganizationStore
{
    private const CONTACT_SOCIALS = ['telegram', 'whatsapp', 'vk', 'max'];

    private const NEARBY_METERS = 50;

    /** @var array<string, int>|null */
    private ?array $cityIds = null;

    public function __construct(
        private readonly ParsedOrganizationNormalizer $normalizer,
        private readonly ContactValidator $contactValidator,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $items
     * @return array{found: int, created: int, updated: int, skipped: int}
     */
    public function upsert(array $items, ?ParserTask $task = null, ?string $fallbackCity = null, bool $onlyExisting = false): array
    {
        $stats = ['found' => 0, 'created' => 0, 'updated' => 0, 'skipped' => 0];
        $touched = [];

        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            $data = $this->normalizer->normalize($item, $fallbackCity);
            if ($data['external_id'] === '' || ! $this->isDental($data['categories'])) {
                $stats['skipped']++;

                continue;
            }
            if (OutreachSuppression::blocks('yandex_id', $data['external_id'])) {
                $stats['skipped']++;

                continue;
            }
            $phones = is_array($data['phones'] ?? null) ? $data['phones'] : [];
            foreach ($phones as $phone) {
                if (is_string($phone) && RussianPhone::isValid($phone) && OutreachSuppression::blocks('phone', RussianPhone::normalize($phone))) {
                    $stats['skipped']++;

                    continue 2;
                }
            }
            $stats['found']++;

            $existing = ParsedOrganization::query()->where('external_id', $data['external_id'])->first();
            if ($existing === null && $onlyExisting) {
                $stats['skipped']++;

                continue;
            }

            $record = DB::transaction(fn () => $existing
                ? $this->updateExisting($existing, $data, $item, $task)
                : $this->create($data, $item, $task));

            $stats[$existing ? 'updated' : 'created']++;
            $touched[] = $record->id;
        }

        if ($touched !== []) {
            $this->detectDuplicates(ParsedOrganization::query()->whereIn('id', $touched)->get());
            $this->assignGroups();
        }

        return $stats;
    }

    /**
     * Заново разбирает адрес и город из сохранённой карточки (после исправлений разбора).
     * Дату синхронизации не трогает: данные Яндекса не обновлялись. Возвращает true, если что-то изменилось.
     */
    public function renormalize(ParsedOrganization $record): bool
    {
        $data = $this->normalizer->normalize($record->raw ?? []);
        if ($data['external_id'] === '') {
            return false;
        }
        $columns = $this->columns($data);

        $record->fill([
            'address' => $columns['address'],
            'address_details' => $columns['address_details'] ?? $record->address_details,
            'city_id' => $record->city_id ?? $columns['city_id'],
        ]);
        if (! $record->isDirty()) {
            return false;
        }
        $record->save();

        return true;
    }

    /**
     * Ищет совпадения с клиниками на сайте: id Яндекса, телефон, домен сайта, координаты + похожее название.
     *
     * @param  Collection<int, ParsedOrganization>  $records
     */
    public function detectDuplicates(Collection $records): void
    {
        $clinicsByCity = [];

        foreach ($records as $record) {
            if (in_array($record->status, ParsedOrganization::LOCKED_STATUSES, true)) {
                continue;
            }

            $key = $record->city_id ?? 0;
            $clinicsByCity[$key] ??= Clinic::query()
                ->when($record->city_id, fn ($q) => $q->where('city_id', $record->city_id))
                ->get(['id', 'name', 'phone', 'website', 'lat', 'lng', 'yandex_org_id']);

            [$clinicId, $reason] = $this->findMatch($record, $clinicsByCity[$key]);
            if ($clinicId === null && $record->city_id !== null) {
                $byYandex = Clinic::query()->where('yandex_org_id', $record->external_id)->value('id');
                [$clinicId, $reason] = $byYandex ? [$byYandex, 'Совпадает id Яндекса'] : [null, null];
            }

            $record->forceFill(['match_clinic_id' => $clinicId, 'match_reason' => $reason])->save();
        }
    }

    /**
     * Для сайта нужны только стоматологии: зуботехнические лаборатории, косметология и т.п. отсекаются.
     * Карточки без рубрик (быстрый сбор из выдачи) принимаются — поиск уже шёл по стоматологиям.
     *
     * @param  list<string>  $categories
     */
    public function isDental(array $categories): bool
    {
        if ($categories === []) {
            return true;
        }

        foreach ($categories as $category) {
            $norm = Text::normalize($category);
            if (str_contains($norm, 'стоматолог') && ! str_contains($norm, 'материал') && ! str_contains($norm, 'оборудован')) {
                return true;
            }
        }

        return false;
    }

    /** Объединяет карточки с общим доменом сайта или телефоном в «сеть». */
    public function assignGroups(): void
    {
        $rows = ParsedOrganization::query()->get(['id', 'website', 'phones', 'group_key']);
        $members = [];
        foreach ($rows as $row) {
            foreach ($this->groupCandidates($row) as $key) {
                $members[$key][] = $row->id;
            }
        }

        foreach ($rows as $row) {
            $group = null;
            foreach ($this->groupCandidates($row) as $key) {
                if (count($members[$key] ?? []) > 1) {
                    $group = $key;
                    break;
                }
            }
            if ($row->group_key !== $group) {
                ParsedOrganization::query()->whereKey($row->id)->update(['group_key' => $group]);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $item
     */
    private function create(array $data, array $item, ?ParserTask $task): ParsedOrganization
    {
        $record = ParsedOrganization::create([
            ...$this->columns($data),
            'raw' => $item,
            'status' => 'new',
            'parser_task_id' => $task?->id,
            'last_synced_at' => now(),
        ]);
        $this->syncContacts($record);

        return $record;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $item
     */
    private function updateExisting(ParsedOrganization $record, array $data, array $item, ?ParserTask $task): ParsedOrganization
    {
        $raw = $record->raw ?? [];
        $hasNewCard = ParsedOrganizationNormalizer::card($item) !== [];
        $raw = $hasNewCard || ! is_array($raw['card'] ?? null) ? $item : [...$item, 'card' => $raw['card']];

        $columns = array_filter($this->columns($data), fn ($value) => $value !== null && $value !== [] && $value !== '');
        if ($record->has_full_card && ! $data['has_full_card']) {
            unset($columns['has_full_card'], $columns['hours'], $columns['address_details']);
        }
        if ($record->city_id !== null) {
            unset($columns['city_id']); // город мог привязать администратор вручную
        }

        $record->fill([
            ...$columns,
            'raw' => $raw,
            'parser_task_id' => $record->parser_task_id ?? $task?->id,
            'last_synced_at' => now(),
        ])->save();
        $this->syncContacts($record);

        return $record;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function columns(array $data): array
    {
        $directCityId = $this->cityId($data['city_name'], $data['region']);
        $cityId = $directCityId ?? $this->cityIdByRegion($data['region']);
        // Посёлок не из справочника: его название остаётся в адресе, иначе «ул. Горького, 103» потеряет «село Витязево».
        $address = $directCityId === null
            ? $this->addressWithSettlement($data['address'], $data['city_name'], null)
            : $data['address'];

        return [
            'external_id' => $data['external_id'],
            'parser_id' => $data['parser_id'],
            'name' => mb_substr($data['name'], 0, 255),
            'city_name' => $data['city_name'],
            'region' => $data['region'],
            'city_id' => $cityId,
            'address' => $address !== null ? mb_substr($address, 0, 500) : null,
            'address_details' => $data['address_details'] !== null ? mb_substr($data['address_details'], 0, 255) : null,
            'lat' => $data['lat'],
            'lng' => $data['lng'],
            'phones' => $data['phones'],
            'website' => $data['website'] !== null ? mb_substr($data['website'], 0, 500) : null,
            'socials' => $data['socials'],
            'categories' => $data['categories'],
            'hours' => $data['hours'] !== null ? mb_substr($data['hours'], 0, 255) : null,
            'rating' => $data['rating'],
            'reviews_count' => $data['reviews_count'],
            'has_full_card' => $data['has_full_card'],
            'source_updated_at' => $data['source_updated_at'] !== null ? now()->parse($data['source_updated_at']) : null,
        ];
    }

    private function syncContacts(ParsedOrganization $record): void
    {
        $contacts = collect($record->phones ?? [])->map(fn (string $phone) => ['type' => 'phone', 'value' => $phone]);
        if ($record->website) {
            $contacts->push(['type' => 'website', 'value' => $record->website]);
        }
        foreach ($record->socials ?? [] as $social) {
            if (in_array($social['type'] ?? '', self::CONTACT_SOCIALS, true)) {
                $contacts->push(['type' => $social['type'], 'value' => $social['url']]);
            }
        }

        foreach ($contacts as $contact) {
            $type = (string) $contact['type'];
            $value = mb_substr((string) $contact['value'], 0, 255);
            if (in_array($type, ['telegram', 'vk', 'max', 'email'], true)) {
                $syntax = $this->contactValidator->syntax($type, $value);
                if ($syntax['status'] === 'service') {
                    continue;
                }
                $attrs = ['source' => 'yandex', 'clinic_id' => $record->clinic_id];
                if (in_array($syntax['status'], ['bot', 'invalid'], true)) {
                    $attrs['check_status'] = $syntax['status'];
                    $attrs['check_note'] = $syntax['note'];
                    $attrs['checked_at'] = now();
                }
                OrganizationContact::query()->firstOrCreate(
                    ['parsed_organization_id' => $record->id, 'type' => $type, 'value' => $value],
                    $attrs,
                );

                continue;
            }
            OrganizationContact::query()->firstOrCreate(
                ['parsed_organization_id' => $record->id, 'type' => $type, 'value' => $value],
                ['source' => 'yandex', 'clinic_id' => $record->clinic_id],
            );
        }
    }

    /**
     * @param  Collection<int, Clinic>  $clinics
     * @return array{0: int|null, 1: string|null}
     */
    private function findMatch(ParsedOrganization $record, Collection $clinics): array
    {
        $phones = collect($record->phones ?? [])->map(fn (string $p) => $this->digits($p))->filter()->all();
        $domain = $this->normalizer->host($record->website);
        $nameKey = $this->normalizer->nameKey($record->name);

        $byYandex = $clinics->firstWhere('yandex_org_id', $record->external_id);
        if ($byYandex) {
            return [$byYandex->id, 'Совпадает id Яндекса'];
        }

        foreach ($clinics as $clinic) {
            if ($phones !== [] && in_array($this->digits((string) $clinic->phone), $phones, true)) {
                return [$clinic->id, 'Совпадает телефон'];
            }
            if ($domain !== null && $domain === $this->normalizer->host($clinic->website)) {
                return [$clinic->id, 'Совпадает сайт'];
            }
            if ($record->lat !== null && $clinic->lat !== null
                && $this->distance($record->lat, $record->lng, (float) $clinic->lat, (float) $clinic->lng) <= self::NEARBY_METERS
                && $this->similarNames($nameKey, $this->normalizer->nameKey($clinic->name))) {
                return [$clinic->id, 'Рядом (до 50 м) и похожее название'];
            }
        }

        return [null, null];
    }

    /** @return list<string> */
    private function groupCandidates(ParsedOrganization $row): array
    {
        $keys = [];
        $domain = $this->normalizer->host($row->website);
        if ($domain !== null) {
            $keys[] = 'site:'.$domain;
        }
        foreach ($row->phones ?? [] as $phone) {
            $keys[] = 'phone:'.$phone;
        }

        return $keys;
    }

    private function similarNames(string $a, string $b): bool
    {
        if ($a === '' || $b === '') {
            return false;
        }
        if (str_contains($a, $b) || str_contains($b, $a)) {
            return true;
        }
        similar_text($a, $b, $percent);

        return $percent >= 70;
    }

    private function distance(float $lat1, ?float $lng1, float $lat2, float $lng2): float
    {
        if ($lng1 === null) {
            return INF;
        }
        $rad = M_PI / 180;
        $dLat = ($lat2 - $lat1) * $rad;
        $dLng = ($lng2 - $lng1) * $rad;
        $a = sin($dLat / 2) ** 2 + cos($lat1 * $rad) * cos($lat2 * $rad) * sin($dLng / 2) ** 2;

        return 6_371_000 * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }

    private function digits(string $phone): string
    {
        $e164 = $this->normalizer->e164($phone);

        return $e164 !== null ? $e164 : '';
    }

    /**
     * Адрес с названием посёлка в начале — когда карточка относится к городу справочника, но сам посёлок в справочнике отсутствует.
     */
    public function addressWithSettlement(?string $address, ?string $settlement, ?string $cityName): ?string
    {
        $settlement = $settlement !== null ? trim($settlement) : '';
        if ($settlement === '' || ($cityName !== null && Text::normalize($settlement) === Text::normalize($cityName))) {
            return $address;
        }
        if ($address === null || $address === '') {
            return $settlement;
        }
        if (str_starts_with(Text::normalize($address), Text::normalize($settlement))) {
            return $address;
        }

        return "{$settlement}, {$address}";
    }

    private function cityId(?string $name, ?string $region = null): ?int
    {
        $name = $name !== null ? trim($name) : '';
        if ($name === '') {
            return null;
        }

        $known = $this->cityIds()[Text::normalize($name)] ?? null;
        if ($known !== null) {
            return $known;
        }

        if (! $this->canCreateCity($name)) {
            return null;
        }

        return $this->createCity($name, $region);
    }

    private function canCreateCity(string $name): bool
    {
        if (mb_strlen($name) > 40 || preg_match('/область|край|республика|округ|район/iu', $name) === 1) {
            return false;
        }

        return ! $this->isSettlement($name);
    }

    private function isSettlement(string $name): bool
    {
        return preg_match(
            '/^(пос[её]лок городского типа|рабочий пос[её]лок|дачный пос[её]лок|коттеджный пос[её]лок|сельский пос[её]лок|пос[её]лок подсобного хозяйства|пос[её]лок|село|деревня|станица|хутор|аул|слобода|пгт)\b/iu',
            $name,
        ) === 1;
    }

    private function createCity(string $name, ?string $region): int
    {
        $slug = Text::slug($name);
        if ($slug === '') {
            $slug = 'city-'.substr(sha1($name), 0, 8);
        }

        $base = $slug;
        $suffix = 2;
        while (City::query()->where('slug', $slug)->where('name', '!=', $name)->exists()) {
            $slug = $base.'-'.$suffix;
            $suffix++;
        }

        $regionName = $this->subjectRegion($region);
        $regionId = null;
        if ($regionName !== null) {
            $regionId = Region::query()->firstOrCreate(
                ['slug' => Text::slug($regionName)],
                ['name' => $regionName, 'is_active' => true],
            )->id;
        }

        $city = City::query()->firstOrCreate(
            ['slug' => $slug],
            [
                'name' => $name,
                'region' => $regionName,
                'region_id' => $regionId,
                'is_active' => true,
                'sort' => 500,
            ],
        );

        $this->cityIds[Text::normalize($city->name)] = $city->id;

        return $city->id;
    }

    private function subjectRegion(?string $region): ?string
    {
        $region = $region !== null ? trim($region) : '';
        if ($region === '' || preg_match('/область|край|республика|автономн/iu', $region) !== 1) {
            return null;
        }

        return $region;
    }

    /** «муниципальный округ Анапа» → Анапа: сёла и станицы округа относятся к его городу. */
    private function cityIdByRegion(?string $region): ?int
    {
        if ($region === null) {
            return null;
        }
        $name = preg_replace('/^(муниципальный округ|городской округ|муниципальный район|городское поселение|город)\s+/iu', '', trim($region)) ?? $region;

        return $this->cityIds()[Text::normalize($name)] ?? null;
    }

    /** @return array<string, int> */
    private function cityIds(): array
    {
        return $this->cityIds ??= City::query()->get(['id', 'name'])
            ->mapWithKeys(fn (City $city) => [Text::normalize($city->name) => $city->id])
            ->all();
    }
}
