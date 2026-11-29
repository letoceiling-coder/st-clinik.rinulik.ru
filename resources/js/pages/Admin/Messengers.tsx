import { Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { PageHead, Panel, Table } from '@/components/Dash';
import { Button, LinkButton } from '@/components/ui/Button';
import { Alert, Badge } from '@/components/ui/Misc';

type AccountRow = {
    id?: string;
    service?: string;
    label?: string;
    name?: string;
    status?: string;
    limits?: { dailyLimit?: number; sentToday?: number; dailyMessages?: number };
};

type WebhookInfo = {
    url?: string;
    enabled?: boolean;
    events?: string[];
    stats?: { pending?: number; failed?: number; delivered24h?: number; lastError?: string | null };
} | null;

export default function Messengers({
    configured,
    error,
    accounts,
    max_profiles,
    vk_profiles,
    webhook,
    webhook_secret_saved,
    webhook_url,
    rate_status,
}: {
    configured: boolean;
    error: string | null;
    accounts: AccountRow[];
    max_profiles: AccountRow[];
    vk_profiles: AccountRow[];
    webhook: WebhookInfo;
    webhook_secret_saved: boolean;
    webhook_url: string;
    rate_status: Record<string, Record<string, { wait: number; used_today: number; daily: number }>>;
}) {
    const [busy, setBusy] = useState<string | null>(null);

    const post = (url: string, key: string) => {
        setBusy(key);
        router.post(url, {}, { preserveScroll: true, onFinish: () => setBusy(null) });
    };

    const statusTone = (status?: string) => {
        if (!status) return undefined;
        if (['authorized', 'connected', 'online'].includes(status)) return 'success' as const;
        if (['disconnected', 'revoked'].includes(status)) return 'danger' as const;
        return 'warning' as const;
    };

    const limitsLine = (row: AccountRow) => {
        const lim = row.limits;
        if (!lim) return null;
        const daily = lim.dailyLimit ?? lim.dailyMessages;
        const sent = lim.sentToday;
        if (daily == null && sent == null) return null;
        return (
            <span className="text-xs text-muted">
                Сегодня: {sent ?? 0}
                {daily != null ? ` / ${daily}` : ''}
            </span>
        );
    };

    return (
        <div className="stack-lg">
            <PageHead
                title="Мессенджеры парсера"
                text={
                    <Link href="/admin/integrations" className="text-sm">
                        ← Интеграции
                    </Link>
                }
                action={
                    <LinkButton href="/admin/offers/test-send" variant="outline" icon="mail" size="sm">
                        Тест отправки КП
                    </LinkButton>
                }
            />

            {error ? <Alert tone="warning">{error}</Alert> : null}
            {!configured ? <Alert tone="info">Заполните интеграцию «Парсер организаций» (URL и API-ключ).</Alert> : null}

            <Panel title="Подключённые аккаунты">
                {accounts.length === 0 ? (
                    <p className="text-muted text-sm">Аккаунты не найдены или парсер недоступен.</p>
                ) : (
                    <ul className="stack text-sm">
                        {accounts.map((row, i) => (
                            <li key={row.id ?? i} className="row row--between row--wrap">
                                <span>
                                    <b>{row.label ?? row.name ?? row.id ?? '—'}</b>{' '}
                                    <span className="text-muted">{row.service ?? ''}</span>
                                </span>
                                <Badge tone={statusTone(row.status)}>{row.status ?? '—'}</Badge>
                            </li>
                        ))}
                    </ul>
                )}
            </Panel>

            <Panel title="Лимиты отправки (кэш)">
                <Table headers={['Вид', 'Канал', 'Сегодня', 'Лимит', 'Пауза, с']}>
                    {Object.entries(rate_status ?? {}).flatMap(([kind, channels]) =>
                        Object.entries(channels ?? {}).map(([ch, r]) => (
                            <tr key={`${kind}-${ch}`}>
                                <td>{kind === 'send' ? 'отправка' : 'проверка номеров'}</td>
                                <td>{ch}</td>
                                <td>{r.used_today}</td>
                                <td>{r.daily}</td>
                                <td>{r.wait > 0 ? r.wait : '—'}</td>
                            </tr>
                        )),
                    )}
                </Table>
            </Panel>

            <Panel title="Лимиты MAX / VK">
                <div className="stack">
                    {max_profiles.map((row) => (
                        <div key={row.id} className="row row--between row--wrap text-sm">
                            <span>
                                MAX: {row.label ?? row.id}
                            </span>
                            {limitsLine(row)}
                        </div>
                    ))}
                    {vk_profiles.map((row) => (
                        <div key={row.id} className="row row--between row--wrap text-sm">
                            <span>VK: {row.label ?? row.id}</span>
                            {limitsLine(row)}
                        </div>
                    ))}
                    {max_profiles.length === 0 && vk_profiles.length === 0 ? <p className="text-muted text-sm">Нет профилей или данные недоступны.</p> : null}
                </div>
            </Panel>

            <Panel title="Вебхук ответов">
                <dl className="stack text-sm">
                    <div>
                        <dt className="text-muted">URL на стороне парсера</dt>
                        <dd>{webhook?.url ?? '—'}</dd>
                    </div>
                    <div>
                        <dt className="text-muted">Наш URL</dt>
                        <dd>
                            <code>{webhook_url}</code>
                        </dd>
                    </div>
                    <div>
                        <dt className="text-muted">Включён</dt>
                        <dd>{webhook?.enabled ? 'да' : 'нет'}</dd>
                    </div>
                    <div>
                        <dt className="text-muted">Секрет сохранён</dt>
                        <dd>{webhook_secret_saved ? 'да' : 'нет'}</dd>
                    </div>
                    {webhook?.stats ? (
                        <div>
                            <dt className="text-muted">Статистика 24 ч</dt>
                            <dd>
                                доставлено {webhook.stats.delivered24h ?? 0}, в очереди {webhook.stats.pending ?? 0}, ошибок {webhook.stats.failed ?? 0}
                                {webhook.stats.lastError ? ` · ${webhook.stats.lastError}` : ''}
                            </dd>
                        </div>
                    ) : null}
                </dl>
                <div className="row row--wrap">
                    <Button size="sm" variant="outline" disabled={!configured} loading={busy === 'connect'} onClick={() => post('/admin/integrations/messengers/connect-link', 'connect')}>
                        Ссылка для подключения аккаунта
                    </Button>
                    <Button size="sm" disabled={!configured} loading={busy === 'enable'} onClick={() => post('/admin/integrations/messengers/enable-webhook', 'enable')}>
                        Включить приём ответов
                    </Button>
                    <Button size="sm" variant="outline" disabled={!configured} loading={busy === 'test'} onClick={() => post('/admin/integrations/messengers/test-webhook', 'test')}>
                        Проверить вебхук
                    </Button>
                </div>
            </Panel>
        </div>
    );
}
