<?php

namespace App\Http\Resources;

use App\Services\ClinicCardBonusService;
use App\Support\ClinicCardPromos;
use App\Support\ClinicPublicData;
use App\Support\ClinicPublicPhotos;
use App\Support\Schedule;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

/** Карточка клиники для списков, избранного, сравнения и API. */
class ClinicResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $c = $this->resource;
        $restricted = ClinicPublicData::restricted($c);
        $services = $c->relationLoaded('clinicServices') ? $c->clinicServices : collect();
        $priced = $services->filter(fn ($s) => $s->relationLoaded('service') && $s->service && $s->price_from > 0);
        $popular = $priced->filter(fn ($s) => $s->service->is_popular);
        $popularIds = $popular->pluck('service_id');
        $top = $popular->concat($priced->reject(fn ($s) => $popularIds->contains($s->service_id)))->unique('service_id')->take(8);

        $bonusService = app(ClinicCardBonusService::class);

        return [
            'id' => $c->id,
            'slug' => $c->slug,
            'name' => $c->name,
            'tagline' => $restricted ? null : $c->tagline,
            'address' => $c->address,
            'district' => $c->district?->name,
            'metro' => $c->metro,
            'lat' => $c->lat,
            'lng' => $c->lng,
            'city' => $c->relationLoaded('city') && $c->city ? ['slug' => $c->city->slug, 'name' => $c->city->name, 'name_in' => $c->city->name_in] : null,
            'phone' => $restricted ? null : $c->phone,
            'rating' => (float) $c->rating,
            'reviews_count' => (int) $c->reviews_count,
            'doctors_count' => $restricted ? 0 : (int) $c->doctors_count,
            'min_price' => $c->min_price,
            'is_verified' => (bool) $c->is_verified,
            'is_promoted' => (bool) ($c->is_promoted ?? false),
            'is_24_7' => (bool) $c->is_24_7,
            'accepts_children' => (bool) $c->accepts_children,
            'children_age_from' => $c->children_age_from,
            'same_day' => $bonusService->hasSameDayFeature($c),
            'same_day_offer' => $restricted ? null : $bonusService->sameDayOfferDetail($c),
            'has_installment' => (bool) $c->has_installment,
            'installment_months' => $c->installment_months,
            'accepts_dms' => (bool) $c->accepts_dms,
            'accepts_oms' => (bool) $c->accepts_oms,
            'has_partial_payment' => (bool) $c->has_partial_payment,
            'has_sedation' => (bool) $c->has_sedation,
            'has_anesthesia' => (bool) $c->has_anesthesia,
            'has_microscope' => (bool) $c->has_microscope,
            'has_ct' => (bool) $c->has_ct,
            'art_seed' => $c->art_seed,
            'achievements' => $restricted ? [] : array_slice($c->achievements ?? [], 0, 2),
            'license' => [
                'number' => $restricted ? null : $c->license_number,
                'confirmed' => $c->relationLoaded('documents')
                    ? $c->documents->where('type', 'license')->where('status', 'approved')->isNotEmpty()
                    : (bool) $c->is_verified,
            ],
            'payment_methods' => $c->payment_methods ?? [],
            'today' => Schedule::today($c->schedule, (bool) $c->is_24_7),
            'specialties' => $c->relationLoaded('specialties') ? $c->specialties->take(4)->map(fn ($s) => ['name' => $s->name, 'slug' => $s->slug])->values() : [],
            'top_services' => $top->map(fn ($s) => ['name' => $s->service->name, 'slug' => $s->service->slug, 'price_from' => $s->price_from])->values(),
            'services_count' => $priced->count(),
            'doctors_preview' => $restricted || ! $c->relationLoaded('doctors') ? [] : $c->doctors->take(3)->map(fn ($d) => [
                'slug' => $d->slug, 'name' => $d->name, 'position' => $d->position, 'art_seed' => $d->art_seed, 'rating' => (float) $d->rating,
                'photo_url' => $d->photo_path ? Storage::disk('public')->url($d->photo_path) : null,
            ])->values(),
            'photos' => $c->relationLoaded('photos')
                ? ClinicPublicPhotos::visible($c->photos, $c)->take(8)->map(fn ($p) => ClinicPublicPhotos::toArray($p))->values()
                : [],
            'promo_offers' => $restricted ? [] : ClinicCardPromos::forClinic($c),
            'card_premium' => $restricted ? false : ClinicCardPromos::isPremium($c),
            'public_data_restricted' => $restricted,
        ];
    }
}
