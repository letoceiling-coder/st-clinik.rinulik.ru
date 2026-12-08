import { Link, router, usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import ClinicCard, { ClinicFeatures } from '@/components/ClinicCard';
import { Gallery, PriceTable, PriceTableGrouped, RatingSummary, ScheduleView, documentTitle } from '@/components/ClinicParts';
import { CompareButton, FavoriteButton } from '@/components/CollectionButtons';
import DoctorCard from '@/components/DoctorCard';
import Icon from '@/components/Icon';
import { useLead } from '@/components/LeadContext';
import ReviewCard from '@/components/ReviewCard';
import ReviewForm from '@/components/ReviewForm';
import { ConcernChips } from '@/components/Tiles';
import YandexMap from '@/components/YandexMap';
import { AnchorButton, Button } from '@/components/ui/Button';
import { Alert, Badge, Breadcrumbs, EmptyState, Pagination } from '@/components/ui/Misc';
import { AnalyticsEvents, trackAnalyticsEvent, trackClinicStat } from '@/lib/analytics';
import { useCity } from '@/lib/city';
import { cx, doctorsWord, phoneHref, plural, priceFrom, reviewsWord } from '@/lib/format';
import type { ClinicCardData, ClinicDetailData, ClinicPostData, ConcernData, Crumb, Paginated, ReviewData } from '@/lib/types';

interface Props {
    clinic: ClinicDetailData;
    reviews: Paginated<ReviewData>;
    review_filters: { rating?: number };
    distribution: Record<string, number>;
    similar: ClinicCardData[];
    concerns: ConcernData[];
    review_options: { doctors: { id: number; name: string }[]; services: { id: number; name: string }[] };
    breadcrumbs: Crumb[];
    clinic_follow: { subscribed: boolean; can_subscribe: boolean };
    /** Ближайшее свободное время и скорость ответа клиники; нет в предпросмотре. */
    visit?: { next_slot: { date: string; time: string; label: string } | null; response: string | null };
    ownership?: { claimed: boolean; claim_url: string | null };
    /** Предпросмотр черновика из КП: запись и отзывы отключены. */
    preview?: { note: string; back_url: string; back_label: string } | null;
}

/** Индекс группы услуг; −1 — вкладка «Все». */
const PRICE_TAB_ALL = -1;

const BASE_SECTIONS = [
    ['about', 'О клинике'],
    ['doctors', 'Врачи'],
    ['prices', 'Цены'],
    ['news', 'Новости и акции'],
    ['reviews', 'Отзывы'],
    ['contacts', 'Контакты'],
] as const;

function formatPostPeriod(post: ClinicPostData): string | null {
    if (post.starts_at && post.ends_at) {
        const from = new Date(post.starts_at).toLocaleDateString('ru-RU');
        const to = new Date(post.ends_at).toLocaleDateString('ru-RU');
        return `Действует с ${from} по ${to}`;
    }
    if (post.ends_at) {
        return `До ${new Date(post.ends_at).toLocaleDateString('ru-RU')}`;
    }
    return null;
}

/** Короткое вступление, когда клиника ещё не заполнила описание. */
function clinicIntro(clinic: ClinicDetailData): string {
    const where = clinic.city?.name_in ?? (clinic.city ? `в городе ${clinic.city.name}` : '');
    const parts = [`${clinic.name} — стоматологическая клиника${where ? ` ${where}` : ''}.`];
    if (clinic.specialties.length > 0) {
        const names = clinic.specialties.slice(0, 4).map((s) => s.name.toLowerCase());
        parts.push(`Направления: ${names.join(', ')}${clinic.specialties.length > 4 ? ' и другие' : ''}.`);
    }
    if (clinic.accepts_children) {
        parts.push('Принимают детей.');
    }

    return parts.join(' ');
}

function PostCard({ post }: { post: ClinicPostData }) {
    const period = formatPostPeriod(post);

    return (
        <article className={cx('post-card', post.type === 'promo' && 'post-card--promo', post.is_pinned && 'post-card--pinned')}>
            {post.image_url ? (
                <div className="post-card__media">
                    <img src={post.image_url} alt="" loading="lazy" />
                </div>
            ) : null}
            <div className="post-card__body">
                <div className="post-card__meta">
                    <Badge tone={post.type === 'promo' ? 'warning' : 'primary'}>{post.type_label}</Badge>
                    {post.is_pinned ? <Badge tone="success">Важное</Badge> : null}
                    {post.published_at ? <time dateTime={post.published_at}>{post.published_at}</time> : null}
                </div>
                <h3>{post.title}</h3>
                {post.excerpt ? <p className="post-card__excerpt">{post.excerpt}</p> : null}
                <div className="post-card__text">{post.body}</div>
                {period ? <p className="post-card__period">{period}</p> : null}
            </div>
        </article>
    );
}

export default function ClinicShow({ clinic, reviews, review_filters, distribution, similar, concerns, review_options, breadcrumbs, clinic_follow, visit, ownership, preview = null }: Props) {
    const isPreview = preview !== null;
    const lead = useLead();
    const { url } = usePage();
    const { slug: citySlug } = useCity();
    const [group, setGroup] = useState(PRICE_TAB_ALL);
    const [section, setSection] = useState<string>('about');

    useEffect(() => {
        trackAnalyticsEvent(AnalyticsEvents.clinicView, { clinic_id: clinic.id, slug: clinic.slug }, citySlug);
    }, [clinic.id, clinic.slug, citySlug]);

    const open = (extra: Partial<Parameters<typeof lead.open>[0]> = {}) =>
        lead.open({
            slug: clinic.slug,
            name: clinic.name,
            phone: clinic.phone,
            doctors: review_options.doctors,
            services: review_options.services,
            source: 'clinic_page',
            ...extra,
        });

    const hasPosts = clinic.posts.length > 0;
    const hasDoctors = clinic.doctors.length > 0;
    const sections = BASE_SECTIONS.filter(([id]) => (id !== 'news' || hasPosts) && (id !== 'doctors' || hasDoctors));
    const facts = [
        clinic.founded_year ? { value: String(clinic.founded_year), label: 'год основания' } : null,
        clinic.reviews_count > 0 ? { value: clinic.rating.toFixed(1).replace('.', ','), label: `рейтинг · ${reviewsWord(clinic.reviews_count)}` } : null,
        clinic.doctors_count > 0 ? { value: String(clinic.doctors_count), label: `${plural(clinic.doctors_count, ['врач', 'врача', 'врачей'])} в клинике` } : null,
        clinic.specialties.length > 0
            ? { value: String(clinic.specialties.length), label: plural(clinic.specialties.length, ['направление', 'направления', 'направлений']) }
            : null,
    ].filter((fact) => fact !== null);

    useEffect(() => {
        const ids = sections.map(([id]) => id);
        const io = new IntersectionObserver(
            (entries) => {
                const visible = entries.filter((e) => e.isIntersecting).sort((a, b) => b.intersectionRatio - a.intersectionRatio)[0];
                if (visible) setSection(visible.target.id);
            },
            { rootMargin: '-30% 0px -60% 0px', threshold: [0, 0.2, 0.6] },
        );
        ids.forEach((id) => {
            const el = document.getElementById(id);
            if (el) io.observe(el);
        });
        return () => io.disconnect();
    }, [url, sections]);

    const filterReviews = (rating: number) =>
        router.get(`/clinics/${clinic.slug}`, rating ? { rating } : {}, {
            preserveScroll: false,
            preserveState: true,
            replace: true,
            only: ['reviews', 'review_filters'],
            onSuccess: () => document.getElementById('reviews')?.scrollIntoView({ behavior: 'smooth', block: 'start' }),
        });

    const activeRating = review_filters.rating ?? 0;
    const ratingCount = Object.values(distribution).reduce((a, b) => a + b, 0);
    const hasPrices = clinic.prices.length > 0;
    const currentGroup = group >= 0 ? clinic.prices[group] : null;

    return (
        <div className="clinic-page">
            {preview ? (
                <div className="container preview-banner" role="status">
                    <Icon name="eye" size={18} />
                    <span>
                        <b>Предпросмотр.</b> {preview.note}
                    </span>
                    <a className="link" href={preview.back_url}>
                        {preview.back_label}
                    </a>
                </div>
            ) : (
                <Breadcrumbs items={breadcrumbs} />
            )}

            <div className="container clinic-top">
                <div className="clinic-top__main">
                    <header className="clinic-head">
                        <div className="clinic-head__badges">
                            {clinic.is_verified ? (
                                <Badge tone="success" icon="shield">
                                    Клиника проверена
                                </Badge>
                            ) : null}
                            {clinic.license.confirmed ? <Badge tone="info">Лицензия подтверждена</Badge> : null}
                            {clinic.is_24_7 ? <Badge tone="dark">Круглосуточно</Badge> : null}
                            {clinic.accepts_children ? <Badge tone="primary">{clinic.children_age_from ? `Дети с ${clinic.children_age_from} лет` : 'Принимают детей'}</Badge> : null}
                        </div>
                        <h1>{clinic.name}</h1>
                        {clinic.tagline ? <p className="clinic-head__tagline">{clinic.tagline}</p> : null}
                        <div className="clinic-head__meta">
                            {clinic.reviews_count > 0 ? (
                                <a href="#reviews" className="rating">
                                    <Icon name="star" size={22} />
                                    {clinic.rating.toFixed(1).replace('.', ',')}
                                    <span className="rating__count">{reviewsWord(clinic.reviews_count)}</span>
                                </a>
                            ) : (
                                <span className="rating__count">Пока нет отзывов</span>
                            )}
                            <span className="meta-item">
                                <Icon name="pin" size={18} />
                                {clinic.address}
                                {clinic.district ? ` · ${clinic.district}` : ''}
                                {clinic.metro ? ` · м. ${clinic.metro}` : ''}
                            </span>
                            {clinic.open_state ? (
                                <span className={cx('meta-item open-state', clinic.open_state.open ? (clinic.open_state.closing_soon ? 'is-soon' : 'is-open') : 'is-closed')}>
                                    <span className="open-state__dot" aria-hidden="true" />
                                    {clinic.open_state.label}
                                </span>
                            ) : (
                                <span className="meta-item">
                                    <Icon name="clock" size={18} />
                                    {clinic.today}
                                </span>
                            )}
                        </div>
                    </header>

                    {clinic.public_data_restricted && !preview ? (
                        <Alert tone="muted" icon="info">
                            Название и адрес взяты из открытых источников. Клиника ещё не подтвердила карточку.{' '}
                            <Link href={ownership?.claim_url ?? `/clinics/${clinic.slug}/claim`} className="link">
                                Это ваша клиника?
                            </Link>
                        </Alert>
                    ) : null}

                    <Gallery photos={clinic.photos} name={clinic.name} />
                </div>

                <aside className="booking card card--shadow" aria-label="Запись в клинику">
                    <div className="booking__price">
                        <span className="booking__price-label">Приём и диагностика</span>
                        <strong className="booking__price-value">{priceFrom(clinic.min_price)}</strong>
                        <span className="booking__price-note">Окончательную стоимость называет врач после осмотра.</span>
                    </div>
                    {visit?.next_slot ? (
                        <div className="booking__slot">
                            <Icon name="calendar" size={18} />
                            <span>
                                Ближайшее время: <b>{visit.next_slot.label}</b>
                            </span>
                        </div>
                    ) : null}
                    {clinic.public_data_restricted ? (
                        <Button
                            size="lg"
                            block
                            disabled={isPreview}
                            onClick={() =>
                                lead.callback({
                                    slug: clinic.slug,
                                    name: clinic.name,
                                    phone: null,
                                    doctors: review_options.doctors,
                                    services: review_options.services,
                                    source: 'clinic_callback',
                                })
                            }
                        >
                            Перезвоните мне
                        </Button>
                    ) : (
                        <Button size="lg" block disabled={isPreview} onClick={() => open()}>
                            Записаться онлайн
                        </Button>
                    )}
                    {visit?.response ? (
                        <p className="booking__response">
                            <Icon name="flash" size={16} />
                            {visit.response}
                        </p>
                    ) : null}
                    <Button variant="ghost" block disabled={isPreview} onClick={() => lead.callback({ slug: clinic.slug, name: clinic.name, phone: clinic.phone, doctors: review_options.doctors, services: review_options.services, source: 'clinic_callback' })}>
                        Перезвоните мне
                    </Button>
                    {clinic.phone ? (
                        <AnchorButton
                            href={phoneHref(clinic.phone)}
                            variant="outline"
                            block
                            icon="phone"
                            onClick={() => {
                                if (!isPreview) {
                                    trackClinicStat(clinic.id, 'phone');
                                }
                            }}
                        >
                            {clinic.phone}
                        </AnchorButton>
                    ) : null}
                    <div className="booking__row">
                        <CompareButton type="clinic" id={clinic.id} name={clinic.name} />
                        <FavoriteButton type="clinic" id={clinic.id} name={clinic.name} floating={false} />
                    </div>
                    {clinic_follow.can_subscribe ? (
                        clinic_follow.subscribed ? (
                            <p className="text-sm text-muted">Вы подписаны на новости и акции этой клиники.</p>
                        ) : (
                            <>
                                <Button variant="outline" block onClick={() => router.post(`/clinics/${clinic.slug}/follow`)}>
                                    Подписаться на новости и акции
                                </Button>
                                <p className="text-xs text-muted">
                                    Подписываясь, вы соглашаетесь получать новости и акции клиники (
                                    <Link href="/marketing-consent" className="link" target="_blank" rel="noopener noreferrer">
                                        согласие
                                    </Link>
                                    ).
                                </p>
                            </>
                        )
                    ) : null}
                    <ClinicFeatures clinic={clinic} limit={8} />
                    {clinic.payment_methods.length > 0 ? (
                        <div className="booking__payments">
                            <span className="booking__payments-label">Способы оплаты</span>
                            <ul className="booking__payments-list">
                                {clinic.payment_methods.map((method) => (
                                    <li key={method}>{method}</li>
                                ))}
                            </ul>
                        </div>
                    ) : null}
                </aside>
            </div>

            <nav className="subnav" aria-label="Разделы страницы">
                <div className="container">
                    <ul>
                        {sections.map(([id, label]) => {
                            const count =
                                id === 'doctors' ? clinic.doctors.length : id === 'reviews' ? clinic.reviews_count : id === 'news' ? clinic.posts.length : 0;

                            return (
                                <li key={id}>
                                    <a href={`#${id}`} className={cx(section === id && 'is-active')} aria-current={section === id ? 'true' : undefined}>
                                        {label}
                                        {count > 0 ? <span className="subnav__count">{count}</span> : null}
                                    </a>
                                </li>
                            );
                        })}
                    </ul>
                </div>
            </nav>

            <div className="container clinic-body">
                <section id="about" className="block" aria-labelledby="about-h">
                    <h2 id="about-h">О клинике</h2>
                    <p className="lead-text">{clinic.description ?? clinicIntro(clinic)}</p>
                    {facts.length > 1 ? (
                        <div className="facts">
                            {facts.map((fact) => (
                                <div key={fact.label} className="fact-card">
                                    <b>{fact.value}</b>
                                    <span>{fact.label}</span>
                                </div>
                            ))}
                        </div>
                    ) : null}
                    {clinic.specialties.length > 0 ? (
                        <ul className="tags" aria-label="Направления">
                            {clinic.specialties.map((s) => (
                                <li key={s.slug}>
                                    <span className="chip chip--soft">{s.name}</span>
                                </li>
                            ))}
                        </ul>
                    ) : null}
                    {clinic.achievements.length > 0 ? (
                        <div>
                            <h3>Достижения и награды</h3>
                            <ul className="check-list">
                                {clinic.achievements.map((a) => (
                                    <li key={a}>
                                        <Icon name="award" size={20} />
                                        {a}
                                    </li>
                                ))}
                            </ul>
                        </div>
                    ) : null}
                    {clinic.restrictions ? (
                        <Alert tone="warning" icon="alert">
                            <b>Ограничения приёма.</b> {clinic.restrictions}
                        </Alert>
                    ) : null}
                    {clinic.warranty ? (
                        <div className="card clinic-warranty">
                            <h3>
                                <Icon name="shield" size={20} /> Гарантии
                            </h3>
                            <p>{clinic.warranty}</p>
                        </div>
                    ) : null}
                    {concerns.length > 0 ? (
                        <div>
                            <h3>С чем обращаются в эту клинику</h3>
                            <ConcernChips concerns={concerns} scroll={false} />
                        </div>
                    ) : null}
                </section>

                {hasDoctors ? (
                    <section id="doctors" className="block" aria-labelledby="doctors-h">
                        <h2 id="doctors-h">Врачи клиники</h2>
                        <div className="grid grid--doctors grid--2">
                            {clinic.doctors.map((d) => (
                                <DoctorCard key={d.id} doctor={{ ...d, clinic: d.clinic ?? { id: clinic.id, slug: clinic.slug, name: clinic.name, address: clinic.address, phone: clinic.phone, city: clinic.city, rating: clinic.rating, is_verified: clinic.is_verified, same_day: clinic.same_day } }} />
                            ))}
                        </div>
                    </section>
                ) : null}

                <section id="prices" className="block" aria-labelledby="prices-h">
                    <h2 id="prices-h">Услуги и цены</h2>
                    {!hasPrices ? (
                        <div className="block-empty">
                            <span className="block-empty__icon" aria-hidden="true">
                                <Icon name="ruble" size={24} />
                            </span>
                            <div className="block-empty__text">
                                <b>Прайс пока не опубликован</b>
                                <span>Оставьте заявку — администратор клиники перезвонит и сориентирует по стоимости.</span>
                            </div>
                            <Button variant="outline" disabled={isPreview} onClick={() => open()}>
                                Узнать стоимость
                            </Button>
                        </div>
                    ) : (
                        <>
                            <div className="chip-row" role="tablist" aria-label="Группы услуг">
                                <button
                                    type="button"
                                    role="tab"
                                    aria-selected={group === PRICE_TAB_ALL}
                                    className={cx('chip', group === PRICE_TAB_ALL && 'is-active')}
                                    onClick={() => setGroup(PRICE_TAB_ALL)}
                                >
                                    Все
                                </button>
                                {clinic.prices.map((g, i) => (
                                    <button
                                        key={g.group}
                                        role="tab"
                                        aria-selected={group === i}
                                        type="button"
                                        className={cx('chip', group === i && 'is-active')}
                                        onClick={() => setGroup(i)}
                                    >
                                        {g.group}
                                    </button>
                                ))}
                            </div>
                            <div className="price-tab-shell" role="tabpanel" aria-live="polite">
                                <div key={group} className="price-tab-panel">
                                    {group === PRICE_TAB_ALL ? (
                                        <PriceTableGrouped groups={clinic.prices} />
                                    ) : currentGroup ? (
                                        <PriceTable items={currentGroup.items} />
                                    ) : null}
                                </div>
                            </div>
                            <p className="text-xs text-muted">Цены указаны «от». Окончательная стоимость определяется врачом после осмотра и согласования плана лечения. Не является публичной офертой.</p>
                        </>
                    )}
                </section>

                {hasPosts ? (
                    <section id="news" className="block" aria-labelledby="news-h">
                        <h2 id="news-h">Новости и акции</h2>
                        <p className="text-muted">Актуальные предложения и новости клиники от администрации.</p>
                        <div className="post-grid">
                            {clinic.posts.map((post) => (
                                <PostCard key={post.id} post={post} />
                            ))}
                        </div>
                    </section>
                ) : null}

                <section id="reviews" className="block" aria-labelledby="reviews-h">
                    <h2 id="reviews-h">Отзывы пациентов</h2>
                    {ratingCount > 0 || clinic.reviews_count > 0 ? (
                        <RatingSummary rating={clinic.rating} count={ratingCount || clinic.reviews_count} distribution={distribution} active={activeRating} onPick={filterReviews} />
                    ) : null}
                    {reviews.data.length === 0 ? (
                        <EmptyState icon="thumb" title={activeRating ? 'Нет отзывов с такой оценкой' : 'Отзывов пока нет'} text="Поделитесь опытом после визита — отзыв появится после проверки модератором." />
                    ) : (
                        <>
                            <div className="stack-lg">
                                {reviews.data.map((r) => (
                                    <ReviewCard key={r.id} review={r} />
                                ))}
                            </div>
                            <Pagination page={reviews} only={['reviews', 'review_filters']} param="reviews_page" scrollTo="#reviews" />
                        </>
                    )}
                    {isPreview ? null : <ReviewForm clinicSlug={clinic.slug} doctors={review_options.doctors} services={review_options.services} />}
                </section>

                <section id="contacts" className="block" aria-labelledby="contacts-h">
                    <h2 id="contacts-h">Контакты и режим работы</h2>
                    <div className="two-col two-col--even">
                        <div className="card">
                            <ul className="contact-list">
                                <li>
                                    <Icon name="pin" size={20} />
                                    <span>
                                        {clinic.address}
                                        {clinic.metro ? <span className="text-muted"> · м. {clinic.metro}</span> : null}
                                        {clinic.directions_note ? <span className="contact-list__note">{clinic.directions_note}</span> : null}
                                    </span>
                                </li>
                                {clinic.parking ? (
                                    <li>
                                        <Icon name="card" size={20} />
                                        <span>
                                            <span className="text-muted">Парковка: </span>
                                            {clinic.parking}
                                        </span>
                                    </li>
                                ) : null}
                                {clinic.phone ? (
                                    <li>
                                        <Icon name="phone" size={20} />
                                        <a
                                            href={phoneHref(clinic.phone)}
                                            className="link"
                                            onClick={() => {
                                                if (!isPreview) {
                                                    trackClinicStat(clinic.id, 'phone');
                                                }
                                            }}
                                        >
                                            {clinic.phone}
                                        </a>
                                    </li>
                                ) : null}
                                {clinic.email ? (
                                    <li>
                                        <Icon name="mail" size={20} />
                                        <a href={`mailto:${clinic.email}`} className="link">
                                            {clinic.email}
                                        </a>
                                    </li>
                                ) : null}
                                {clinic.website ? (
                                    <li>
                                        <Icon name="globe" size={20} />
                                        <a href={clinic.website} className="link" rel="nofollow noopener noreferrer" target="_blank">
                                            {clinic.website.replace(/^https?:\/\//, '')}
                                        </a>
                                    </li>
                                ) : null}
                            </ul>
                            {clinic.routes ? (
                                <div className="clinic-routes">
                                    <a className="btn btn--outline btn--sm" href={clinic.routes.yandex} target="_blank" rel="noopener noreferrer">
                                        <Icon name="pin" size={16} /> Маршрут в Яндекс Картах
                                    </a>
                                    <a className="btn btn--outline btn--sm" href={clinic.routes.gis} target="_blank" rel="noopener noreferrer">
                                        <Icon name="external" size={16} /> Открыть в 2ГИС
                                    </a>
                                </div>
                            ) : null}
                            {clinic.lat && clinic.lng ? (
                                <div className="clinic-map">
                                    <YandexMap
                                        points={[{ slug: clinic.slug, name: clinic.name, address: clinic.address, lat: clinic.lat, lng: clinic.lng }]}
                                        height={280}
                                        zoom={15}
                                        activeSlug={clinic.slug}
                                    />
                                </div>
                            ) : null}
                        </div>
                        <div className="card schedule-card">
                            <h3 className="schedule-card__title">
                                <Icon name="clock" size={20} />
                                Режим работы
                            </h3>
                            <ScheduleView week={clinic.week} />
                        </div>
                    </div>

                    <div className="card card--muted legal">
                        <h3>Юридическая информация</h3>
                        {clinic.organization ? <p>{clinic.organization.legal_name ?? clinic.organization.name}</p> : null}
                        {clinic.license.number ? (
                            <p>
                                Лицензия № {clinic.license.number}
                                {clinic.license.issuer ? `, выдана: ${clinic.license.issuer}` : ''}
                                {clinic.license.confirmed ? ' — документ проверен модератором.' : ' — документ ещё не проверен.'}
                            </p>
                        ) : (
                            <p>Номер лицензии не указан.</p>
                        )}
                        {clinic.documents.length > 0 ? (
                            <ul className="check-list">
                                {clinic.documents.map((d, i) => (
                                    <li key={i}>
                                        <Icon name="file" size={18} />
                                        {documentTitle(d)}
                                    </li>
                                ))}
                            </ul>
                        ) : null}
                        <p className="text-xs text-muted">Имеются противопоказания. Необходима консультация специалиста.</p>
                    </div>
                </section>

                {similar.length > 0 ? (
                    <section className="block" aria-labelledby="similar-h">
                        <h2 id="similar-h">Похожие клиники</h2>
                        <div className="grid grid--cards">
                            {similar.map((c) => (
                                <ClinicCard key={c.id} clinic={c} layout="tile" />
                            ))}
                        </div>
                    </section>
                ) : null}
            </div>

            <div className="sticky-cta" role="region" aria-label="Быстрая запись" hidden={isPreview}>
                <div className="sticky-cta__info">
                    <b>{priceFrom(clinic.min_price)}</b>
                    <span className="sticky-cta__note">приём и диагностика</span>
                </div>
                <div className="sticky-cta__actions">
                    {clinic.phone ? (
                        <a
                            className="btn btn--outline btn--icon btn--round"
                            href={phoneHref(clinic.phone)}
                            aria-label="Позвонить"
                            onClick={() => trackClinicStat(clinic.id, 'phone')}
                        >
                            <Icon name="phone" size={20} />
                        </a>
                    ) : null}
                    {clinic.public_data_restricted ? (
                        <Button
                            size="sm"
                            onClick={() =>
                                lead.callback({
                                    slug: clinic.slug,
                                    name: clinic.name,
                                    phone: null,
                                    doctors: review_options.doctors,
                                    services: review_options.services,
                                    source: 'clinic_callback',
                                })
                            }
                        >
                            Перезвоните мне
                        </Button>
                    ) : (
                        <Button size="sm" onClick={() => open()}>
                            Записаться
                        </Button>
                    )}
                </div>
            </div>
        </div>
    );
}
