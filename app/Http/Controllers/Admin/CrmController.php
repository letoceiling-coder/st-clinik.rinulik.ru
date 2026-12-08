<?php

namespace App\Http\Controllers\Admin;

use App\Jobs\CheckOutreachContactsJob;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\City;
use App\Models\Clinic;
use App\Models\DeletionRequest;
use App\Models\OfferTemplate;
use App\Models\OrganizationContact;
use App\Models\OutreachGroup;
use App\Models\OutreachMessage;
use App\Models\ParsedOrganization;
use App\Models\Region;
use App\Services\Audit;
use App\Services\Offers\CampaignService;
use App\Services\Offers\ClinicOutreachStatusResolver;
use App\Services\Offers\ContactAvailability;
use App\Services\Offers\OfferSettings;
use App\Services\Offers\OutreachGate;
use App\Support\OutreachStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Inertia\Response;

class CrmController extends AdminController
{
    /** @var list<string> */
    private const CHANNELS = ['email', 'telegram', 'whatsapp', 'max', 'vk'];

    public function index(Request $request, ContactAvailability $availability, OfferSettings $settings, OutreachGate $gate): Response
    {
        $filters = $this->parseFilters($request);
        $baseQuery = $this->filteredQuery($filters, applyStatus: true);
        $countQuery = $this->filteredQuery($filters, applyStatus: false);

        $page = (clone $baseQuery)
            ->with(['city:id,name,region_id', 'city.regionModel:id,name', 'outreachGroups:id,name'])
            ->paginate(50)
            ->withQueryString();

        $clinicIds = $page->getCollection()->pluck('id');
        $channelsMap = $availability->forClinics($page->getCollection());
        $ratings = ParsedOrganization::query()->whereIn('clinic_id', $clinicIds)->pluck('rating', 'clinic_id');
        $activeSteps = $this->activeStepsFor($clinicIds->all());

        $mode = $settings->outreachMode();

        return $this->render('Admin/Crm/Index', 'CRM рассылок', [
            'gate' => [
                'mode' => $mode,
                'label' => $gate->outreachModeLabel($mode),
                'test_recipients_count' => count($settings->testRecipients()),
            ],
            'status_counts' => (clone $countQuery)
                ->reorder()
                ->selectRaw('outreach_status, count(*) as aggregate')
                ->groupBy('outreach_status')
                ->pluck('aggregate', 'outreach_status')
                ->all(),
            'clinics' => $page->through(fn (Clinic $c) => $this->indexRow($c, $channelsMap, $ratings, $activeSteps))->toArray(),
            'regions' => Region::query()->orderBy('name')->get(['id', 'name']),
            'cities' => City::query()->orderBy('name')->get(['id', 'name', 'region_id']),
            'groups' => OutreachGroup::query()->withCount('clinics')->orderBy('name')->get(['id', 'name'])->map(fn (OutreachGroup $g) => [
                'id' => $g->id,
                'name' => $g->name,
                'clinics_count' => $g->clinics_count,
            ])->all(),
            'templates' => OfferTemplate::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'outreachStatusLabels' => OutreachStatus::labels(),
            'outreachStatusTones' => OutreachStatus::tones(),
            'filters' => $filters,
            'filter_total' => (clone $countQuery)->count(),
        ]);
    }

    public function show(Clinic $clinic, ContactAvailability $availability): Response
    {
        $clinic->load(['city:id,name,slug', 'city.regionModel:id,name', 'outreachGroups:id,name']);

        $contacts = OrganizationContact::query()
            ->where('clinic_id', $clinic->id)
            ->orderBy('id')
            ->get();

        $recipients = CampaignRecipient::query()
            ->where('clinic_id', $clinic->id)
            ->with(['campaign:id,name,status'])
            ->orderByDesc('id')
            ->get();

        $parsed = ParsedOrganization::query()->where('clinic_id', $clinic->id)->first(['rating']);

        $status = (string) ($clinic->outreach_status ?? OutreachStatus::UNCHECKED);

        return $this->render('Admin/Crm/Show', $clinic->name, [
            'clinic' => [
                'id' => $clinic->id,
                'name' => $clinic->name,
                'slug' => $clinic->slug,
                'address' => $clinic->address,
                'city' => $clinic->city?->name,
                'region' => $clinic->city?->regionModel?->name,
                'rating' => $parsed?->rating ?? $clinic->rating,
                'outreach_status' => $status,
                'outreach_status_label' => OutreachStatus::labels()[$status] ?? $status,
                'outreach_status_tone' => OutreachStatus::tones()[$status] ?? '',
                'outreach_opt_out_at' => $clinic->outreach_opt_out_at?->toIso8601String(),
                'public_url' => $clinic->city ? url('/'.$clinic->city->slug.'/'.$clinic->slug) : null,
                'admin_url' => route('admin.clinics.show', $clinic),
            ],
            'channels' => $availability->forClinic($clinic),
            'contacts' => $contacts->map(fn (OrganizationContact $c) => [
                'id' => $c->id,
                'type' => $c->type,
                'value' => $c->value,
                'check_status' => $c->check_status,
                'check_note' => $c->check_note,
                'checked_at' => $c->checked_at?->format('d.m.Y H:i'),
                'presence' => $c->presence,
                'do_not_contact' => $c->do_not_contact,
            ])->all(),
            'chain' => $recipients->map(fn (CampaignRecipient $r) => [
                'campaign' => $r->campaign?->name,
                'campaign_status' => $r->campaign?->status,
                'channel' => $r->channel,
                'contact' => $r->contact,
                'chain_position' => $r->chain_position,
                'status' => $r->status,
                'status_label' => CampaignRecipient::STATUSES[$r->status] ?? $r->status,
                'available_at' => $r->available_at?->format('d.m.Y H:i'),
                'sent_at' => $r->sent_at?->format('d.m.Y H:i'),
                'delivered_at' => $r->delivered_at?->format('d.m.Y H:i'),
                'chat_read_at' => $r->chat_read_at?->format('d.m.Y H:i'),
                'opened_at' => $r->opened_at?->format('d.m.Y H:i'),
                'chat_replied_at' => $r->chat_replied_at?->format('d.m.Y H:i'),
                'clicked_at' => $r->clicked_at?->format('d.m.Y H:i'),
                'error' => $r->error,
            ])->all(),
            'timeline' => $this->timeline($clinic, $recipients),
            'groups' => $clinic->outreachGroups->map(fn (OutreachGroup $g) => ['id' => $g->id, 'name' => $g->name])->all(),
            'groups_all' => OutreachGroup::query()->orderBy('name')->get(['id', 'name']),
            'outreachStatusLabels' => OutreachStatus::labels(),
            'outreachStatusTones' => OutreachStatus::tones(),
        ]);
    }

    public function checkContacts(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'clinic_ids' => ['sometimes', 'array', 'max:500'],
            'clinic_ids.*' => ['integer', Rule::exists('clinics', 'id')],
            'apply_filter' => ['sometimes', 'boolean'],
        ]);

        $ids = $this->resolveClinicIds($request, $data, cap: 500);

        CheckOutreachContactsJob::dispatch($ids);

        return back()->with('success', 'Проверка контактов поставлена в очередь: '.count($ids).' клиник.');
    }

    public function checkClinicContacts(Clinic $clinic): RedirectResponse
    {
        CheckOutreachContactsJob::dispatch([$clinic->id]);

        return back()->with('success', 'Проверка контактов поставлена в очередь.');
    }

    public function stopChain(Clinic $clinic, ClinicOutreachStatusResolver $resolver): RedirectResponse
    {
        CampaignRecipient::query()
            ->where('clinic_id', $clinic->id)
            ->whereIn('status', ['queued', 'waiting'])
            ->update(['status' => 'skipped', 'error' => 'Остановлено менеджером']);

        $resolver->refresh($clinic);
        Audit::log('crm.chain_stopped', $clinic);

        return back()->with('success', 'Цепочка остановлена для этой клиники.');
    }

    public function storeGroup(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:2000'],
        ]);

        $group = OutreachGroup::query()->create([
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'created_by' => $request->user()->id,
        ]);
        Audit::log('crm.group_saved', $group);

        return back()->with('success', 'Группа «'.$group->name.'» создана.');
    }

    public function updateGroup(Request $request, OutreachGroup $group): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:2000'],
        ]);
        $group->update($data);
        Audit::log('crm.group_saved', $group);

        return back()->with('success', 'Группа сохранена.');
    }

    public function destroyGroup(OutreachGroup $group): RedirectResponse
    {
        $name = $group->name;
        $group->delete();
        Audit::log('crm.group_deleted', null, ['name' => $name]);

        return back()->with('success', 'Группа «'.$name.'» удалена.');
    }

    public function attachGroupClinics(Request $request, OutreachGroup $group): RedirectResponse
    {
        $data = $request->validate([
            'clinic_ids' => ['sometimes', 'array', 'max:5000'],
            'clinic_ids.*' => ['integer', Rule::exists('clinics', 'id')],
            'apply_filter' => ['sometimes', 'boolean'],
        ]);
        $ids = $this->resolveClinicIds($request, $data, cap: 5000);
        $group->clinics()->syncWithoutDetaching($ids);

        return back()->with('success', 'В группу добавлено клиник: '.count($ids).'.');
    }

    public function detachGroupClinics(Request $request, OutreachGroup $group): RedirectResponse
    {
        $data = $request->validate([
            'clinic_ids' => ['required', 'array', 'min:1'],
            'clinic_ids.*' => ['integer', Rule::exists('clinics', 'id')],
        ]);
        $group->clinics()->detach($data['clinic_ids']);

        return back()->with('success', 'Клиники убраны из группы.');
    }

    public function launch(Request $request, CampaignService $campaigns, OfferSettings $settings): RedirectResponse
    {
        $data = $request->validate([
            'offer_template_id' => ['required', 'integer', Rule::exists('offer_templates', 'id')->where('is_active', true)],
            'name' => ['nullable', 'string', 'max:160'],
            'scope' => ['required', Rule::in(['selected', 'filter', 'group'])],
            'clinic_ids' => ['required_if:scope,selected', 'array'],
            'clinic_ids.*' => ['integer', Rule::exists('clinics', 'id')],
            'group_id' => ['required_if:scope,group', 'integer', Rule::exists('outreach_groups', 'id')],
        ]);

        $filters = $this->parseFilters($request);
        $ids = match ($data['scope']) {
            'selected' => array_map('intval', $data['clinic_ids'] ?? []),
            'group' => OutreachGroup::query()->findOrFail((int) $data['group_id'])->clinics()->pluck('clinics.id')->map(fn ($id) => (int) $id)->all(),
            default => $this->resolveClinicIds($request, ['apply_filter' => true], cap: 2000),
        };
        $ids = array_slice(array_values(array_unique($ids)), 0, 2000);

        $candidateIds = $campaigns->candidates(['ids' => $ids])->pluck('id')->map(fn ($id) => (int) $id)->all();
        $busy = CampaignRecipient::query()
            ->whereIn('clinic_id', $candidateIds)
            ->whereIn('status', ['queued', 'waiting'])
            ->whereHas('campaign', fn (Builder $q) => $q->where('status', 'running'))
            ->pluck('clinic_id')
            ->map(fn ($id) => (int) $id)
            ->all();
        $allowed = array_values(array_diff($candidateIds, $busy));

        $scopeLabel = match ($data['scope']) {
            'selected' => 'выбранные',
            'group' => 'группа',
            default => 'фильтр',
        };
        $name = $data['name'] ?? ('CRM: '.$scopeLabel.' '.now()->format('d.m.Y H:i'));

        $campaign = Campaign::query()->create([
            'name' => $name,
            'offer_template_id' => $data['offer_template_id'],
            'channels' => self::CHANNELS,
            'filters' => ['ids' => $allowed],
            'strategy' => 'chain',
            'status' => 'draft',
            'created_by' => $request->user()->id,
        ]);
        $result = $campaigns->build($campaign, $request->user());
        $campaigns->start($campaign, $request->user());
        Audit::log('crm.chain_launched', $campaign, ['scope' => $data['scope'], 'skipped_busy' => count($busy)] + $result);

        $flash = 'Запущена цепочка: получателей '.$result['recipients'].', пропущено '.$result['skipped'].'.';
        if (count($busy) > 0) {
            $flash .= ' Уже в активной цепочке: '.count($busy).'.';
        }
        $redirect = back()->with('success', $flash);
        if ($settings->outreachMode() !== 'live') {
            $redirect->with('warning', 'Режим рассылок не боевой: сообщения уйдут только тестовым получателям, остальные шаги будут ждать.');
        }

        return $redirect;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function parseFilters(Request $request): array
    {
        $onlyOwnerless = $request->input('only_ownerless', $request->query('only_ownerless'));
        if ($onlyOwnerless === null) {
            $onlyOwnerless = '1';
        }

        $parsed = [
            'q' => trim((string) $request->input('q', $request->query('q', ''))),
            'region_id' => $request->input('region_id', $request->query('region_id')) ? (int) $request->input('region_id', $request->query('region_id')) : null,
            'city_id' => $request->input('city_id', $request->query('city_id')) ? (int) $request->input('city_id', $request->query('city_id')) : null,
            'status' => array_values(array_filter((array) $request->input('status', $request->query('status', [])))),
            'channel' => array_values(array_filter((array) $request->input('channel', $request->query('channel', [])))),
            'rating_min' => ($v = $request->input('rating_min', $request->query('rating_min'))) !== null && $v !== '' ? (float) $v : null,
            'group_id' => $request->input('group_id', $request->query('group_id')) ? (int) $request->input('group_id', $request->query('group_id')) : null,
            'only_ownerless' => $onlyOwnerless === '1' || $onlyOwnerless === true || $onlyOwnerless === 1,
            'sort' => in_array($request->input('sort', $request->query('sort')), ['rating', 'name'], true) ? (string) $request->input('sort', $request->query('sort')) : 'status_at',
        ];

        return array_filter($parsed, fn ($v, $k) => $k === 'only_ownerless' || ($v !== '' && $v !== [] && $v !== null), ARRAY_FILTER_USE_BOTH);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<Clinic>
     */
    private function filteredQuery(array $filters, bool $applyStatus): Builder
    {
        $q = Clinic::query()
            ->when(($filters['only_ownerless'] ?? true), fn (Builder $b) => $b->ownerless())
            ->when(($filters['q'] ?? '') !== '', fn (Builder $b) => $b->where(fn (Builder $w) => $w->whereLike('name', '%'.$filters['q'].'%')->orWhereLike('address', '%'.$filters['q'].'%')))
            ->when($filters['city_id'] ?? null, fn (Builder $b, int $id) => $b->where('city_id', $id))
            ->when($filters['region_id'] ?? null, fn (Builder $b, int $id) => $b->whereIn('city_id', City::query()->where('region_id', $id)->select('id')))
            ->when($applyStatus && ($filters['status'] ?? []) !== [], fn (Builder $b) => $b->whereIn('outreach_status', $filters['status']))
            ->when($filters['rating_min'] ?? null, fn (Builder $b, float $min) => $b->whereIn(
                'id',
                ParsedOrganization::query()->select('clinic_id')->whereNotNull('clinic_id')->where('rating', '>=', $min),
            ))
            ->when($filters['group_id'] ?? null, fn (Builder $b, int $gid) => $b->whereHas('outreachGroups', fn (Builder $g) => $g->where('outreach_groups.id', $gid)));

        foreach ($filters['channel'] ?? [] as $channel) {
            $this->applyChannelFilter($q, $channel);
        }

        return match ($filters['sort'] ?? 'status_at') {
            'rating' => $q->orderByDesc(
                ParsedOrganization::query()->select('rating')->whereColumn('parsed_organizations.clinic_id', 'clinics.id')->limit(1),
            ),
            'name' => $q->orderBy('name'),
            default => $q->orderByDesc('outreach_status_at')->orderByDesc('id'),
        };
    }

    private function applyChannelFilter(Builder $query, string $channel): void
    {
        if (in_array($channel, ['telegram', 'whatsapp', 'max'], true)) {
            $query->whereExists(fn ($sub) => $sub->selectRaw('1')
                ->from('organization_contacts')
                ->whereColumn('organization_contacts.clinic_id', 'clinics.id')
                ->where('organization_contacts.do_not_contact', false)
                ->where('organization_contacts.type', 'phone')
                ->where('organization_contacts.presence->'.$channel.'->exists', true));

            return;
        }
        if (in_array($channel, ['email', 'vk'], true)) {
            $query->whereExists(fn ($sub) => $sub->selectRaw('1')
                ->from('organization_contacts')
                ->whereColumn('organization_contacts.clinic_id', 'clinics.id')
                ->where('organization_contacts.do_not_contact', false)
                ->where('organization_contacts.type', $channel)
                ->where('organization_contacts.check_status', 'ok'));
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<int>
     */
    private function resolveClinicIds(Request $request, array $data, int $cap): array
    {
        if (($data['apply_filter'] ?? false) || ($data['apply_filter'] ?? null) === '1') {
            $filters = $this->parseFilters($request);

            return $this->filteredQuery($filters, applyStatus: true)
                ->limit($cap)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();
        }

        return array_slice(array_map('intval', $data['clinic_ids'] ?? []), 0, $cap);
    }

    /**
     * @param  array<int, array{telegram: bool|null, whatsapp: bool|null, max: bool|null, vk: bool|null, email: bool|null, checked_at: string|null}>  $channelsMap
     * @param  Collection<int, float|null>  $ratings
     * @param  array<int, array{channel: string, status: string, available_at: string|null, label: string}|null>  $activeSteps
     * @return array<string, mixed>
     */
    private function indexRow(Clinic $c, array $channelsMap, $ratings, array $activeSteps): array
    {
        $status = (string) ($c->outreach_status ?? OutreachStatus::UNCHECKED);
        $addr = (string) $c->address;
        if (strlen($addr) > 80) {
            $addr = mb_substr($addr, 0, 77).'…';
        }

        return [
            'id' => $c->id,
            'name' => $c->name,
            'city' => $c->city?->name,
            'region' => $c->city?->regionModel?->name,
            'rating' => $ratings[$c->id] ?? $c->rating,
            'address' => $addr,
            'outreach_status' => $status,
            'outreach_status_label' => OutreachStatus::labels()[$status] ?? $status,
            'outreach_status_tone' => OutreachStatus::tones()[$status] ?? '',
            'outreach_status_at' => $c->outreach_status_at?->format('d.m.Y H:i'),
            'channels' => $channelsMap[$c->id] ?? [],
            'active_step' => $activeSteps[$c->id] ?? null,
            'groups' => $c->outreachGroups->pluck('name')->all(),
        ];
    }

    /**
     * @param  list<int>  $clinicIds
     * @return array<int, array{channel: string, status: string, available_at: string|null, label: string}>
     */
    private function activeStepsFor(array $clinicIds): array
    {
        if ($clinicIds === []) {
            return [];
        }

        $rows = CampaignRecipient::query()
            ->whereIn('clinic_id', $clinicIds)
            ->whereIn('status', ['queued', 'waiting', 'sent'])
            ->whereHas('campaign', fn (Builder $q) => $q->whereIn('status', ['running', 'paused', 'draft']))
            ->orderByDesc('id')
            ->get(['id', 'clinic_id', 'channel', 'status', 'available_at']);

        $out = [];
        foreach ($rows as $row) {
            if (isset($out[$row->clinic_id])) {
                continue;
            }
            $ch = Campaign::CHANNELS[$row->channel] ?? $row->channel;
            $st = CampaignRecipient::STATUSES[$row->status] ?? $row->status;
            $until = $row->available_at?->format('d.m H:i');
            $label = $until && $row->status === 'waiting' ? "{$ch} · ждёт до {$until}" : "{$ch} · {$st}";
            $out[$row->clinic_id] = [
                'channel' => $row->channel,
                'status' => $row->status,
                'available_at' => $row->available_at?->toIso8601String(),
                'label' => $label,
            ];
        }

        return $out;
    }

    /**
     * @param  Collection<int, CampaignRecipient>  $recipients
     * @return list<array<string, mixed>>
     */
    private function timeline(Clinic $clinic, $recipients): array
    {
        $events = [];

        foreach (OutreachMessage::query()->where('clinic_id', $clinic->id)->orderByDesc('created_at')->limit(200)->get() as $msg) {
            $events[] = [
                'kind' => 'message',
                'direction' => $msg->direction,
                'channel' => $msg->channel,
                'text' => $msg->text,
                'status' => $msg->status,
                'created_at' => $msg->created_at?->toIso8601String(),
                'delivered_at' => $msg->delivered_at?->toIso8601String(),
                'read_at' => $msg->read_at?->toIso8601String(),
                'is_test' => $msg->is_test,
            ];
        }

        foreach ($recipients as $r) {
            foreach (CampaignRecipient::STAGE_COLUMNS as $stage => $col) {
                $at = $r->{$col};
                if ($at === null) {
                    continue;
                }
                $events[] = [
                    'kind' => 'stage',
                    'label' => CampaignRecipient::FUNNEL[$stage] ?? $stage,
                    'channel' => $r->channel,
                    'created_at' => $at instanceof Carbon ? $at->toIso8601String() : (string) $at,
                ];
            }
        }

        foreach (DeletionRequest::query()->where('clinic_id', $clinic->id)->get() as $dr) {
            $events[] = [
                'kind' => 'deletion',
                'status' => $dr->status,
                'created_at' => $dr->created_at?->toIso8601String(),
            ];
        }

        if ($clinic->outreach_opt_out_at !== null) {
            $events[] = [
                'kind' => 'opt_out',
                'created_at' => $clinic->outreach_opt_out_at->toIso8601String(),
            ];
        }

        usort($events, fn (array $a, array $b) => strcmp((string) ($b['created_at'] ?? ''), (string) ($a['created_at'] ?? '')));

        return $events;
    }
}
