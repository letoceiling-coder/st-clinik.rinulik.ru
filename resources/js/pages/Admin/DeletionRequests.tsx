import { useForm } from '@inertiajs/react';
import { PageHead, Panel, Table } from '@/components/Dash';
import { Button, LinkButton } from '@/components/ui/Button';
import { Badge } from '@/components/ui/Misc';
import { confirmDialog } from '@/lib/dialog';

type Row = {
    id: number;
    at: string | null;
    clinic: { id?: number; name: string; status?: string };
    source: string;
    status: string;
    comment: string | null;
    execute_after: string | null;
    result: string | null;
    ownerless: boolean;
    offer_code: string | null;
};

export default function DeletionRequests({ requests, statuses }: { requests: Row[]; statuses: Record<string, string> }) {
    const form = useForm({});

    const execute = async (row: Row) => {
        if (!row.ownerless || row.status !== 'pending') {
            return;
        }
        const confirmed = await confirmDialog({
            title: 'Удалить клинику сейчас?',
            message: `«${row.clinic.name}»: карточка, контакты и КП удалятся без возможности восстановления. Если у клиники есть записи, отзывы или платежи, она останется скрытой.`,
            confirmLabel: 'Удалить',
            danger: true,
        });
        if (!confirmed) {
            return;
        }
        form.post(`/admin/offers/deletions/${row.id}/execute`, { preserveScroll: true });
    };

    const reject = (row: Row) => {
        form.post(`/admin/offers/deletions/${row.id}/reject`, { preserveScroll: true });
    };

    const tone = (status: string): 'warning' | 'success' | 'info' | undefined =>
        status === 'pending' ? 'warning' : status === 'done' ? 'success' : status === 'kept' ? 'info' : undefined;

    return (
        <div className="stack-lg">
            <PageHead
                title="Отказы и удаления"
                text="Запросы на отказ от сообщений и удаление карточек из каталога."
                action={
                    <LinkButton href="/admin/offers" variant="outline" icon="chevron-left">
                        К КП
                    </LinkButton>
                }
            />
            <Panel>
                {requests.length === 0 ? (
                    <p className="text-sm text-muted">Запросов пока нет.</p>
                ) : (
                    <Table headers={['Дата', 'Клиника', 'Источник', 'Статус', 'Комментарий', 'Выполнить', 'Результат', '']}>
                        {requests.map((r) => (
                            <tr key={r.id}>
                                <td>{r.at ?? '—'}</td>
                                <td>{r.clinic.name}</td>
                                <td>{r.source}</td>
                                <td>
                                    <Badge tone={tone(r.status)}>{statuses[r.status] ?? r.status}</Badge>
                                </td>
                                <td>{(r.comment ?? '').slice(0, 80)}</td>
                                <td>{r.execute_after ?? '—'}</td>
                                <td>{r.result ?? '—'}</td>
                                <td className="row row--wrap" style={{ gap: 8 }}>
                                    {r.ownerless && r.status === 'pending' ? (
                                        <Button size="sm" loading={form.processing} onClick={() => void execute(r)}>
                                            Удалить сейчас
                                        </Button>
                                    ) : null}
                                    {r.status === 'pending' ? (
                                        <Button size="sm" variant="ghost" loading={form.processing} onClick={() => reject(r)}>
                                            Отклонить
                                        </Button>
                                    ) : null}
                                </td>
                            </tr>
                        ))}
                    </Table>
                )}
            </Panel>
        </div>
    );
}
