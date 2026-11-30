<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#F5F4F0">
    <meta name="robots" content="noindex, nofollow">
    <title>МирКлиник — сайт в разработке</title>
    <meta name="description" content="МирКлиник готовится к запуску: каталог стоматологий и врачей с ценами, отзывами и онлайн-записью.">
    <link rel="icon" href="/favicon.ico?v=2" sizes="32x32">
    <link rel="icon" href="/favicon.svg?v=2" type="image/svg+xml">
    @vite('resources/css/closed.css')
</head>
<body>
    <main class="soon">
        <div class="soon__brand">
            <img src="/icons/logo.svg" width="44" height="44" alt="">
            МирКлиник
        </div>

        <section class="soon__hero">
            <span class="soon__badge">Сайт в разработке</span>
            <h1>Скоро здесь можно будет выбрать стоматологию и записаться без звонков</h1>
            <p class="soon__lead">
                МирКлиник — каталог стоматологических клиник и врачей по России. Мы дорабатываем сервис,
                чтобы вы могли спокойно сравнить варианты и выбрать подходящий.
            </p>
        </section>

        <h2>Что будет и для чего</h2>
        <ul class="soon__grid">
            <li class="soon__card">
                <h3>Поиск клиник и врачей</h3>
                <p>По городу, услуге или тому, что беспокоит, — чтобы быстро найти подходящую стоматологию рядом.</p>
            </li>
            <li class="soon__card">
                <h3>Цены «от»</h3>
                <p>Чтобы заранее понимать порядок расходов. Точную стоимость называет врач после осмотра.</p>
            </li>
            <li class="soon__card">
                <h3>Отзывы пациентов</h3>
                <p>С проверкой модератором, чтобы выбирать по опыту других людей, а не по рекламе.</p>
            </li>
            <li class="soon__card">
                <h3>Онлайн-запись</h3>
                <p>Выбор свободного времени или заявка в клинику, чтобы не тратить день на звонки.</p>
            </li>
            <li class="soon__card">
                <h3>Избранное и сравнение</h3>
                <p>Чтобы сохранить понравившиеся варианты и сопоставить их перед визитом.</p>
            </li>
            <li class="soon__card">
                <h3>Кабинет клиники</h3>
                <p>Клиники смогут вести карточку, цены и расписание, отвечать на отзывы и принимать заявки.</p>
            </li>
        </ul>

        <p class="soon__note">
            Пока идёт разработка, запись и регистрация закрыты. При острой боли, отёке или травме
            звоните <strong>103</strong> или <strong>112</strong>.
        </p>

        <footer class="soon__footer">
            <div>{{ $operator['name'] }} · ИНН {{ $operator['inn'] }} · ОГРНИП {{ $operator['ogrnip'] }}</div>
            <ul class="soon__links">
                <li><a href="/privacy">Обработка персональных данных</a></li>
                <li><a href="/privacy-request">Обращение о данных</a></li>
                <li>
                    @if ($signedIn)
                        <form method="post" action="/logout">
                            @csrf
                            <button type="submit" class="soon__logout">Выйти из аккаунта</button>
                        </form>
                    @else
                        <a href="/login">Вход для администраторов</a>
                    @endif
                </li>
            </ul>
        </footer>
    </main>
</body>
</html>
