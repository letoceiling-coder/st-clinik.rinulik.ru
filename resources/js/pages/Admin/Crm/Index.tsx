import { Link, router, usePage } from '@inertiajs/react';
import { useMemo, useState, type FormEvent } from 'react';
import { FilterBar, PageHead, PagerSafe, Table } from '@/components/Dash';
import { Button, LinkButton } from '@/components/ui/Button';
import { Check, SearchInput, SelectField, TextField } from '@/components/ui/Fields';
import { Alert, Badge } from '@/components/ui/Misc';
import { Modal } from '@/components/ui/Overlay';
import type { Paginated, SharedProps } from '@/lib/types';

type Tone = 'success' | 'warning' | 'danger' | 'info' | 'primary' | 'dark' | undefined;
type ChannelKey = 'telegram' | 'whatsapp' | 'max' | 'vk' | 'email';

interface Channels {
    telegram: boolean | null;
    whatsapp: boolean | null;
    max: boolean | null;
    vk: boolean | null;
    email: boolean | null;
}

interface ClinicRow {
    id: number;
    name: string;
    city: string | null;
    region: string | null;
    rating: number | null;
    address: string;
    outreach_status: string;
    outreach_status_label: string;
    outreach_status_tone: Tone | '';
    channels: Channels;
    active_step: { label: string } | null;
    groups: string[];
}

interface Props {
    gate: { mode: string; label: string; test_recipients_count: number };
    status_counts: Record<string, number>;
    clinics: Paginated<ClinicRow>;
    regions: { id: number; name: string }[];
    cities: { id: number; name: string; region_id: number | null }[];
    groups: { id: number; name: string; clinics_count: number }[];
    templates: { id: number; name: string }[];
    outreachStatusLabels: Record<string, string>;
    outreachStatusTones: Record<string, Tone | ''>;
    filters: {
        q?: string;
        region_id?: number;
        city_id?: number;
        status?: string[];
        channel?: string[];
        rating_min?: number;
        group_id?: number;
        only_ownerless?: boolean;
        sort?: string;
    };
    filter_total: number;
}

const CHANNEL_SHORT: Record<ChannelKey, string> = { telegram: 'TG', whatsapp: 'WA', max: 'MAX', vk: 'VK', email: 'Почта' };

const CHANNEL_LABELS: Record<ChannelKey, string> = {
    telegram: 'Telegram',
    whatsapp: 'WhatsApp',
    max: 'MAX',
    vk: 'VK',
    email: 'Email',
};

function channelMark(v: boolean | null): { sym: string; title: string; className: string } {
    if (v === true) {
        return { sym: '✓', title: 'Доступен', className: 'crm-channel crm-channel--ok' };
    }
    if (v === false) {
        return { sym: '✕', title: 'Недоступен', className: 'crm-channel crm-channel--no' };
    }

    return { sym: '?', title: 'Не проверялся', className: 'crm-channel crm-channel--unk' };
}

function gateTone(mode: string): Tone {
    if (mode === 'live') {
        return 'danger';
    }
    if (mode === 'test') {
        return 'warning';
    }

    return 'dark';
}

export default function CrmIndex(props: Props) {
    const { gate, status_counts, clinics, filters, filter_total, outreachStatusLabels, outreachStatusTones } = props;
    const flash = (usePage<SharedProps>().props.flash ?? {}) as { success?: string; warning?: string; error?: string };
    const [selected, setSelected] = useState<number[]>([]);
    const [launchOpen, setLaunchOpen] = useState(false);
    const [groupsOpen, setGroupsOpen] = useState(false);
    const [templateId, setTemplateId] = useState(props.templates[0]?.id ?? '');
    const [launchName, setLaunchName] = useState('');
    const [bulkGroupId, setBulkGroupId] = useState<number | ''>('');

    const cityOptions = useMemo(
        () => props.cities.filter((c) => !filters.region_id || c.region_id === filters.region_id),
        [props.cities, filters.region_id],
    );

    const toggleStatus = (code: string) => {
        const cur = filters.status ?? [];
        const next = cur.includes(code) ? cur.filter((s) => s !== code) : [...cur, code];
        router.get('/crm', { ...filters, status: next }, { preserveScroll: true, replace: true });
    };

    const toggleAll = () => {
        if (selected.length === clinics.data.length) {
            setSelected([]);
        } else {
            setSelected(clinics.data.map((c) => c.id));
        }
    };

    const postBulk = (url: string, extra: Record<string, unknown> = {}) => {
        const body =
            selected.length > 0
                ? { clinic_ids: selected, ...extra }
                : { apply_filter: 1, ...filters, ...extra };
        router.post(url, body, { preserveScroll: true });
    };

    const onLaunch = (e: FormEvent) => {
        e.preventDefault();
        const scope = selected.length > 0 ? 'selected' : 'filter';
        router.post(
            '/crm/launch',
            {
                offer_template_id: templateId,
                name: launchName || undefined,
                scope,
                clinic_ids: selected.length > 0 ? selected : undefined,
                ...filters,
            },
            { preserveScroll: true, onSuccess: () => setLaunchOpen(false) },
        );
    };

    return (
        <div className="stack-lg crm-page">
            <PageHead
                title="CRM рассылок"
                text="Клиники без владельца: проверка контактов, группы и запуск цепочек КП."
                action={
                    <div className="row row--wrap offers-head-actions">
                        <Badge tone={gateTone(gate.mode)}>Рассылки: {gate.label}</Badge>
                        <LinkButton href="/admin/campaigns" variant="outline" size="sm">
                            Кампании
                        </LinkButton>
                        <Button variant="outline" size="sm" onClick={() => setGroupsOpen(true)}>
                            Группы
                        </Button>
                    </div>
                }
            />

            {flash.success ? <Alert tone="success">{flash.success}</Alert> : null}
            {flash.warning ? <Alert tone="warning">{flash.warning}</Alert> : null}
            {gate.mode !== 'live' ? (
                <p className="text-sm text-muted">
                    Сейчас {gate.label}. Тестовых получателей: {gate.test_recipients_count}.
                </p>
            ) : null}

            <div className="crm-chips row row--wrap">
                {Object.entries(outreachStatusLabels).map(([code, label]) => {
                    const active = (filters.status ?? []).includes(code);
                    const count = status_counts[code] ?? 0;

                    return (
                        <button
                            key={code}
                            type="button"
                            className={active ? 'crm-chip crm-chip--active' : 'crm-chip'}
                            onClick={() => toggleStatus(code)}
                        >
                            <Badge tone={(outreachStatusTones[code] || undefined) as Tone}>
                                {label}: {count}
                            </Badge>
                        </button>
                    );
                })}
            </div>

            <FilterBar action="/crm">
                <SearchInput name="q" defaultValue={filters.q} placeholder="Название или адрес" />
                <SelectField name="region_id" label="Регион" defaultValue={filters.region_id ?? ''}>
                    <option value="">Все</option>
                    {props.regions.map((r) => (
                        <option key={r.id} value={r.id}>
                            {r.name}
                        </option>
                    ))}
                </SelectField>
                <SelectField name="city_id" label="Город" defaultValue={filters.city_id ?? ''}>
                    <option value="">Все</option>
                    {cityOptions.map((c) => (
                        <option key={c.id} value={c.id}>
                            {c.name}
                        </option>
                    ))}
                </SelectField>
                <TextField name="rating_min" label="Рейтинг от" type="number" step="0.1" defaultValue={filters.rating_min ?? ''} />
                <SelectField name="group_id" label="Группа" defaultValue={filters.group_id ?? ''}>
                    <option value="">Все</option>
                    {props.groups.map((g) => (
                        <option key={g.id} value={g.id}>
                            {g.name} ({g.clinics_count})
                        </option>
                    ))}
                </SelectField>
                <SelectField name="sort" label="Сортировка" defaultValue={filters.sort ?? 'status_at'}>
                    <option value="status_at">По статусу outreach</option>
                    <option value="rating">По рейтингу</option>
                    <option value="name">По названию</option>
                </SelectField>
                <SelectField name="only_ownerless" label="Владелец" defaultValue={filters.only_ownerless === false ? '0' : '1'}>
                    <option value="1">Только без владельца</option>
                    <option value="0">Все клиники</option>
                </SelectField>
                <fieldset className="crm-channel-filter">
                    <legend>Есть канал</legend>
                    <div className="row row--wrap">
                        {(Object.keys(CHANNEL_LABELS) as ChannelKey[]).map((ch) => (
                            <Check
                                key={ch}
                                name="channel[]"
                                label={CHANNEL_LABELS[ch]}
                                value={ch}
                                defaultChecked={(filters.channel ?? []).includes(ch)}
                            />
                        ))}
                    </div>
                </fieldset>
            </FilterBar>

            {(selected.length > 0 || filter_total > 0) && (
                <div className="crm-bulk card row row--wrap">
                    <span className="text-sm">
                        {selected.length > 0 ? `Выбрано: ${selected.length}` : `По фильтру: ${filter_total}`}
                    </span>
                    <Button size="sm" onClick={() => postBulk('/crm/check-contacts')}>
                        Проверить контакты
                    </Button>
                    <SelectField
                        label="В группу"
                        value={bulkGroupId}
                        onChange={(e) => setBulkGroupId(e.target.value ? Number(e.target.value) : '')}
                    >
                        <option value="">—</option>
                        {props.groups.map((g) => (
                            <option key={g.id} value={g.id}>
                                {g.name}
                            </option>
                        ))}
                    </SelectField>
                    <Button
                        size="sm"
                        variant="outline"
                        disabled={!bulkGroupId}
                        onClick={() => bulkGroupId && postBulk(`/crm/groups/${bulkGroupId}/clinics`)}
                    >
                        Добавить в группу
                    </Button>
                    {filters.group_id && selected.length > 0 ? (
                        <Button
                            size="sm"
                            variant="ghost"
                            onClick={() =>
                                router.delete(`/crm/groups/${filters.group_id}/clinics`, {
                                    data: { clinic_ids: selected },
                                    preserveScroll: true,
                                })
                            }
                        >
                            Убрать из группы
                        </Button>
                    ) : null}
                    <Button size="sm" variant="dark" onClick={() => setLaunchOpen(true)}>
                        Запустить цепочку
                    </Button>
                </div>
            )}

            <div className="table-scroll">
                <Table headers={['', 'Клиника', 'Город', 'Рейтинг', 'Статус', 'Каналы', 'Шаг', 'Группы']}>
                    {clinics.data.map((c) => (
                        <tr key={c.id}>
                            <td>
                                <input
                                    type="checkbox"
                                    checked={selected.includes(c.id)}
                                    onChange={() =>
                                        setSelected((s) => (s.includes(c.id) ? s.filter((id) => id !== c.id) : [...s, c.id]))
                                    }
                                    aria-label={`Выбрать ${c.name}`}
                                />
                            </td>
                            <td>
                                <Link href={`/crm/clinics/${c.id}`}>
                                    <b>{c.name}</b>
                                </Link>
                                <div className="text-xs text-muted">{c.address}</div>
                            </td>
                            <td className="text-sm">
                                {c.city ?? '—'}
                                {c.region ? <div className="text-xs text-muted">{c.region}</div> : null}
                            </td>
                            <td>{c.rating ?? '—'}</td>
                            <td>
                                <Badge tone={(c.outreach_status_tone || undefined) as Tone}>{c.outreach_status_label}</Badge>
                            </td>
                            <td>
                                <div className="row row--wrap crm-channel-row">
                                    {(Object.keys(CHANNEL_LABELS) as ChannelKey[]).map((ch) => {
                                        const m = channelMark(c.channels[ch]);

                                        return (
                                            <span key={ch} className={m.className} title={`${CHANNEL_LABELS[ch]}: ${m.title}`}>
                                                <span className="crm-channel__name">{CHANNEL_SHORT[ch]}</span>
                                                {m.sym}
                                            </span>
                                        );
                                    })}
                                </div>
                            </td>
                            <td className="text-sm">{c.active_step?.label ?? '—'}</td>
                            <td className="text-xs">{c.groups.join(', ') || '—'}</td>
                        </tr>
                    ))}
                </Table>
            </div>
            <div className="row row--between">
                <Button size="sm" variant="ghost" onClick={toggleAll}>
                    Выбрать на странице
                </Button>
                <PagerSafe page={clinics} />
            </div>

            <Modal open={launchOpen} onClose={() => setLaunchOpen(false)} title="Запуск цепочки">
                <form className="stack" onSubmit={onLaunch}>
                    <SelectField label="Шаблон КП" value={templateId} onChange={(e) => setTemplateId(Number(e.target.value))} required>
                        {props.templates.map((t) => (
                            <option key={t.id} value={t.id}>
                                {t.name}
                            </option>
                        ))}
                    </SelectField>
                    <TextField label="Название кампании" value={launchName} onChange={(e) => setLaunchName(e.target.value)} placeholder="Авто" />
                    <p className="text-sm text-muted">
                        Область: {selected.length > 0 ? `${selected.length} выбранных` : `фильтр (${filter_total})`}.{' '}
                        {gate.mode !== 'live' ? 'Вне боевого режима сообщения уйдут только тестовым получателям.' : ''}
                    </p>
                    <div className="row row--wrap">
                        <Button type="submit" variant="dark">
                            Запустить
                        </Button>
                        <Button type="button" variant="ghost" onClick={() => setLaunchOpen(false)}>
                            Отмена
                        </Button>
                    </div>
                </form>
            </Modal>

            <Modal open={groupsOpen} onClose={() => setGroupsOpen(false)} title="Группы outreach">
                <GroupsPanel groups={props.groups} onClose={() => setGroupsOpen(false)} />
            </Modal>
        </div>
    );
}

function GroupsPanel({ groups, onClose }: { groups: Props['groups']; onClose: () => void }) {
    const [name, setName] = useState('');
    const create = (e: FormEvent) => {
        e.preventDefault();
        router.post('/crm/groups', { name }, { preserveScroll: true, onSuccess: () => setName('') });
    };

    return (
        <div className="stack">
            <ul className="crm-group-list">
                {groups.map((g) => (
                    <li key={g.id} className="row row--between">
                        <span>
                            {g.name} <span className="text-muted">({g.clinics_count})</span>
                        </span>
                        <Button
                            size="sm"
                            variant="ghost"
                            onClick={() => {
                                if (window.confirm(`Удалить группу «${g.name}»?`)) {
                                    router.delete(`/crm/groups/${g.id}`, { preserveScroll: true });
                                }
                            }}
                        >
                            Удалить
                        </Button>
                    </li>
                ))}
            </ul>
            <form className="row row--wrap" onSubmit={create}>
                <TextField label="Новая группа" value={name} onChange={(e) => setName(e.target.value)} required />
                <Button type="submit" size="sm">
                    Создать
                </Button>
            </form>
            <Button variant="ghost" onClick={onClose}>
                Закрыть
            </Button>
        </div>
    );
}