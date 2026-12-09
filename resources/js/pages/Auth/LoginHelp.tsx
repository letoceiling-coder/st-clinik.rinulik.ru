import { Link, useForm, usePage } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { Button } from '@/components/ui/Button';
import { Check, TextArea, TextField } from '@/components/ui/Fields';
import { PersonalDataConsentLabel } from '@/components/ui/PersonalDataConsentLabel';
import { Alert } from '@/components/ui/Misc';
import type { SharedProps } from '@/lib/types';

/** «Не получается войти»: обращение в поддержку. Ссылку для входа поддержка отправит в подтверждённый канал клиники. */
export default function LoginHelp() {
    const { flash } = usePage<SharedProps>().props;
    const form = useForm({ name: '', clinic: '', contact: '', message: '', consent: false, website: '' });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post('/login-help', { preserveScroll: true, onSuccess: () => form.reset() });
    };

    return (
        <form onSubmit={submit} className="auth-card card card--shadow stack" noValidate>
            <div>
                <h1 className="auth-card__title">Не получается войти</h1>
                <p className="text-muted">Напишите, какую клинику вы подключали и как с вами связаться. Поддержка найдёт аккаунт и пришлёт ссылку для входа в подтверждённый канал клиники.</p>
            </div>
            {flash?.success ? <Alert tone="success">{flash.success}</Alert> : null}
            <TextField label="Имя" autoComplete="name" required value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} error={form.errors.name} />
            <TextField label="Клиника" value={form.data.clinic} onChange={(e) => form.setData('clinic', e.target.value)} error={form.errors.clinic} hint="Название и адрес, если клиник несколько." />
            <TextField label="Телефон или e-mail для связи" autoComplete="email" required value={form.data.contact} onChange={(e) => form.setData('contact', e.target.value)} error={form.errors.contact} hint="Лучше тот, что указан в кабинете или на который приходили сообщения от МирКлиник." />
            <TextArea label="Что случилось" rows={4} value={form.data.message} onChange={(e) => form.setData('message', e.target.value)} error={form.errors.message} />
            <Check checked={form.data.consent} onChange={(e) => form.setData('consent', e.target.checked)} error={form.errors.consent} label={<PersonalDataConsentLabel />} />
            <input type="text" name="website" value={form.data.website} onChange={(e) => form.setData('website', e.target.value)} className="visually-hidden" tabIndex={-1} autoComplete="off" />
            <Button type="submit" block size="lg" loading={form.processing}>
                Отправить в поддержку
            </Button>
            <p className="text-sm text-center">
                <Link href="/login" className="link">
                    Вернуться ко входу
                </Link>
            </p>
        </form>
    );
}
