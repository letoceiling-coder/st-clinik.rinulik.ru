import { router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { Panel, Table } from '@/components/Dash';
import Icon from '@/components/Icon';
import { AnchorButton, Button } from '@/components/ui/Button';
import { PhoneField, TextArea, TextField } from '@/components/ui/Fields';
import { Alert, Badge } from '@/components/ui/Misc';
import { confirmDialog } from '@/lib/dialog';

export interface DispatchChannel {
    key: string;
    label: string;
    mode: 'auto' | 'manual' | 'messenger';
    available: boolean;
    reason: string | null;
    contact: string | null;
    link: string | null;
    last: { status: string; at: string | null } | null;
    check: { status: string; note: string | null } | null;
    rate: { wait: number; used_today: number; daily: number } | null;
}

type PhoneCheckRow = {
    phone: string;
    telegram: boolean | string | null;
    max: boolean | string | null;
    note: string | null;
};

function presenceLabel(value: boolean | string | null): string {
    if (value === true) return 'да';
    if (value === false) return 'нет';
    if (value === 'error') return 'ошибка';
    if (value === null) return '—';
    return String(value);
}

const CHECK_LABELS: Record<string, string> = {
    ok: 'проверен',
    unchecked: 'не проверен',
    not_found: 'не найден',
    service: 'служебный',
    bot: 'бот',
    invalid: 'неверный формат',
};

const CHECK_TONE: Record<string, 'success' | 'warning' | 'danger' | 'info' | undefined> = {
    ok: 'success',
    unchecked: 'warning',
    not_found: 'danger',
    service: 'danger',
    bot: 'danger',
    invalid: 'danger',
};

const VERIFY_CHANNELS = ['telegram', 'max', 'vk', 'email'];

function xsrfToken(): string {
    const match = document.cookie.match(/XSRF-TOKEN=([^;]+)/);

    return match ? decodeURIComponent(match[1]) : '';
}

/** Дополнительный текст об акциях и спецпредложениях + подсказка ИИ (принимается вручную). */
export function ExtraPanel({ offerId, extra, disabled }: { offerId: number; extra: { text: string; max: number; ai_available: boolean }; disabled: boolean }) {
    const form = useForm({ extra_note: extra.text });
    const [suggestion, setSuggestion] = useState<string | null>(null);
    const [aiError, setAiError] = useState<string | null>(null);
    const [aiLoading, setAiLoading] = useState(false);

    const improve = async () => {
        setAiLoading(true);
        setAiError(null);
        try {
            const response = await fetch(`/admin/offers/${offerId}/improve`, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': xsrfToken() },
                body: JSON.stringify({ text: form.data.extra_note }),
            });
            const json = (await response.json()) as { text?: string; message?: string };
            if (!response.ok || !json.text) {
                throw new Error(json.message ?? 'Не удалось получить вариант от ИИ.');
            }
            setSuggestion(json.text);
        } catch (e) {
            setAiError(e instanceof Error ? e.message : 'Не удалось получить вариант от ИИ.');
        } finally {
            setAiLoading(false);
        }
    };

    return (
        <Panel title="Дополнительное предложение">
            <form
                className="stack"
                onSubmit={(e) => {
                    e.preventDefault();
                    form.put(`/admin/offers/${offerId}/extra`, { preserveScroll: true });
                }}
            >
                <p className="text-sm text-muted">
                    Акции, бонусы, особые условия для этой клиники. Текст появится отдельным блоком на странице КП и подставится в письмо вместо {'{extra}'}.
                </p>
                <TextArea
                    label="Текст предложения"
                    rows={4}
                    maxLength={extra.max}
                    value={form.data.extra_note}
                    onChange={(e) => form.setData('extra_note', e.target.value)}
                    error={form.errors.extra_note}
                    placeholder="Например: при подключении до 30 ноября — 3 месяца тарифа «Профи» по цене двух и бесплатное оформление карточки."
                    disabled={disabled}
                />
                {aiError ? <Alert tone="warning">{aiError}</Alert> : null}
                {suggestion !== null ? (
                    <div className="offer-ai-suggestion">
                        <span className="offer-ai-suggestion__label">
                            <Icon name="sparkle" size={16} /> Вариант от ИИ — проверьте факты перед сохранением
                        </span>
                        <p>{suggestion}</p>
                        <div className="row row--wrap">
                            <Button
                                type="button"
                                size="sm"
                                onClick={() => {
                                    form.setData('extra_note', suggestion);
                                    setSuggestion(null);
                                }}
                            >
                                Подставить
                            </Button>
                            <Button type="button" size="sm" variant="ghost" onClick={() => setSuggestion(null)}>
                                Отклонить
                            </Button>
                        </div>
                    </div>
                ) : null}
                <div className="row row--wrap">
                    <Button type="submit" loading={form.processing} disabled={disabled}>
                        Сохранить в КП
                    </Button>
                    {extra.ai_available ? (
                        <Button type="button" variant="outline" icon="sparkle" loading={aiLoading} disabled={disabled || form.data.extra_note.trim() === ''} onClick={improve}>
                            Улучшить с ИИ
                        </Button>
                    ) : (
                        <span className="text-xs text-muted">ИИ недоступен: добавьте ключ OpenRouter в Интеграциях.</span>
                    )}
                </div>
            </form>
        </Panel>
    );
}

/** Отправка КП одному получателю: показываются только каналы с подключённой интеграцией. */
export function DispatchPanel({
    offerId,
    channels,
    statuses,
    disabled,
    phoneCheckSummary,
}: {
    offerId: number;
    channels: DispatchChannel[];
    statuses: Record<string, string>;
    disabled: boolean;
    phoneCheckSummary?: PhoneCheckRow[] | null;
}) {
    const [contacts, setContacts] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState<string | null>(null);

    const send = async (channel: DispatchChannel) => {
        const confirmed = await confirmDialog(
            channel.mode === 'auto' || channel.mode === 'messenger'
                ? { title: `Отправить КП: ${channel.label}?`, confirmLabel: 'Отправить' }
                : { title: 'Отметить отправку вручную?', message: `Канал: ${channel.label}.`, confirmLabel: 'Отметить' },
        );
        if (!confirmed) {
            return;
        }
        setBusy(channel.key);
        router.post(
            `/admin/offers/${offerId}/send`,
            { channel: channel.key, contact: contacts[channel.key] ?? '' },
            { preserveScroll: true, onFinish: () => setBusy(null) },
        );
    };

    const verify = (channel: DispatchChannel) => {
        setBusy(`check-${channel.key}`);
        router.post(
            `/admin/offers/${offerId}/check-contact`,
            { channel: channel.key, contact: contacts[channel.key] ?? '' },
            { preserveScroll: true, onFinish: () => setBusy(null) },
        );
    };

    const checkPhones = () => {
        setBusy('check-phones');
        router.post(`/admin/offers/${offerId}/check-phones`, {}, { preserveScroll: true, onFinish: () => setBusy(null) });
    };

    const introMessenger =
        'Email, SMS и мессенджеры (Telegram, MAX, VK) отправляются системой. WhatsApp и звонок — вручную: откроется готовый текст, после отправки отметьте её здесь.';
    const introManual = 'Email и SMS отправляются автоматически. Для мессенджеров и звонка откроется готовый текст — после отправки отметьте её здесь.';
    const hasMessenger = channels.some((c) => c.mode === 'messenger');

    return (
        <Panel title="Отправка КП">
            {disabled ? <Alert tone="warning">КП отозвано или истекло — отправка недоступна.</Alert> : null}
            <p className="text-sm text-muted">{hasMessenger ? introMessenger : introManual}</p>
            {hasMessenger && !disabled ? (
                <div className="row row--wrap offer-dispatch__phone-check">
                    <Button size="sm" variant="outline" loading={busy === 'check-phones'} onClick={checkPhones}>
                        Проверить номера в MAX и Telegram
                    </Button>
                </div>
            ) : null}
            {phoneCheckSummary ? (
                (() => {
                    // В MAX и Telegram бывают только мобильные номера: городские не показываем и не проверяем.
                    const mobile = phoneCheckSummary.filter((r) => /^\+79\d{9}$/.test(r.phone));
                    const skipped = phoneCheckSummary.length - mobile.length;

                    return (
                        <div className="stack">
                            {mobile.length > 0 ? (
                                <Table headers={['Мобильный номер', 'Telegram', 'MAX', 'Примечание']}>
                                    {mobile.map((r) => (
                                        <tr key={r.phone}>
                                            <td>{r.phone}</td>
                                            <td>{presenceLabel(r.telegram)}</td>
                                            <td>{presenceLabel(r.max)}</td>
                                            <td>{r.note ?? '—'}</td>
                                        </tr>
                                    ))}
                                </Table>
                            ) : (
                                <p className="text-sm text-muted">У клиники нет мобильных номеров — в MAX и Telegram искать нечего.</p>
                            )}
                            {skipped > 0 ? <p className="text-xs text-muted">Городские номера пропущены: {skipped}.</p> : null}
                        </div>
                    );
                })()
            ) : null}
            <div className="offer-dispatch">
                {channels.map((c) => {
                    const needsContact =
                        c.reason === 'Нет подходящего контакта в карточке.' ||
                        c.reason === 'Нет контакта для отправки' ||
                        (c.reason ?? '').startsWith('Контакт не прошёл проверку');
                    const blocked = !c.available && !needsContact;
                    const contactValue = contacts[c.key] ?? c.contact ?? '';
                    const canVerify = VERIFY_CHANNELS.includes(c.key) && contactValue.trim() !== '' && !disabled;

                    return (
                        <div key={c.key} className={`offer-dispatch__item card${blocked ? ' is-off' : ''}`}>
                            <div className="row row--between">
                                <b>{c.label}</b>
                                <Badge tone={c.mode === 'auto' ? 'info' : c.mode === 'messenger' ? 'success' : undefined}>
                                    {c.mode === 'auto' ? 'авто' : c.mode === 'messenger' ? 'мессенджер' : 'вручную'}
                                </Badge>
                            </div>
                            {c.contact ? <span className="offer-dispatch__contact text-sm text-muted">{c.contact}</span> : null}
                            {c.check ? (
                                <span title={c.check.note ?? undefined}>
                                    <Badge tone={CHECK_TONE[c.check.status]}>{CHECK_LABELS[c.check.status] ?? c.check.status}</Badge>
                                </span>
                            ) : null}
                            {c.reason ? <span className="text-xs text-muted">{c.reason}</span> : null}
                            {needsContact && !disabled ? (
                                c.key === 'email' ? (
                                    <TextField
                                        aria-label={`Контакт для канала ${c.label}`}
                                        placeholder="email@clinic.ru"
                                        type="email"
                                        value={contacts[c.key] ?? ''}
                                        onChange={(e) => setContacts((prev) => ({ ...prev, [c.key]: e.target.value }))}
                                    />
                                ) : c.key === 'max' || c.key === 'sms' ? (
                                    <PhoneField
                                        aria-label={`Номер для канала ${c.label}`}
                                        autoComplete="off"
                                        value={contacts[c.key] ?? ''}
                                        onChange={(e) => setContacts((prev) => ({ ...prev, [c.key]: e.target.value }))}
                                    />
                                ) : (
                                    <TextField
                                        aria-label={`Контакт для канала ${c.label}`}
                                        placeholder="@ник, t.me, vk.com или телефон"
                                        value={contacts[c.key] ?? ''}
                                        onChange={(e) => setContacts((prev) => ({ ...prev, [c.key]: e.target.value }))}
                                    />
                                )
                            ) : null}
                            {c.mode === 'messenger' ? <p className="text-xs text-muted">Ответы придут сюда автоматически.</p> : null}
                            {c.rate && c.mode === 'messenger' ? (
                                <p className="text-xs text-muted offer-dispatch__rate">
                                    Сегодня {c.rate.used_today} из {c.rate.daily}
                                    {c.rate.wait > 0 ? ` · следующая через ${c.rate.wait} с` : ''}
                                </p>
                            ) : null}
                            {c.mode === 'manual' && (c.key === 'whatsapp' || c.key === 'phone') ? (
                                <p className="text-xs text-muted">Откроется готовый текст — отправьте сами и отметьте здесь.</p>
                            ) : null}
                            {c.last ? (
                                <span className="text-xs text-muted">
                                    Последняя: {statuses[c.last.status] ?? c.last.status}
                                    {c.last.at ? `, ${c.last.at}` : ''}
                                </span>
                            ) : null}
                            <div className="offer-dispatch__actions row row--wrap">
                                {c.link && !disabled ? (
                                    <AnchorButton href={c.link} target="_blank" rel="noopener" size="sm" variant="outline" icon="external">
                                        {c.key === 'phone' ? 'Позвонить' : 'Открыть'}
                                    </AnchorButton>
                                ) : null}
                                {canVerify ? (
                                    <Button size="sm" variant="outline" loading={busy === `check-${c.key}`} onClick={() => verify(c)}>
                                        Проверить
                                    </Button>
                                ) : null}
                                <Button size="sm" className="offer-dispatch__send" disabled={disabled || blocked || (needsContact && !(contacts[c.key] ?? '').trim())} loading={busy === c.key} onClick={() => send(c)}>
                                    {c.mode === 'auto' ? 'Отправить' : c.mode === 'messenger' ? `Отправить через ${c.label}` : 'Отметить отправку'}
                                </Button>
                            </div>
                        </div>
                    );
                })}
            </div>
        </Panel>
    );
}
