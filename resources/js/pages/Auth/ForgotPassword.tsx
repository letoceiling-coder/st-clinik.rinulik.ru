import { Link, useForm, usePage } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { Button } from '@/components/ui/Button';
import { TextField } from '@/components/ui/Fields';
import { Alert } from '@/components/ui/Misc';
import type { SharedProps } from '@/lib/types';

export default function ForgotPassword() {
    const { flash } = usePage<SharedProps>().props;
    const form = useForm({ login: '' });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post('/forgot-password', { preserveScroll: true });
    };

    return (
        <form onSubmit={submit} className="auth-card card card--shadow stack" noValidate>
            <div>
                <h1 className="auth-card__title">Забыли пароль?</h1>
                <p className="text-muted">Укажите e-mail или телефон клиники. По e-mail пришлём письмо, по телефону — одноразовую ссылку в Telegram, WhatsApp или MAX.</p>
            </div>
            {flash?.success ? <Alert tone="success">{flash.success}</Alert> : null}
            <TextField label="E-mail или телефон" autoComplete="username" required value={form.data.login} onChange={(e) => form.setData('login', e.target.value)} error={form.errors.login} hint="Ссылка действует 60 минут и срабатывает один раз." />
            <Button type="submit" block size="lg" loading={form.processing}>
                Отправить ссылку
            </Button>
            <p className="text-sm text-muted">Если к аккаунту привязан VK ID, MAX или Яндекс ID, можно войти через них без пароля.</p>
            <p className="text-sm text-center">
                <Link href="/login-help" className="link">
                    Не получается войти? Напишите в поддержку
                </Link>
            </p>
            <p className="text-sm text-center">
                <Link href="/login" className="link">
                    Вернуться ко входу
                </Link>
            </p>
        </form>
    );
}
