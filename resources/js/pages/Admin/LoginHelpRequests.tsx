import { Link, router } from '@inertiajs/react';
import { PageHead, PagerSafe } from '@/components/Dash';
import { Button } from '@/components/ui/Button';
import type { Paginated } from '@/lib/types';

interface Row {
    id: number;
    name: string;
    clinic: string | null;
    contact: string;
    message: string | null;
    user: { id: number; name: string; email: string } | null;
    resolved_at: string | null;
    created_at: string | null;
}

export default function LoginHelpRequests({ requests }: { requests: Paginated<Row> }) {
    return (
        <div className="stack-lg">
            <PageHead title="Не получается войти" text="Найдите аккаунт и отправьте ссылку восстановления из карточки пользователя — только в подтверждённый канал." />
            {requests.data.length === 0 ? <p className="text-muted">Обращений нет.</p> : null}
            {requests.data.map((row) => (
                <article key={row.id} className="card stack">
                    <div className="row row--spread row--wrap">
                        <b>№{row.id}</b>
                        <span className="text-sm text-muted">{row.created_at}</span>
                    </div>
                    <p className="text-sm">
                        {row.name} · {row.contact}
                        {row.clinic ? ` · ${row.clinic}` : ''}
                    </p>
                    {row.message ? <p className="complaint-card__comment">{row.message}</p> : null}
                    <p className="text-sm">
                        {row.user ? (
                            <Link href={`/admin/users/${row.user.id}`} className="link">
                                Аккаунт: {row.user.name} ({row.user.email}) → отправить ссылку
                            </Link>
                        ) : (
                            <span className="text-muted">Аккаунт по контакту не найден — найдите его в разделе «Пользователи».</span>
                        )}
                    </p>
                    {row.resolved_at ? (
                        <p className="text-sm text-success">Обработано {row.resolved_at}</p>
                    ) : (
                        <div className="card-actions">
                            <Button size="sm" variant="secondary" onClick={() => router.post(`/admin/login-help/${row.id}/resolve`, {}, { preserveScroll: true })}>
                                Отметить обработанным
                            </Button>
                        </div>
                    )}
                </article>
            ))}
            <PagerSafe page={requests} />
        </div>
    );
}
