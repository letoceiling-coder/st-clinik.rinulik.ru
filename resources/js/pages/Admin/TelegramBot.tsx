import { Link, router } from '@inertiajs/react';
import { PageHead } from '@/components/Dash';
import { Button } from '@/components/ui/Button';

interface Row {
    id: number;
    name: string | null;
    username: string | null;
    status: 'pending' | 'approved' | 'rejected' | 'revoked';
    requested_at: string;
    decided_at: string | null;
    decided_by: string | null;
}

const LABELS: Record<Row['status'], string> = {
    pending: 'Ждёт решения',
    approved: 'Доступ есть',
    rejected: 'Отклонена',
    revoked: 'Доступ отозван',
};

export default function TelegramBot({ configured, bot_username, requests }: { configured: boolean; bot_username: string; requests: Row[] }) {
    const decide = (id: number, status: Row['status']) => router.post(`/admin/telegram-bot/${id}`, { status }, { preserveScroll: true });

    return (
        <div className="stack-lg">
            <PageHead title="Бот уведомлений" text="Уведомления и ссылки подключения получают только одобренные здесь люди." />
            {configured ? (
                <p className="text-sm">
                    Чтобы подать заявку, откройте бота {bot_username ? <b>@{bot_username}</b> : null} и отправьте /auth_admin.
                </p>
            ) : (
                <p className="text-sm">
                    Токен бота не задан. Добавьте его в разделе{' '}
                    <Link href="/admin/integrations" className="link">
                        «Интеграции»
                    </Link>{' '}
                    и нажмите «Проверить подключение».
                </p>
            )}
            {requests.length === 0 ? <p className="text-muted">Заявок нет.</p> : null}
            {requests.map((row) => (
                <article key={row.id} className="card stack">
                    <div className="row row--spread row--wrap">
                        <b>
                            {row.name ?? 'Без имени'}
                            {row.username ? ` · @${row.username}` : ''}
                        </b>
                        <span className="text-sm text-muted">{row.requested_at}</span>
                    </div>
                    <p className="text-sm">
                        {LABELS[row.status]}
                        {row.decided_at ? ` · ${row.decided_at}` : ''}
                        {row.decided_by ? ` · ${row.decided_by}` : ''}
                    </p>
                    {row.status === 'pending' ? (
                        <div className="card-actions">
                            <Button size="sm" onClick={() => decide(row.id, 'approved')}>
                                Одобрить
                            </Button>
                            <Button size="sm" variant="secondary" onClick={() => decide(row.id, 'rejected')}>
                                Отклонить
                            </Button>
                        </div>
                    ) : null}
                    {row.status === 'approved' ? (
                        <div className="card-actions">
                            <Button size="sm" variant="secondary" onClick={() => decide(row.id, 'revoked')}>
                                Отозвать доступ
                            </Button>
                        </div>
                    ) : null}
                </article>
            ))}
        </div>
    );
}
