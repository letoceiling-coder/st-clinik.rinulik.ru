import { router } from '@inertiajs/react';
import { PageHead, PagerSafe } from '@/components/Dash';
import { Button } from '@/components/ui/Button';
import type { Paginated } from '@/lib/types';

interface Row {
    id: number;
    name: string;
    contact: string;
    kind: string;
    message: string;
    resolved: boolean;
    resolved_at: string | null;
    created_at: string | null;
}

export default function PrivacyRequests({ requests }: { requests: Paginated<Row> }) {
    const resolve = (id: number) => {
        router.post(`/admin/privacy-requests/${id}/resolve`);
    };

    return (
        <div className="stack-lg">
            <PageHead title="Обращения о персональных данных" />
            {requests.data.map((row) => (
                <article key={row.id} className="card stack">
                    <div className="row row--spread row--wrap">
                        <b>№{row.id}</b>
                        <span className="text-sm text-muted">{row.created_at}</span>
                    </div>
                    <p className="text-sm">
                        <b>{row.kind}</b> · {row.name} · {row.contact}
                    </p>
                    <p className="complaint-card__comment">{row.message}</p>
                    {row.resolved ? (
                        <p className="text-sm text-success">Обработано {row.resolved_at}</p>
                    ) : (
                        <div className="card-actions">
                            <Button size="sm" block onClick={() => resolve(row.id)}>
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