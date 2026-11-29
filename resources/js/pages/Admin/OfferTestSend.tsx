import { router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { PageHead, Panel, Table } from '@/components/Dash';
import { Button, LinkButton } from '@/components/ui/Button';
import { Check, SelectField, TextArea, TextField } from '@/components/ui/Fields';
import { Alert, Badge } from '@/components/ui/Misc';

type OfferOption = { id: number; clinic: string | null; status: string; has_presentation: boolean };
type TestMessage = {
    id: number;
    direction: string;
    channel: string;
    recipient: string | null;
    text: string | null;
    status: string;
    error: string | null;
    created_at: string | null;
};

function xsrfToken(): string {
    const match = document.cookie.match(/XSRF-TOKEN=([^;]+)/);

    return match ? decodeURIComponent(match[1]) : '';
}

export default function OfferTestSend({
    offers,
    channels,
    limits,
    messages,
    check_labels,
    rate_status,
}: {
    offers: OfferOption[];
    channels: Record<string, string>;
    limits: Record<string, number>;
    messages: TestMessage[];
    check_labels: Record<string, string>;
    rate_status: Record<string, Record<string, { wait: number; used_today: number; daily: number }>>;
}) {
    const form = useForm({
        offer_id: offers[0]?.id ?? '',
        channel: 'telegram' as string,
        recipient: '',
        custom_text: '',
        attach_presentation: false,
    });
    const selectedOffer = offers.find((o) => o.id === Number(form.data.offer_id));
    const [preview, setPreview] = useState<{
        text: {
            body?: string;
            subject?: string;
            count: number;
            limit: number;
            over_limit?: boolean;
            html_kb?: number;
            presentation?: { has_pdf: boolean; link: string | null; will_attach: boolean; skipped: string | null };
        };
        check: { status: string; note: string | null; normalized?: string };
        presence?: { exists: boolean | null; note: string | null } | null;
    } | null>(null);
    const [previewError, setPreviewError] = useState<string | null>(null);
    const [previewLoading, setPreviewLoading] = useState(false);

    const loadPreview = async () => {
        setPreviewLoading(true);
        setPreviewError(null);
        try {
            const response = await fetch('/admin/offers/test-send/preview', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': xsrfToken() },
                body: JSON.stringify(form.data),
            });
            const json = (await response.json()) as typeof preview & { message?: string };
            if (!response.ok) {
                throw new Error(json?.message ?? 'Не удалось получить превью.');
            }
            setPreview(json as NonNullable<typeof preview>);
        } catch (e) {
            setPreviewError(e instanceof Error ? e.message : 'Не удалось получить превью.');
            setPreview(null);
        } finally {
            setPreviewLoading(false);
        }
    };

    const limit = limits[form.data.channel] ?? limits.telegram;

    return (
        <div className="stack-lg">
            <PageHead
                title="Тест отправки КП"
                text="Отправка без кампании и воронки: только проверка текста, лимитов и доставки."
                action={
                    <LinkButton href="/admin/offers" variant="outline" icon="chevron-left">
                        К списку КП
                    </LinkButton>
                }
            />

            <Panel title="Отправка">
                <form
                    className="stack"
                    onSubmit={(e) => {
                        e.preventDefault();
                        form.post('/admin/offers/test-send', { preserveScroll: true });
                    }}
                >
                    <SelectField
                        label="КП"
                        value={String(form.data.offer_id)}
                        onChange={(e) => form.setData('offer_id', Number(e.target.value))}
                    >
                        {offers.length === 0 ? <option value="">Нет КП — сформируйте КП в карточке клиники</option> : null}
                        {offers.map((o) => (
                            <option key={o.id} value={String(o.id)}>
                                #{o.id} {o.clinic ?? '—'} ({o.status})
                            </option>
                        ))}
                    </SelectField>
                    <SelectField label="Канал" value={form.data.channel} onChange={(e) => form.setData('channel', e.target.value)}>
                        {Object.entries(channels).map(([value, label]) => (
                            <option key={value} value={value}>
                                {label}
                            </option>
                        ))}
                    </SelectField>
                    <TextField
                        label="Получатель"
                        value={form.data.recipient}
                        onChange={(e) => form.setData('recipient', e.target.value)}
                        placeholder="@ник, t.me, +7…, vk.com, email"
                    />
                    {(form.data.channel === 'telegram' || form.data.channel === 'max') && form.data.recipient.trim() !== '' ? (
                        <Button type="button" size="sm" variant="outline" loading={previewLoading} onClick={loadPreview}>
                            Проверить номер
                        </Button>
                    ) : null}
                    {['telegram', 'max', 'vk'].includes(form.data.channel) ? (
                        <div className="stack">
                            <Check
                                label="Приложить PDF шаблона"
                                checked={form.data.attach_presentation}
                                disabled={!selectedOffer?.has_presentation}
                                onChange={(e) => form.setData('attach_presentation', e.target.checked)}
                            />
                            {!selectedOffer?.has_presentation ? (
                                <p className="text-xs text-muted">У шаблона этого КП нет загруженной презентации.</p>
                            ) : null}
                        </div>
                    ) : null}
                    <TextArea
                        label="Свой текст (необязательно)"
                        rows={5}
                        value={form.data.custom_text}
                        onChange={(e) => form.setData('custom_text', e.target.value)}
                        placeholder="Подставится вместо текста мессенджера"
                    />
                    <div className="row row--wrap">
                        <Button type="button" variant="outline" loading={previewLoading} onClick={loadPreview}>
                            Превью
                        </Button>
                        <Button type="submit" loading={form.processing}>
                            Отправить тест
                        </Button>
                    </div>
                </form>
                {previewError ? <Alert tone="warning">{previewError}</Alert> : null}
                {preview ? (
                    <div className="stack offer-test-preview">
                        {preview.text.subject ? <p className="text-sm">Тема: {preview.text.subject}</p> : null}
                        {preview.text.body ? <pre className="offer-test-preview__text">{preview.text.body}</pre> : null}
                        <p className={`text-sm${preview.text.over_limit ? ' text-danger' : ''}`}>
                            Длина: {preview.text.count}
                            {preview.text.html_kb != null ? ` · HTML: ${preview.text.html_kb} КБ (лимит ${preview.text.limit} КБ)` : ` из ${limit}`}
                        </p>
                        <p className="text-sm">
                            Контакт: {preview.check.normalized ?? '—'}
                            {preview.check.note ? (
                                <>
                                    {' '}
                                    <Badge tone={preview.check.status === 'ok' ? 'success' : 'warning'}>
                                        <span title={preview.check.note}>{preview.check.note}</span>
                                    </Badge>
                                </>
                            ) : null}
                        </p>
                        {preview.text.presentation ? (
                            <p className="text-sm text-muted">
                                PDF:{' '}
                                {preview.text.presentation.has_pdf
                                    ? preview.text.presentation.will_attach
                                        ? 'будет приложен к сообщению'
                                        : preview.text.presentation.skipped === 'caption_limit'
                                          ? 'не приложится (лимит подписи Telegram) — ссылка остаётся в тексте'
                                          : 'не приложится'
                                    : 'нет у шаблона'}
                                {preview.text.presentation.link ? (
                                    <>
                                        {' '}
                                        ·{' '}
                                        <a className="link" href={preview.text.presentation.link} target="_blank" rel="noopener">
                                            ссылка на презентацию
                                        </a>
                                    </>
                                ) : null}
                            </p>
                        ) : null}
                        {preview.presence ? (
                            <p className="text-sm text-muted" title={preview.presence.note ?? undefined}>
                                Наличие в мессенджере:{' '}
                                {preview.presence.exists === true ? 'найден' : preview.presence.exists === false ? 'не найден' : '—'}
                                {preview.presence.note ? ` (${preview.presence.note})` : ''}
                            </p>
                        ) : null}
                    </div>
                ) : null}
                {Object.keys(rate_status.send ?? {}).length > 0 ? (
                    <ul className="text-xs text-muted stack">
                        {Object.entries(rate_status.send ?? {}).map(([ch, r]) => (
                            <li key={ch}>
                                {channels[ch] ?? ch}: сегодня {r.used_today}/{r.daily}
                                {r.wait > 0 ? ` · через ${r.wait} с` : ''}
                            </li>
                        ))}
                    </ul>
                ) : null}
            </Panel>

            <Panel
                title="Последние тестовые сообщения"
                action={
                    <Button type="button" size="sm" variant="outline" onClick={() => router.reload({ only: ['messages'] })}>
                        Обновить
                    </Button>
                }
            >
                {messages.length === 0 ? (
                    <p className="text-muted text-sm">Пока нет тестовых отправок.</p>
                ) : (
                    <Table headers={['Канал', 'Получатель', 'Текст', 'Статус', 'Время']}>
                        {messages.map((m) => (
                            <tr key={m.id}>
                                <td>
                                    {m.direction === 'in' ? '← ' : ''}
                                    {channels[m.channel] ?? m.channel}
                                </td>
                                <td>{m.recipient ?? '—'}</td>
                                <td>{(m.text ?? '').slice(0, 80)}</td>
                                <td>{m.error ? `${m.status}: ${m.error}` : m.status}</td>
                                <td>{m.created_at ?? '—'}</td>
                            </tr>
                        ))}
                    </Table>
                )}
            </Panel>
        </div>
    );
}
