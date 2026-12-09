import { Link, useForm } from '@inertiajs/react';
import { useEffect, useState, type FormEvent } from 'react';
import { SocialOAuthButtons } from '@/components/auth/SocialOAuthButtons';
import { Kpis, PageHead, StatusBadge } from '@/components/Dash';
import ProfileWizard, { type CompletenessItem } from '@/components/ProfileWizard';
import { Button, LinkButton } from '@/components/ui/Button';
import { TextField } from '@/components/ui/Fields';
import { Alert, EmptyState } from '@/components/ui/Misc';
import type { CabinetProps } from '@/layouts/CabinetLayout';

export default function Dashboard({
    completeness,
    kpi,
    moderation,
    recent_leads,
    subscription,
    cabinet,
    login_setup = null,
}: {
    cabinet?: CabinetProps;
    login_setup?: LoginSetup | null;
    completeness: { percent: number; items?: CompletenessItem[] };
    kpi: {
        leads_30d: number;
        leads_new: number;
        views: number;
        rating: number;
        reviews: number;
        unanswered: number;
        appointments_upcoming: number;
        appointments_today: number;
        active_promotions: number;
    };
    moderation: { clinic: string; clinic_note: string | null; doctors_pending: number; photos_pending: number; documents_pending: number; documents_rejected: number };
    recent_leads: { id: number; name: string; phone: string; status: string; status_label: string; service: string | null; created_at: string | null }[];
    subscription: { tariff: string; ends_at: string; days_left: number } | null;
}) {
    const percent = completeness.percent ?? 0;
    const canSeeLeads = !cabinet?.abilities || cabinet.abilities.includes('manage_operations');
    return (
        <div className="stack-lg">
            <PageHead title="Обзор филиала" text="Полнота профиля влияет на выдачу в каталоге и скорость модерации." />
            {moderation.clinic === 'rejected' ? <Alert tone="danger">Отклонено: {moderation.clinic_note}</Alert> : null}
            {moderation.clinic === 'pending' ? <Alert tone="warning">Филиал на модерации.</Alert> : null}
            {subscription ? (
                <Alert tone="muted">
                    Тариф «{subscription.tariff}» до {subscription.ends_at} ({subscription.days_left} дн.).{' '}
                    <Link href="/clinic-cabinet/payments" className="link">
                        Платежи
                    </Link>
                </Alert>
            ) : null}
            {login_setup ? <LoginSetupCard setup={login_setup} /> : null}
            <ProfileWizard percent={percent} items={completeness.items ?? []} />
            <Kpis
                items={[
                    { label: 'Заявки за 30 дней', value: kpi.leads_30d },
                    { label: 'Новые заявки', value: kpi.leads_new },
                    { label: 'Просмотры', value: kpi.views },
                    { label: 'Рейтинг', value: kpi.rating.toFixed(1).replace('.', ',') },
                    { label: 'Отзывы', value: kpi.reviews, hint: kpi.unanswered ? `без ответа: ${kpi.unanswered}` : undefined },
                    { label: 'Заполненность', value: `${percent}%` },
                ]}
            />
            <section className="card stack">
                <h2 className="card-title">Модерация</h2>
                <div className="row row--wrap">
                    <StatusBadge status={moderation.clinic} />
                    <span className="text-sm text-muted">врачи: {moderation.doctors_pending} · фото: {moderation.photos_pending} · документы: {moderation.documents_pending}</span>
                </div>
            </section>
            {canSeeLeads ? <section className="card stack">
                <div className="row row--between">
                    <h2 className="card-title" style={{ margin: 0 }}>Последние заявки</h2>
                    <Link href="/clinic-cabinet/leads" className="link">Все заявки</Link>
                </div>
                {recent_leads.length === 0 ? <EmptyState title="Заявок пока нет" /> : recent_leads.map((l) => (
                    <div key={l.id} className="row row--between">
                        <div>
                            <b>{l.name}</b>
                            <div className="text-sm text-muted">{l.service ?? l.phone} · {l.created_at}</div>
                        </div>
                        <StatusBadge status={l.status} />
                    </div>
                ))}
            </section> : null}
            <LinkButton href="/clinic-cabinet/stats" variant="outline">Открыть статистику</LinkButton>
        </div>
    );
}

type LoginSetup = { has_password: boolean; email: string | null; linked: string[] };

const PROVIDERS = ['yandex', 'vk', 'max'] as const;
const PROVIDER_LABELS: Record<string, string> = { yandex: 'Яндекс ID', vk: 'VK ID', max: 'MAX' };
const DISMISS_KEY = 'mk-login-setup-dismissed';

/** Карточка «Вход в кабинет»: пароль для входа по e-mail и привязка соцсетей для быстрого входа. */
function LoginSetupCard({ setup }: { setup: LoginSetup }) {
    const [dismissed, setDismissed] = useState(true);
    const form = useForm({ password: '', password_confirmation: '' });
    const complete = setup.has_password && setup.linked.length > 0;

    useEffect(() => {
        setDismissed(window.localStorage.getItem(DISMISS_KEY) === '1');
    }, []);

    if (complete || dismissed) {
        return null;
    }

    const savePassword = (e: FormEvent) => {
        e.preventDefault();
        form.put('/account/password', { preserveScroll: true, onSuccess: () => form.reset() });
    };
    const dismiss = () => {
        window.localStorage.setItem(DISMISS_KEY, '1');
        setDismissed(true);
    };
    const notLinked = PROVIDERS.filter((key) => !setup.linked.includes(key));

    return (
        <section className="card stack" aria-labelledby="login-setup-title">
            <div className="row row--between">
                <h2 id="login-setup-title" className="card-title" style={{ margin: 0 }}>
                    Вход в кабинет
                </h2>
                <Button type="button" variant="ghost" size="sm" onClick={dismiss}>
                    Скрыть
                </Button>
            </div>
            <p className="text-sm text-muted">Настройте вход, чтобы попадать в кабинет с любого устройства.</p>

            <div className="stack-sm">
                <b>E-mail и пароль</b>
                {setup.has_password ? (
                    <p className="text-sm">
                        <span style={{ color: 'var(--color-success)' }}>✓ Настроено</span>
                        {setup.email ? ` — входите по ${setup.email}` : ''}
                    </p>
                ) : setup.email ? (
                    <form className="stack-sm" onSubmit={savePassword}>
                        <p className="text-sm text-muted">Пароль ещё не задан. Задайте его — тогда сможете входить по {setup.email}.</p>
                        <TextField label="Новый пароль" type="password" autoComplete="new-password" required hint="Не короче 8 символов, буквы и цифры" value={form.data.password} onChange={(e) => form.setData('password', e.target.value)} error={form.errors.password} />
                        <TextField label="Повторите пароль" type="password" autoComplete="new-password" required value={form.data.password_confirmation} onChange={(e) => form.setData('password_confirmation', e.target.value)} />
                        <Button type="submit" variant="dark" loading={form.processing}>
                            Сохранить пароль
                        </Button>
                    </form>
                ) : (
                    <p className="text-sm text-muted">
                        Укажите e-mail в{' '}
                        <Link href="/account/profile" className="link">
                            профиле
                        </Link>
                        , затем задайте пароль.
                    </p>
                )}
            </div>

            <div className="stack-sm">
                <b>Быстрый вход через соцсеть</b>
                {setup.linked.length > 0 ? <p className="text-sm"><span style={{ color: 'var(--color-success)' }}>✓ Привязано:</span> {setup.linked.map((key) => PROVIDER_LABELS[key] ?? key).join(', ')}</p> : <p className="text-sm text-muted">Привяжите соцсеть — входить можно будет в один клик, без пароля.</p>}
                {notLinked.length > 0 ? <SocialOAuthButtons showHeading={false} providers={[...notLinked]} /> : null}
            </div>
        </section>
    );
}
