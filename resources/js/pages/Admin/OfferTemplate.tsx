import { router, useForm, useHttp } from '@inertiajs/react';
import { useEffect, useRef, useState, type FormEvent } from 'react';
import { PageHead, Panel } from '@/components/Dash';
import { Button, LinkButton } from '@/components/ui/Button';
import FileDropzone from '@/components/ui/FileDropzone';
import { Check, PhoneField, SelectField, TextArea, TextField } from '@/components/ui/Fields';
import { Alert, Tabs } from '@/components/ui/Misc';
import { confirmDialog } from '@/lib/dialog';

type Field =
    | 'web_title'
    | 'web_body'
    | 'email_subject'
    | 'email_body'
    | 'email_preheader'
    | 'sms_text'
    | 'messenger_text'
    | 'telegram_text'
    | 'max_text'
    | 'vk_text'
    | 'whatsapp_text'
    | 'call_script';
type Content = Record<Field, string>;
type PreviewTab = 'web' | 'email' | 'sms' | 'messenger' | 'telegram' | 'max' | 'vk' | 'whatsapp' | 'call';

interface Rendered {
    web_title: string;
    web_html: string;
    email_subject: string;
    email_html: string;
    email_text: string;
    sms: string;
    messenger: string;
    telegram: string;
    max: string;
    vk: string;
    whatsapp?: string;
    email_preheader: string;
    call_script: string | null;
    sms_segments: number;
    sms_length: number;
}

interface Props {
    template: {
        id: number;
        name: string;
        is_active: boolean;
        version: number | null;
        content: Partial<Record<Field, string | null>> | null;
        versions: { version: number; by: string | null; at: string | null; content: Partial<Record<Field, string | null>> }[];
        attach_presentation?: boolean;
        presentation?: { name: string; size: number; open_url: string } | null;
    } | null;
    defaults: Content;
    variables: Record<string, string>;
    sample_clinics: { id: number; name: string }[];
    sms_limit: number;
    limits: Record<string, number>;
    messenger_reserve: Record<string, number>;
    messenger_defaults: Record<string, string>;
}

const FIELDS: { key: Field; label: string; rows?: number; hint?: string }[] = [
    { key: 'web_title', label: 'Заголовок страницы КП' },
    { key: 'web_body', label: 'Текст страницы КП', rows: 12, hint: 'Пустая строка — новый абзац, «# » и «## » — заголовки, «- » — пункт списка, **жирный**, [текст ссылки](адрес). Ссылки становятся кликабельными.' },
    { key: 'email_subject', label: 'Тема письма' },
    { key: 'email_body', label: 'Текст письма', rows: 8, hint: 'Из него собираются HTML и текстовая версии. Ссылка на отписку добавится автоматически, если не вставить {unsubscribe_link}.' },
    { key: 'sms_text', label: 'SMS', rows: 2, hint: 'Не больше 2 SMS (134 знака кириллицей). Используйте {offer_link} — это короткая ссылка.' },
    {
        key: 'messenger_text',
        label: 'Общий текст мессенджеров',
        rows: 5,
        hint: 'Для Telegram, WhatsApp, MAX и VK, если у канала нет своего текста ниже. Если в тексте нет ссылки, ссылка на страницу, ссылка отказа и видео уйдут после ответа клиники.',
    },
    { key: 'call_script', label: 'Скрипт звонка (необязательно)', rows: 5 },
];

const EXTRA_FIELDS: Field[] = ['email_preheader', 'telegram_text', 'max_text', 'vk_text', 'whatsapp_text'];
const ALL_FIELDS: Field[] = [...FIELDS.map((f) => f.key), ...EXTRA_FIELDS];

const contentOf = (source: Props['template'], defaults: Content, messenger_defaults: Record<string, string>): Content =>
    Object.fromEntries(
        ALL_FIELDS.map((key) => [
            key,
            source?.content?.[key] ?? (source ? '' : defaults[key] ?? messenger_defaults?.[key.replace('_text', '')] ?? ''),
        ]),
    ) as Content;

const MESSENGER_FIELDS: { key: 'telegram_text' | 'max_text' | 'vk_text' | 'whatsapp_text'; label: string; limitKey: string }[] = [
    { key: 'telegram_text', label: 'Telegram', limitKey: 'telegram' },
    { key: 'max_text', label: 'MAX', limitKey: 'max' },
    { key: 'vk_text', label: 'ВКонтакте', limitKey: 'vk' },
    { key: 'whatsapp_text', label: 'WhatsApp', limitKey: 'whatsapp' },
];

export default function AdminOfferTemplate({
    template,
    defaults,
    variables,
    sample_clinics,
    sms_limit,
    limits,
    messenger_reserve,
    messenger_defaults,
}: Props) {
    const form = useForm({
        name: template?.name ?? '',
        is_active: template?.is_active ?? true,
        attach_presentation: template?.attach_presentation ?? false,
        ...contentOf(template, defaults, messenger_defaults),
    });
    const [uploadingPresentation, setUploadingPresentation] = useState(false);
    const [focused, setFocused] = useState<Field>('web_body');
    const refs = useRef<Partial<Record<Field, HTMLInputElement | HTMLTextAreaElement | null>>>({});
    const [clinicId, setClinicId] = useState<number | ''>(sample_clinics[0]?.id ?? '');
    const [tab, setTab] = useState<PreviewTab>('web');
    const preview = useHttp<Content & { clinic_id: number | '' }, Rendered>({ ...contentOf(template, defaults, messenger_defaults), clinic_id: '' });
    const test = useForm({ channel: 'email', phone: '' });

    const content = Object.fromEntries(ALL_FIELDS.map((key) => [key, form.data[key]])) as Content;
    const contentKey = JSON.stringify(content);

    useEffect(() => {
        if (clinicId === '') return;
        const timer = setTimeout(() => {
            preview.transform(() => ({ ...content, clinic_id: clinicId }));
            void preview.post('/admin/offers/templates/preview').catch(() => undefined);
        }, 400);

        return () => clearTimeout(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [contentKey, clinicId]);

    const insert = (variable: string) => {
        const el = refs.current[focused];
        const value = form.data[focused];
        const start = el?.selectionStart ?? value.length;
        const end = el?.selectionEnd ?? value.length;
        form.setData(focused, value.slice(0, start) + variable + value.slice(end));
        requestAnimationFrame(() => {
            el?.focus();
            el?.setSelectionRange(start + variable.length, start + variable.length);
        });
    };

    const submit = (e: FormEvent) => {
        e.preventDefault();
        if (template) {
            form.put(`/admin/offers/templates/${template.id}`, { preserveScroll: true });
        } else {
            form.post('/admin/offers/templates');
        }
    };

    const sendTest = () => {
        if (clinicId === '') return;
        test.transform((d) => ({ ...d, ...content, clinic_id: clinicId, template_id: template?.id ?? null }));
        test.post('/admin/offers/templates/test', { preserveScroll: true });
    };

    const [usingRecommended, setUsingRecommended] = useState(false);
    const applyRecommended = () => {
        form.setData((data) => ({ ...data, ...defaults }));
        setUsingRecommended(true);
    };
    const restoreOwn = () => {
        form.setData((data) => ({ ...data, ...contentOf(template, defaults, messenger_defaults) }));
        setUsingRecommended(false);
    };

    const rendered = preview.response;

    return (
        <div className="stack-lg">
            <PageHead
                title={template ? `Шаблон: ${template.name}` : 'Новый шаблон КП'}
                text={template ? `Текущая версия v${template.version}. Каждое сохранение с изменённым текстом — новая версия; уже сформированные КП не меняются.` : 'Пример текста уже заполнен — поправьте его под себя.'}
                action={
                    <LinkButton href="/admin/offers?tab=templates" variant="ghost">
                        Все шаблоны
                    </LinkButton>
                }
            />

            <div className="offers-editor">
                <form className="stack" onSubmit={submit}>
                    <Panel>
                        <div className="offers-form-grid">
                            <TextField label="Название шаблона" value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} error={form.errors.name} required />
                            <div className="offers-form-grid__action">
                                <Check label="Доступен для кампаний" checked={form.data.is_active} onChange={(e) => form.setData('is_active', e.target.checked)} />
                            </div>
                        </div>
                        {template ? (
                            <div className="stack" style={{ marginTop: 16 }}>
                                {usingRecommended ? (
                                    <Alert tone="success">
                                        Подставлен рекомендуемый текст: выгоды для клиники, пробный период без риска и понятные шаги. Нажмите «Сохранить», чтобы применить его; ваш прежний текст останется в истории версий.{' '}
                                        <button type="button" className="link" onClick={restoreOwn}>
                                            Вернуть мой текст
                                        </button>
                                    </Alert>
                                ) : (
                                    <div className="row row--wrap" style={{ gap: 12, alignItems: 'center' }}>
                                        <Button type="button" variant="outline" size="sm" icon="sparkle" onClick={applyRecommended}>
                                            Подставить рекомендуемый текст
                                        </Button>
                                        <span className="text-sm text-muted">Продающий текст для всех каналов: страница КП, письмо, SMS, мессенджеры и скрипт звонка.</span>
                                    </div>
                                )}
                            </div>
                        ) : null}
                    </Panel>

                    <Panel title="Переменные">
                        <div className="stack">
                            <p className="text-xs text-muted">Нажмите, чтобы вставить в поле, где стоит курсор. Значения подставятся для каждой клиники.</p>
                            <div className="offers-vars">
                                {Object.entries(variables).map(([key, label]) => (
                                    <button key={key} type="button" className="chip offers-vars__chip" title={label} onClick={() => insert(key)}>
                                        <code>{key}</code>
                                        <span className="text-xs text-muted">{label}</span>
                                    </button>
                                ))}
                            </div>
                        </div>
                    </Panel>

                    <Panel title="Текст по каналам">
                        <div className="stack">
                            <TextField
                                label="Прехедер письма"
                                hint="Короткая строка в списке писем (до 150 знаков)"
                                value={form.data.email_preheader}
                                error={form.errors.email_preheader}
                                onChange={(e) => form.setData('email_preheader', e.target.value)}
                                onFocus={() => setFocused('email_preheader')}
                            />
                            {FIELDS.map(({ key, label, rows, hint }) => {
                                const common = {
                                    label,
                                    hint,
                                    value: form.data[key],
                                    error: form.errors[key],
                                    onFocus: () => setFocused(key),
                                };
                                return rows ? (
                                    <TextArea key={key} {...common} rows={rows} ref={(el) => void (refs.current[key] = el)} onChange={(e) => form.setData(key, e.target.value)} />
                                ) : (
                                    <TextField key={key} {...common} ref={(el) => void (refs.current[key] = el)} onChange={(e) => form.setData(key, e.target.value)} />
                                );
                            })}
                        </div>
                    </Panel>

                    {template ? (
                        <Panel title="Презентация (PDF)">
                            <div className="stack">
                                <FileDropzone
                                    label="Файл презентации"
                                    accept="application/pdf"
                                    hint="PDF до 10 МБ. Получатель увидит её по ссылке {presentation_link}; в мессенджерах можно приложить файлом."
                                    value={null}
                                    onChange={(file) => {
                                        if (!file) return;
                                        const fd = new FormData();
                                        fd.append('file', file);
                                        setUploadingPresentation(true);
                                        router.post(`/admin/offers/templates/${template.id}/presentation`, fd, {
                                            forceFormData: true,
                                            preserveScroll: true,
                                            onFinish: () => setUploadingPresentation(false),
                                        });
                                    }}
                                />
                                {template.presentation ? (
                                    <div className="text-sm stack">
                                        <p>
                                            {template.presentation.name} ({template.presentation.size < 1024 * 1024
                                                ? `${Math.max(1, Math.round(template.presentation.size / 1024))} КБ`
                                                : `${(template.presentation.size / 1024 / 1024).toFixed(1).replace('.', ',')} МБ`})
                                        </p>
                                        <div className="row row--wrap" style={{ gap: 8 }}>
                                            <LinkButton href={template.presentation.open_url} target="_blank" rel="noopener" variant="outline" size="sm" icon="external">
                                                Открыть
                                            </LinkButton>
                                            <Button
                                                type="button"
                                                size="sm"
                                                variant="outline"
                                                icon="trash"
                                                loading={uploadingPresentation}
                                                onClick={async () => {
                                                    if (!(await confirmDialog({ title: 'Удалить презентацию?', danger: true, confirmLabel: 'Удалить' }))) return;
                                                    setUploadingPresentation(true);
                                                    router.delete(`/admin/offers/templates/${template.id}/presentation`, {
                                                        preserveScroll: true,
                                                        onFinish: () => setUploadingPresentation(false),
                                                    });
                                                }}
                                            >
                                                Удалить
                                            </Button>
                                        </div>
                                    </div>
                                ) : null}
                                <Check
                                    label="Прикладывать PDF к сообщениям в Telegram, MAX и VK"
                                    checked={form.data.attach_presentation}
                                    onChange={(e) => form.setData('attach_presentation', e.target.checked)}
                                />
                            </div>
                        </Panel>
                    ) : null}

                    <Panel title="Мессенджеры">
                        <div className="stack">
                            {MESSENGER_FIELDS.map(({ key, label, limitKey }) => {
                                const limit = limits[limitKey] ?? 4096;
                                const reserve = messenger_reserve[key] ?? 0;
                                const len = form.data[key].length + reserve;
                                return (
                                    <div key={key} className="stack">
                                        <TextArea
                                            label={label}
                                            hint="Пусто — используется общий текст мессенджера"
                                            rows={6}
                                            value={form.data[key]}
                                            error={form.errors[key]}
                                            onFocus={() => setFocused(key)}
                                            onChange={(e) => form.setData(key, e.target.value)}
                                        />
                                        <p className={`text-xs${len > limit ? ' offers-warn' : ' text-muted'}`}>
                                            {len} / {limit}
                                        </p>
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="outline"
                                            onClick={() => form.setData(key, messenger_defaults[key.replace('_text', '')] ?? '')}
                                        >
                                            Вставить рекомендуемый текст
                                        </Button>
                                    </div>
                                );
                            })}
                        </div>
                    </Panel>

                    <div className="row offers-save">
                        <Button type="submit" loading={form.processing}>
                            {template ? 'Сохранить' : 'Создать шаблон'}
                        </Button>
                        {template && form.isDirty ? <span className="text-sm text-muted">Есть несохранённые изменения</span> : null}
                    </div>

                    {template && template.versions.length > 1 ? (
                        <Panel title="История версий">
                            <ul className="offers-versions">
                                {template.versions.map((v) => (
                                    <li key={v.version}>
                                        <span>
                                            <b>v{v.version}</b> <span className="text-sm text-muted">· {v.at} · {v.by ?? 'система'}</span>
                                        </span>
                                        {v.version !== template.version ? (
                                            <Button
                                                size="sm"
                                                variant="ghost"
                                                onClick={() => FIELDS.forEach(({ key }) => form.setData(key, v.content[key] ?? ''))}
                                            >
                                                Взять текст
                                            </Button>
                                        ) : (
                                            <span className="text-xs text-muted">текущая</span>
                                        )}
                                    </li>
                                ))}
                            </ul>
                        </Panel>
                    ) : null}
                </form>

                <aside className="offers-editor__preview stack">
                    <Panel title="Предпросмотр">
                        <div className="stack">
                            <SelectField label="На примере организации" value={clinicId} onChange={(e) => setClinicId(e.target.value === '' ? '' : Number(e.target.value))}>
                                {sample_clinics.length === 0 ? <option value="">Нет клиник для примера</option> : null}
                                {sample_clinics.map((c) => (
                                    <option key={c.id} value={c.id}>
                                        {c.name}
                                    </option>
                                ))}
                            </SelectField>
                            <Tabs<PreviewTab>
                                label="Канал предпросмотра"
                                value={tab}
                                onChange={setTab}
                                items={[
                                    { key: 'web', label: 'Страница' },
                                    { key: 'email', label: 'Email' },
                                    { key: 'sms', label: 'SMS' },
                                    { key: 'messenger', label: 'Общий чат' },
                                    { key: 'telegram', label: 'Telegram' },
                                    { key: 'max', label: 'MAX' },
                                    { key: 'vk', label: 'ВКонтакте' },
                                    { key: 'whatsapp', label: 'WhatsApp' },
                                    { key: 'call', label: 'Звонок' },
                                ]}
                            />
                            {!rendered ? (
                                <p className="text-sm text-muted">{preview.processing ? 'Собираем предпросмотр…' : 'Выберите организацию для предпросмотра.'}</p>
                            ) : tab === 'web' ? (
                                <div className="offers-preview">
                                    <h3>{rendered.web_title}</h3>
                                    <div className="offers-preview__body" dangerouslySetInnerHTML={{ __html: rendered.web_html }} />
                                </div>
                            ) : tab === 'email' ? (
                                <div className="offers-preview">
                                    <p className="text-sm">
                                        <span className="text-muted">Тема:</span> <b>{rendered.email_subject}</b>
                                    </p>
                                    <div className="offers-preview__body" dangerouslySetInnerHTML={{ __html: rendered.email_html.replaceAll('{unsubscribe_link}', '<i>ссылка отписки</i>') }} />
                                </div>
                            ) : tab === 'sms' ? (
                                <div className="stack">
                                    <pre className="offers-plain">{rendered.sms}</pre>
                                    <p className={`text-xs ${rendered.sms_segments > sms_limit ? 'offers-warn' : 'text-muted'}`}>
                                        {rendered.sms_length} знаков · {rendered.sms_segments} SMS{rendered.sms_segments > sms_limit ? ` — больше ${sms_limit}, сократите текст` : ''}
                                    </p>
                                </div>
                            ) : ['telegram', 'max', 'vk', 'whatsapp', 'messenger'].includes(tab) ? (
                                <pre className="offers-messenger-bubble">
                                    {(tab === 'messenger' ? rendered.messenger : tab === 'telegram' ? rendered.telegram : tab === 'max' ? rendered.max : tab === 'whatsapp' ? (rendered.whatsapp ?? rendered.messenger) : rendered.vk) ||
                                        'Текст не задан.'}
                                </pre>
                            ) : (
                                <pre className="offers-plain">{rendered.call_script || 'Текст не задан.'}</pre>
                            )}
                            <p className="text-xs text-muted">Ссылки в предпросмотре условные. В тестовом письме и SMS они настоящие — рабочее КП выбранной клиники.</p>
                        </div>
                    </Panel>

                    <Panel title="Тест себе">
                        <div className="stack">
                            <SelectField label="Канал" value={test.data.channel} onChange={(e) => test.setData('channel', e.target.value)}>
                                <option value="email">Email на мой адрес</option>
                                <option value="sms">SMS на номер</option>
                            </SelectField>
                            {test.data.channel === 'sms' ? (
                                <PhoneField label="Телефон" value={test.data.phone} onChange={(e) => test.setData('phone', e.target.value)} error={test.errors.phone} />
                            ) : null}
                            <Alert tone="muted">Отправляется текущий текст из редактора, даже несохранённый. Письмо уходит через почту для КП из раздела «Интеграции».</Alert>
                            <div>
                                <Button variant="outline" icon="send" onClick={sendTest} loading={test.processing} disabled={clinicId === ''}>
                                    Отправить тест
                                </Button>
                            </div>
                        </div>
                    </Panel>
                </aside>
            </div>
        </div>
    );
}
