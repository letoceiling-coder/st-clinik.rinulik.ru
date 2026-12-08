import { router, usePage } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';
import { PageHead, Panel, Table } from '@/components/Dash';
import { Button, LinkButton } from '@/components/ui/Button';
import { SelectField } from '@/components/ui/Fields';
import { Alert, Badge } from '@/components/ui/Misc';
import { Modal } from '@/components/ui/Overlay';
import type { SharedProps } from '@/lib/types';

type Tone = 'success' | 'warning' | 'danger' | 'info' | 'primary' | 'dark' | undefined;

interface Props {
    clinic: {
        id: number;
        name: string;
        slug: string;
        address: string;
        city: string | null;
        region: string | null;
        rating: number | null;
        outreach_status: string;
        outreach_status_label: string;
        outreach_status_tone: Tone | '';
        outreach_opt_out_at: string | null;
        public_url: string | null;
        admin_url: string;
    };
    channels: Record<string, boolean | null | string>;
    contacts: {
        id: number;
        type: string;
        value: string;
        check_status: string | null;
        check_note: string | null;
        checked_at: string | null;
        presence: Record<string, unknown> | null;
        do_not_contact: boolean;
    }[];
    chain: {
        campaign: string | null;
        channel: string;
        contact: string;
        chain_position: number | null;
        status_label: string;
        available_at: string | null;
        sent_at: string | null;
        error: string | null;
    }[];
    timeline: {
        kind: string;
        direction?: string;
        channel?: string;
        text?: string;
        label?: string;
        status?: string;
        created_at?: string;
        is_test?: boolean;
    }[];
    groups: { id: number; name: string }[];
    groups_all: { id: number; name: string }[];
}

export default function CrmShow({ clinic, contacts, chain, timeline, groups, groups_all, channels }: Props) {
    const flash = (usePage<SharedProps>().props.flash ?? {}) as { success?: string; warning?: string };
    const [groupOpen, setGroupOpen] = useState(false);
    const [groupId, setGroupId] = useState(groups_all[0]?.id ?? '');

    const addGroup = (e: FormEvent) => {
        e.preventDefault();
        if (!groupId) {
            return;
        }
        router.post(`/crm/groups/${groupId}/clinics`, { clinic_ids: [clinic.id] }, { preserveScroll: true, onSuccess: () => setGroupOpen(false) });
    };

    return (
        <div className="stack-lg crm-page">
            <PageHead
                title={clinic.name}
                text={[clinic.city, clinic.region].filter(Boolean).join(' · ')}
                action={
                    <div className="row row--wrap offers-head-actions">
                        <Badge tone={(clinic.outreach_status_tone || undefined) as Tone}>{clinic.outreach_status_label}</Badge>
                        {clinic.public_url ? (
                            <LinkButton href={clinic.public_url} variant="ghost" target="_blank">
                                На сайте
                            </LinkButton>
                        ) : null}
                        <LinkButton href={clinic.admin_url} variant="outline">
                            Карточка админки
                        </LinkButton>
                        <LinkButton href="/crm" variant="ghost">
                            ← CRM
                        </LinkButton>
                    </div>
                }
            />

            {flash.success ? <Alert tone="success">{flash.success}</Alert> : null}
            {flash.warning ? <Alert tone="warning">{flash.warning}</Alert> : null}

            <div className="row row--wrap">
                <Button size="sm" onClick={() => router.post(`/crm/clinics/${clinic.id}/check-contacts`, {}, { preserveScroll: true })}>
                    Проверить контакты
                </Button>
                <Button
                    size="sm"
                    variant="outline"
                    onClick={() => {
                        if (window.confirm('Остановить цепочку для этой клиники?')) {
                            router.post(`/crm/clinics/${clinic.id}/stop-chain`, {}, { preserveScroll: true });
                        }
                    }}
                >
                    Остановить цепочку
                </Button>
                <Button size="sm" variant="ghost" onClick={() => setGroupOpen(true)}>
                    Добавить в группу
                </Button>
            </div>

            <Panel title="Каналы">
                <p className="text-sm crm-channel-row">
                    {Object.entries(channels)
                        .filter(([k]) => k !== 'checked_at')
                        .map(([k, v]) => (
                            <span key={k} className="crm-channel-pill">
                                {k}: {v === true ? 'да' : v === false ? 'нет' : '?'}
                            </span>
                        ))}
                </p>
                {groups.length > 0 ? <p className="text-sm text-muted">Группы: {groups.map((g) => g.name).join(', ')}</p> : null}
            </Panel>

            <Panel title="Контакты">
                <div className="table-scroll">
                    <Table headers={['Тип', 'Значение', 'Проверка', 'Примечание']}>
                        {contacts.map((c) => (
                            <tr key={c.id}>
                                <td>{c.type}</td>
                                <td className="text-sm">{c.value}</td>
                                <td>{c.check_status ?? '—'}</td>
                                <td className="text-xs">{c.check_note ?? c.checked_at ?? '—'}</td>
                            </tr>
                        ))}
                    </Table>
                </div>
            </Panel>

            <Panel title="Шаги цепочки">
                <div className="table-scroll">
                    <Table headers={['Кампания', 'Канал', 'Контакт', 'Шаг', 'Статус', 'Доступно', 'Ошибка']}>
                        {chain.map((r, i) => (
                            <tr key={i}>
                                <td>{r.campaign ?? '—'}</td>
                                <td>{r.channel}</td>
                                <td className="text-sm">{r.contact}</td>
                                <td>{r.chain_position ?? '—'}</td>
                                <td>{r.status_label}</td>
                                <td>{r.available_at ?? r.sent_at ?? '—'}</td>
                                <td className="text-xs">{r.error ?? '—'}</td>
                            </tr>
                        ))}
                    </Table>
                </div>
            </Panel>

            <Panel title="Таймлайн">
                <ul className="crm-timeline">
                    {timeline.map((ev, i) => (
                        <li key={i} className={ev.direction === 'in' ? 'crm-timeline__in' : undefined}>
                            <span className="text-xs text-muted">{ev.created_at?.slice(0, 16).replace('T', ' ')}</span>{' '}
                            {ev.kind === 'message' ? (
                                <>
                                    <b>{ev.direction === 'in' ? 'Входящее' : 'Исходящее'}</b> {ev.channel}
                                    {ev.is_test ? ' (тест)' : ''}: {ev.text}
                                </>
                            ) : (
                                <>
                                    {ev.kind} {ev.label ?? ev.status} {ev.channel ?? ''}
                                </>
                            )}
                        </li>
                    ))}
                </ul>
            </Panel>

            <Modal open={groupOpen} onClose={() => setGroupOpen(false)} title="Добавить в группу">
                <form className="stack" onSubmit={addGroup}>
                    <SelectField label="Группа" value={groupId} onChange={(e) => setGroupId(Number(e.target.value))} required>
                        {groups_all.map((g) => (
                            <option key={g.id} value={g.id}>
                                {g.name}
                            </option>
                        ))}
                    </SelectField>
                    <Button type="submit">Добавить</Button>
                </form>
            </Modal>
        </div>
    );
}