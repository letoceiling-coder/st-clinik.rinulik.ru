import { useForm, usePage } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { Button } from '@/components/ui/Button';
import { Check, SelectField, TextArea, TextField } from '@/components/ui/Fields';
import { PersonalDataConsentLabel } from '@/components/ui/PersonalDataConsentLabel';
import { Alert } from '@/components/ui/Misc';
import type { SharedProps } from '@/lib/types';

interface KindOption {
    value: string;
    label: string;
}

export default function Show({ kinds }: { kinds: KindOption[] }) {
    const { flash } = usePage<SharedProps>().props;
    const form = useForm({
        name: '',
        contact: '',
        kind: kinds[0]?.value ?? 'info',
        message: '',
        consent: false,
        website: '',
    });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post('/privacy-request', { onSuccess: () => form.reset() });
    };

    return (
        <article className="container page-head" style={{ paddingBottom: 'var(--space-16)', maxWidth: 640 }}>
            <h1>Обращение о персональных данных</h1>
            <p className="text-muted" style={{ marginTop: 8 }}>
                Направьте обращение оператору персональных данных по 152-ФЗ. Укажите имя и контакт (телефон или e-mail), который вы использовали на сайте.
            </p>
            {flash?.success ? (
                <div style={{ marginTop: 16 }}>
                    <Alert tone="success">{flash.success}</Alert>
                </div>
            ) : null}
            <form onSubmit={submit} className="card card--shadow stack" style={{ marginTop: 24 }} noValidate>
                <TextField label="Имя" autoComplete="name" required value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} error={form.errors.name} />
                <TextField
                    label="Телефон или e-mail на сайте"
                    autoComplete="email"
                    required
                    value={form.data.contact}
                    onChange={(e) => form.setData('contact', e.target.value)}
                    error={form.errors.contact}
                    hint="Тот же контакт, что вы указывали при записи или регистрации."
                />
                <SelectField label="Вид обращения" required value={form.data.kind} onChange={(e) => form.setData('kind', e.target.value)} error={form.errors.kind}>
                    {kinds.map((k) => (
                        <option key={k.value} value={k.value}>
                            {k.label}
                        </option>
                    ))}
                </SelectField>
                <TextArea
                    label="Суть обращения"
                    required
                    rows={6}
                    value={form.data.message}
                    onChange={(e) => form.setData('message', e.target.value)}
                    error={form.errors.message}
                />
                <Check
                    checked={form.data.consent}
                    onChange={(e) => form.setData('consent', e.target.checked)}
                    error={form.errors.consent}
                    label={<PersonalDataConsentLabel />}
                />
                <input type="text" name="website" value={form.data.website} onChange={(e) => form.setData('website', e.target.value)} className="visually-hidden" tabIndex={-1} autoComplete="off" />
                <Button type="submit" block size="lg" loading={form.processing}>
                    Отправить обращение
                </Button>
            </form>
        </article>
    );
}