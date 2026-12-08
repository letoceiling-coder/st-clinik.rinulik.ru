<?php

namespace App\Http\Resources;

use App\Models\Clinic;
use App\Models\ClinicPost;
use App\Support\ClinicPublicData;
use App\Support\ClinicPublicPhotos;
use App\Support\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/** Полная карточка клиники (страница клиники). */
class ClinicDetailResource extends ClinicResource
{
    public function toArray(Request $request): array
    {
        $c = $this->resource;
        $restricted = ClinicPublicData::restricted($c);
        $base = parent::toArray($request);

        $prices = $c->clinicServices->groupBy(fn ($cs) => $cs->service->specialty?->name ?? 'Прочее')
            ->map(fn ($items, $group) => [
                'group' => $group,
                'items' => $items->sortBy('price_from')->map(fn ($cs) => [
                    'id' => $cs->service_id,
                    'name' => $cs->service->name,
                    'slug' => $cs->service->slug,
                    'description' => $cs->service->description,
                    'duration_min' => $cs->service->duration_min,
                    'price_from' => $cs->price_from,
                    'price_to' => $cs->price_to,
                    'is_promo' => (bool) $cs->is_promo,
                ])->values(),
            ])->values();

        return array_merge($base, [
            'description' => $restricted ? null : $c->description,
            'email' => $restricted ? null : $c->email,
            'website' => $restricted ? null : $c->website,
            'founded_year' => $restricted ? null : $c->founded_year,
            'lat' => $c->lat,
            'lng' => $c->lng,
            'restrictions' => $restricted ? null : $c->restrictions,
            'achievements' => $restricted ? [] : ($c->achievements ?? []),
            'specialties' => $c->specialties->map(fn ($s) => ['name' => $s->name, 'slug' => $s->slug])->values(),
            'organization' => $this->organizationPayload($c, $restricted),
            'license' => [
                'number' => $restricted ? null : $c->license_number,
                'issuer' => $restricted ? null : $c->license_issuer,
                'date' => $restricted ? null : $c->license_date?->toDateString(),
                'confirmed' => $c->documents->where('type', 'license')->where('status', 'approved')->isNotEmpty(),
            ],
            'documents' => $restricted ? [] : $c->documents->map(fn ($d) => [
                'type' => $d->type, 'title' => $d->title, 'number' => $d->number, 'issued_at' => $d->issued_at?->toDateString(),
            ])->values(),
            'week' => Schedule::week($c->schedule),
            'open_state' => Schedule::openState($c->schedule, (bool) $c->is_24_7),
            'directions_note' => $restricted ? null : $c->directions_note,
            'parking' => $restricted ? null : $c->parking,
            'warranty' => $restricted ? null : $c->warranty,
            'routes' => $this->routes($c),
            'photos' => ClinicPublicPhotos::visible($c->photos, $c)->map(fn ($p) => ClinicPublicPhotos::toArray($p))->values(),
            'doctors' => $restricted ? [] : $c->doctors->map(fn ($d) => DoctorResource::make($d)->resolve($request))->values(),
            'prices' => $prices,
            'payment_methods' => $c->payment_methods ?? [],
            'posts' => $restricted ? [] : $c->posts->map(fn ($post) => [
                'id' => $post->id,
                'type' => $post->type,
                'type_label' => ClinicPost::TYPES[$post->type] ?? $post->type,
                'title' => $post->title,
                'slug' => $post->slug,
                'excerpt' => $post->excerpt,
                'body' => $post->body,
                'starts_at' => $post->starts_at?->toDateString(),
                'ends_at' => $post->ends_at?->toDateString(),
                'is_pinned' => $post->is_pinned,
                'published_at' => $post->created_at?->format('d.m.Y'),
                'image_url' => $post->image_path ? Storage::disk('public')->url($post->image_path) : null,
            ])->values(),
        ]);
    }

    /**
     * @return array{name: string, legal_name: string|null}|null
     */
    private function organizationPayload(Clinic $c, bool $restricted): ?array
    {
        if (! $c->organization) {
            return null;
        }

        if ($restricted) {
            if ($c->organization->name !== $c->name) {
                return null;
            }

            return ['name' => $c->organization->name, 'legal_name' => null];
        }

        return ['name' => $c->organization->name, 'legal_name' => $c->organization->legal_name];
    }

    /**
     * Кнопки маршрута в навигаторах: по координатам, если есть, иначе по адресу.
     *
     * @return array{yandex: string, gis: string}
     */
    private function routes(Clinic $c): array
    {
        $address = trim(($c->city?->name ? $c->city->name.', ' : '').$c->address);
        if ($c->lat !== null && $c->lng !== null) {
            return [
                'yandex' => 'https://yandex.ru/maps/?rtext=~'.$c->lat.','.$c->lng.'&rtt=auto',
                'gis' => 'https://2gis.ru/routeSearch/rsType/car/to/'.$c->lng.','.$c->lat,
            ];
        }

        return [
            'yandex' => 'https://yandex.ru/maps/?text='.rawurlencode($address),
            'gis' => 'https://2gis.ru/search/'.rawurlencode($address),
        ];
    }
}
