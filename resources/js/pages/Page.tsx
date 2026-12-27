import { LinkButton } from '@/components/ui/Button';
import { dateRu } from '@/lib/format';

const CLINIC_STEPS = [
    'Оставьте заявку: название клиники, ваше имя, телефон и e-mail — это займёт минуту.',
    'Сразу получите доступ в личный кабинет и заполните карточку: филиал, врачей, услуги и цены, фото, график.',
    'Отправьте карточку на проверку. После модерации клиника появится в каталоге — до проверки она на сайте не видна.',
];

function ClinicConnect() {
    return (
        <section className="card card--shadow stack" style={{ marginTop: 32, maxWidth: 720 }}>
            <h2 className="card-title">Подключите клинику за три шага</h2>
            <ol className="stack" style={{ paddingLeft: 20, margin: 0 }}>
                {CLINIC_STEPS.map((step) => (
                    <li key={step}>{step}</li>
                ))}
            </ol>
            <div className="row row--wrap" style={{ gap: 12 }}>
                <LinkButton href="/register/clinic">Оставить заявку и подключить клинику</LinkButton>
                <LinkButton href="/login" variant="outline">
                    У меня уже есть кабинет
                </LinkButton>
            </div>
        </section>
    );
}

const CLINIC_VIDEOS = [
    { src: '/media/help/kak-podklyuchit-kliniku.mp4', title: 'Как подключить клинику', length: '1,5 минуты' },
    { src: '/media/help/kak-vesti-kabinet.mp4', title: 'Как вести кабинет клиники', length: '2 минуты' },
    { src: '/media/help/uslugi-i-ceny.mp4', title: 'Как добавить услуги и цены из Excel', length: '45 секунд' },
    { src: '/media/help/vrachi-i-raspisanie.mp4', title: 'Врачи и расписание', length: '35 секунд' },
    { src: '/media/help/novaya-zayavka.mp4', title: 'Что делать с новой заявкой', length: '35 секунд' },
    { src: '/media/help/otvety-na-otzyvy.mp4', title: 'Как отвечать на отзывы', length: '30 секунд' },
    { src: '/media/help/vosstanovlenie-vhoda.mp4', title: 'Как восстановить вход', length: '30 секунд' },
    { src: '/media/help/nastroyka-uvedomleniy.mp4', title: 'Как настроить уведомления', length: '30 секунд' },
];

/** Видеоинструкции на странице вопросов: озвучка и субтитры уже вшиты в ролики. */
function ClinicVideos() {
    return (
        <section className="stack" style={{ marginTop: 24, maxWidth: 720 }} aria-label="Видеоинструкции">
            {CLINIC_VIDEOS.map((video) => (
                <figure key={video.src} className="stack-sm" style={{ margin: 0 }}>
                    <figcaption>
                        <b>{video.title}</b> <span className="text-muted text-sm">· {video.length}</span>
                    </figcaption>
                    <video src={video.src} controls preload="metadata" playsInline aria-label={video.title} style={{ width: '100%', aspectRatio: '16 / 9', borderRadius: 12, background: '#10231f' }} />
                </figure>
            ))}
        </section>
    );
}

export default function Page({ page }: { page: { slug: string; title: string; html: string; updated_at: string | null } }) {
    return (
        <article className="container page-head" style={{ paddingBottom: 'var(--space-16)' }}>
            <h1>{page.title}</h1>
            {page.updated_at ? <p className="text-muted text-sm" style={{ marginTop: 8 }}>Обновлено: {dateRu(page.updated_at)}</p> : null}
            {page.slug === 'faq' ? <ClinicVideos /> : null}
            <div className="prose" style={{ marginTop: 24 }} dangerouslySetInnerHTML={{ __html: page.html }} />
            {page.slug === 'for-clinics' ? <ClinicConnect /> : null}
        </article>
    );
}
