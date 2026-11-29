import { router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { Button } from '@/components/ui/Button';
import { Alert } from '@/components/ui/Misc';
import { Check, TextArea, TextField } from '@/components/ui/Fields';

export default function OfferStop({
    code,
    clinic_name,
    done,
    action,
}: {
    code: string;
    clinic_name: string;
    done?: boolean;
    action?: string;
}) {
    const stopForm = useForm({ action: 'stop' });
    const deleteForm = useForm({ action: 'delete', confirm: false, comment: '', reply_contact: '' });
    const [mode, setMode] = useState<'choose' | 'delete'>(done ? 'choose' : 'choose');

    if (done) {
        return (
            <div className="container offer-unsubscribe">
                <div className="card stack">
                    <h1 className="offer-section-title">{action === 'delete' ? 'Запрос принят' : 'Готово'}</h1>
                    <Alert tone="success" icon="check-circle">
                        {action === 'delete'
                            ? 'Мы обработаем запрос на удаление данных клиники.'
                            : 'Этой клинике больше не будут приходить сообщения от МирКлиник.'}
                    </Alert>
                </div>
            </div>
        );
    }

    return (
        <div className="container offer-unsubscribe">
            <div className="card stack">
                <h1 className="offer-section-title">«{clinic_name}»</h1>
                <p>Вы открыли эту страницу по персональной ссылке. Выберите, что сделать:</p>
                <ul className="stack text-sm">
                    <li>
                        <b>Больше не писать</b> — мы прекратим сообщения на все контакты этой клиники.
                    </li>
                    <li>
                        <b>Удалить клинику из каталога</b> — карточка сразу скрывается с сайта, данные удаляются в течение 30 дней. Мы
                        сохраняем только обезличенную отметку, чтобы не добавить клинику повторно.
                    </li>
                </ul>

                {mode === 'choose' ? (
                    <div className="stack">
                        <Button
                            loading={stopForm.processing}
                            onClick={() => stopForm.post(`/o/${code}/stop`, { preserveScroll: true })}
                        >
                            Больше не писать
                        </Button>
                        <Button type="button" variant="outline" onClick={() => setMode('delete')}>
                            Удалить клинику из каталога
                        </Button>
                    </div>
                ) : (
                    <form
                        className="stack"
                        onSubmit={(e) => {
                            e.preventDefault();
                            deleteForm.post(`/o/${code}/delete`, { preserveScroll: true });
                        }}
                    >
                        <Check
                            label="Подтверждаю, что представляю клинику и прошу удалить её данные"
                            checked={deleteForm.data.confirm}
                            onChange={(e) => deleteForm.setData('confirm', e.target.checked)}
                            error={deleteForm.errors.confirm}
                        />
                        <TextArea
                            label="Комментарий (необязательно)"
                            rows={3}
                            value={deleteForm.data.comment}
                            onChange={(e) => deleteForm.setData('comment', e.target.value)}
                            error={deleteForm.errors.comment}
                        />
                        <TextField
                            label="Контакт для ответа (необязательно)"
                            value={deleteForm.data.reply_contact}
                            onChange={(e) => deleteForm.setData('reply_contact', e.target.value)}
                            error={deleteForm.errors.reply_contact}
                        />
                        <div className="row row--wrap" style={{ gap: 8 }}>
                            <Button type="submit" variant="danger" loading={deleteForm.processing}>
                                Отправить запрос на удаление
                            </Button>
                            <Button type="button" variant="ghost" onClick={() => setMode('choose')}>
                                Назад
                            </Button>
                        </div>
                    </form>
                )}
            </div>
        </div>
    );
}
