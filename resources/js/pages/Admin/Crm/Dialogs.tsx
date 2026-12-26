import { router, useForm, usePage } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';
import { PageHead, Panel, Table } from '@/components/Dash';
import { Button, LinkButton } from '@/components/ui/Button';
import { Switch, TextArea, TextField } from '@/components/ui/Fields';
import { Alert, Badge } from '@/components/ui/Misc';
import type { SharedProps } from '@/lib/types';

interface Dialog {
    id: number;
    clinic_id: number;
    clinic: string;
    channel: string;
    draft: string;
    needs_human: boolean;
    recipient_id: number;
    taken: boolean;
    reason: string | null;
    messages: { id: number; incoming: boolean; text: string; at: string | null }[];
}

interface Props {
    channels: { label: string; connected: boolean; used_today: number; daily: number; queued: number }[];
    total: number;
    assistant: { enabled: boolean; auto: boolean; model: string; knowledge: string };
    journal: { id: number; recipient_id: number; clinic: string; text: string; at: string | null; taken: boolean }[];
    dialogs: Dialog[];
}

const takeOver = (recipientId: number) => router.post(`/crm/dialogs/take-over/${recipientId}`, {}, { preserveScroll: true });

export default function CrmDialogs({ channels, total, assistant, dialogs, journal }: Props) {
    const flash = (usePage<SharedProps>().props.flash ?? {}) as { success?: string; warning?: string };
    const settings = useForm({ enabled: assistant.enabled, auto: assistant.auto, model: assistant.model, knowledge: assistant.knowledge });

    const save = (e: FormEvent) => {
        e.preventDefault();
        settings.put('/crm/dialogs/settings', { preserveScroll: true });
    };

    return (
        <div className="stack-lg">
            <PageHead
                title="Диалоги с клиниками"
                text={`Ждут ответа: ${total}`}
                action={
                    <Button variant="outline" onClick={() => router.reload()}>
                        Обновить
                    </Button>
                }
            />
            {flash.success ? <Alert tone="success">{flash.success}</Alert> : null}
            {flash.warning ? <Alert tone="warning">{flash.warning}</Alert> : null}

            <Panel title="Контроль каналов">
                <Table headers={['Канал', 'Состояние', 'Отправлено сегодня', 'В очереди']}>
                    {channels.map((c) => (
                        <tr key={c.label}>
                            <td data-label="Канал">{c.label}</td>
                            <td data-label="Состояние">
                                <Badge tone={c.connected ? 'success' : 'danger'}>{c.connected ? 'Подключён' : 'Отключён'}</Badge>
                            </td>
                            <td data-label="Отправлено сегодня">
                                {c.used_today} из {c.daily}
                            </td>
                            <td data-label="В очереди">{c.queued}</td>
                        </tr>
                    ))}
                </Table>
            </Panel>

            {dialogs.length === 0 ? <Panel>Новых сообщений от клиник нет.</Panel> : null}
            {dialogs.map((d) => (
                // Ключ с черновиком: когда он готов или переписан, поле заполняется заново.
                <DialogCard key={`${d.id}:${d.draft}`} dialog={d} />
            ))}

            <Panel title="Автоответы ассистента">
                {journal.length === 0 ? <p className="text-muted">Ассистент ещё ничего не отправлял сам.</p> : null}
                {journal.map((m) => (
                    <div key={m.id} className="row row--between row--wrap">
                        <p style={{ whiteSpace: 'pre-wrap', margin: 0 }}>
                            <strong>{m.clinic}</strong> {m.at}
                            <br />
                            {m.text}
                        </p>
                        {m.taken ? (
                            <Badge tone="info">У оператора</Badge>
                        ) : (
                            <Button variant="outline" onClick={() => takeOver(m.recipient_id)}>
                                Забрать диалог
                            </Button>
                        )}
                    </div>
                ))}
            </Panel>

            <Panel title="База знаний ассистента">
                <form className="stack" onSubmit={save}>
                    <Switch label="Готовить черновики ответов" checked={settings.data.enabled} onChange={(e) => settings.setData('enabled', e.target.checked)} />
                    <Switch label="Отвечать самому в мессенджерах" checked={settings.data.auto} onChange={(e) => settings.setData('auto', e.target.checked)} />
                    <TextField
                        label="Модель OpenRouter"
                        hint="Пусто — модель по умолчанию. Например, anthropic/claude-haiku-5.5."
                        value={settings.data.model}
                        error={settings.errors.model}
                        onChange={(e) => settings.setData('model', e.target.value)}
                    />
                    <TextArea
                        label="Факты о проекте"
                        hint="Что бесплатно, что платно и сколько стоит, как зарегистрироваться, чего не обещать. Без этого ассистент черновики не пишет."
                        rows={12}
                        maxLength={12000}
                        value={settings.data.knowledge}
                        error={settings.errors.knowledge}
                        onChange={(e) => settings.setData('knowledge', e.target.value)}
                    />
                    <div className="row">
                        <Button type="submit" disabled={settings.processing}>
                            Сохранить
                        </Button>
                    </div>
                </form>
            </Panel>
        </div>
    );
}

function DialogCard({ dialog }: { dialog: Dialog }) {
    const [text, setText] = useState(dialog.draft);
    const [busy, setBusy] = useState(false);

    const post = (action: 'send' | 'regenerate' | 'dismiss', data: { text?: string } = {}) => {
        setBusy(true);
        router.post(`/crm/dialogs/${dialog.id}/${action}`, data, { preserveScroll: true, onFinish: () => setBusy(false) });
    };

    return (
        <Panel
            title={`${dialog.clinic} · ${dialog.channel}`}
            action={
                <LinkButton href={`/crm/clinics/${dialog.clinic_id}`} variant="ghost">
                    Карточка
                </LinkButton>
            }
        >
            {dialog.messages.map((m) => (
                <p key={m.id} style={{ whiteSpace: 'pre-wrap', margin: 0 }} className={m.incoming ? undefined : 'text-muted'}>
                    <strong>{m.incoming ? 'Клиника' : 'Мы'}</strong> {m.at}
                    <br />
                    {m.text}
                </p>
            ))}
            {dialog.needs_human ? <Alert tone="warning">Ответьте сами. {dialog.reason}.</Alert> : null}
            <TextArea
                label="Ответ"
                hint={!dialog.draft && !dialog.needs_human ? 'Черновик готовится, нажмите «Обновить» через минуту.' : undefined}
                rows={4}
                maxLength={2000}
                value={text}
                onChange={(e) => setText(e.target.value)}
            />
            <div className="row row--wrap">
                <Button disabled={busy || text.trim() === ''} onClick={() => post('send', { text })}>
                    Отправить
                </Button>
                <Button variant="outline" disabled={busy} onClick={() => post('regenerate')}>
                    Новый черновик
                </Button>
                {dialog.taken ? null : (
                    <Button variant="outline" disabled={busy} onClick={() => takeOver(dialog.recipient_id)}>
                        Забрать диалог
                    </Button>
                )}
                <Button variant="ghost" disabled={busy} onClick={() => post('dismiss')}>
                    Закрыть без ответа
                </Button>
            </div>
        </Panel>
    );
}
