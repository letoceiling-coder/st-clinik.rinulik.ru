<?php

namespace App\Http\Controllers;

use App\Http\Resources\ClinicDetailResource;
use App\Http\Resources\ClinicResource;
use App\Http\Resources\ReviewResource;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\ClinicStatEvent;
use App\Models\HistoryEntry;
use App\Models\Organization;
use App\Repositories\Contracts\CatalogRepository;
use App\Repositories\Contracts\ClinicRepository;
use App\Repositories\Contracts\ReviewRepository;
use App\Services\Broadcasts\ClinicFollowerService;
use App\Services\Clinics\ClinicSeo;
use App\Services\Clinics\ClinicStatRecorder;
use App\Services\Clinics\ClinicVisitInfo;
use App\Services\SchemaOrg;
use App\Services\Seo;
use Illuminate\Http\Request;
use Inertia\Response;

class ClinicController extends Controller
{
    public function show(
        Request $request,
        string $slug,
        ClinicRepository $clinics,
        ReviewRepository $reviews,
        CatalogRepository $catalog,
        Seo $seo,
        SchemaOrg $schema,
        ClinicFollowerService $followers,
        ClinicStatRecorder $clinicStats,
    ): Response {
        $clinic = $clinics->findPublishedBySlug($slug);
        if (! $clinic) {
            return $this->staffPreview($request, $slug, $reviews);
        }
        $clinic->increment('views_count');
        if (! $clinicStats->isBot($request->userAgent())) {
            $clinicStats->record($clinic->id, ClinicStatEvent::VIEW);
        }

        if ($user = $request->user()) {
            HistoryEntry::create(['user_id' => $user->id, 'type' => 'view', 'entity_type' => 'clinic', 'entity_id' => $clinic->id]);
        }

        $rating = $request->integer('rating') ?: null;
        $reviewPage = $reviews->forClinic($clinic, 6, $rating, (string) $request->query('sort', 'new'));
        $schemaReviews = $reviews->forClinic($clinic, 5)->getCollection();

        $crumbs = [
            ['Главная', url('/')],
            [$clinic->city->name, route('city.clinics', $clinic->city->slug)],
            [$clinic->name, route('clinics.show', $clinic->slug)],
        ];

        $clinicSeo = app(ClinicSeo::class);
        $seoData = $clinicSeo->applyOverrides(
            $seo->build('clinic', $clinicSeo->vars($clinic), [$schema->clinic($clinic, $schemaReviews), $schema->breadcrumbs($crumbs)], canonical: route('clinics.show', $clinic->slug)),
            $clinic,
        );

        $services = $clinic->clinicServices->pluck('service_id');

        return $this->page('Clinics/Show', [
            'clinic' => ClinicDetailResource::make($clinic)->resolve(),
            'reviews' => $this->paged($reviewPage, ReviewResource::class),
            'review_filters' => array_filter(['rating' => $rating]),
            'distribution' => $reviews->distribution($clinic),
            'similar' => ClinicResource::collection($clinics->similar($clinic, 3))->resolve(),
            'concerns' => $catalog->concerns()->filter(fn ($c) => $c->services->pluck('id')->intersect($services)->isNotEmpty())->take(6)
                ->map(fn ($c) => ['slug' => $c->slug, 'name' => $c->name, 'icon' => $c->icon])->values(),
            'review_options' => [
                'doctors' => $clinic->doctors->map(fn ($d) => ['id' => $d->id, 'name' => $d->name])->values(),
                'services' => $clinic->clinicServices->map(fn ($cs) => ['id' => $cs->service_id, 'name' => $cs->service->name])->values(),
            ],
            'breadcrumbs' => $crumbs,
            'clinic_follow' => [
                'subscribed' => ($user = $request->user()) ? $followers->isFollowing($user, $clinic) : false,
                'can_subscribe' => $request->user() !== null,
            ],
            'visit' => app(ClinicVisitInfo::class)->forClinic($clinic),
            // Ссылка «Оставить отзыв» из письма после приёма: врач, услуга и дата визита уже выбраны.
            'review_prefill' => $this->reviewPrefill($request, $clinic),
            // Карточка без владельца собрана из открытых источников: честно помечаем и предлагаем клинике забрать её.
            'ownership' => [
                'claimed' => ! ($unclaimed = $clinic->organization_id !== null
                    && Organization::query()->whereKey($clinic->organization_id)->whereNull('owner_id')->exists()),
                'claim_url' => $unclaimed ? route('clinics.claim.show', $clinic->slug) : null,
            ],
        ], $seoData);
    }

    /** @return array{doctor_id: int|null, service_id: int|null, visit_date: string}|null */
    private function reviewPrefill(Request $request, Clinic $clinic): ?array
    {
        $appointmentId = $request->integer('review');
        $user = $request->user();
        if ($appointmentId <= 0 || $user === null) {
            return null;
        }

        $appointment = Appointment::query()->whereKey($appointmentId)
            ->where('user_id', $user->id)->where('clinic_id', $clinic->id)->where('status', 'completed')
            ->first(['id', 'doctor_id', 'service_id', 'starts_at']);

        return $appointment ? [
            'doctor_id' => $appointment->doctor_id,
            'service_id' => $appointment->service_id,
            'visit_date' => $appointment->starts_at->toDateString(),
        ] : null;
    }

    /**
     * Неопубликованная клиника: сотрудник с доступом к клиникам видит предпросмотр (без индексации,
     * без записи и отзывов), остальные — 404.
     */
    private function staffPreview(Request $request, string $slug, ReviewRepository $reviews): Response
    {
        abort_unless($request->user()?->hasPermission('admin.clinics'), 404);

        $clinic = Clinic::query()->where('slug', $slug)->with([
            'organization:id,name,legal_name',
            'city', 'district', 'specialties',
            'doctors' => fn ($q) => $q->with('specialties:id,name,slug')->orderByDesc('rating'),
            'photos' => fn ($q) => $q->where('status', '!=', 'rejected')->orderBy('sort'),
            'documents' => fn ($q) => $q->where('status', 'approved'),
            'clinicServices' => fn ($q) => $q->with('service.specialty:id,name,slug')->orderBy('price_from'),
            'posts' => fn ($q) => $q->whereRaw('1 = 0'),
        ])->first() ?? abort(404);

        $status = Clinic::STATUS_LABELS[$clinic->status] ?? 'Не опубликовано';

        return $this->page('Clinics/Show', [
            'clinic' => ClinicDetailResource::make($clinic)->resolve(),
            'reviews' => $this->paged($reviews->forClinic($clinic, 6), ReviewResource::class),
            'review_filters' => [],
            'distribution' => $reviews->distribution($clinic),
            'similar' => [],
            'concerns' => [],
            'review_options' => ['doctors' => [], 'services' => []],
            'breadcrumbs' => [],
            'clinic_follow' => ['subscribed' => false, 'can_subscribe' => false],
            'preview' => [
                'note' => "Клиника не опубликована (статус «{$status}»), посетители видят «Страница не найдена». Эту страницу видят только сотрудники. Запись и отзывы отключены.",
                'back_url' => '/admin/clinics/'.$clinic->id,
                'back_label' => 'Вернуться в админку',
            ],
        ], app(Seo::class)->private('Предпросмотр: '.$clinic->name));
    }
}
