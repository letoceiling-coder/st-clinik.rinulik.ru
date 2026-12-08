<?php

use App\Support\Text;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Справочник регионов был пуст: у городов из парсера в поле region муниципальный округ, а не субъект РФ.
 * Заполняем субъекты по slug города и привязываем города. Города, которых нет в списке, не трогаем.
 */
return new class extends Migration
{
    /** @var array<string, list<string>> */
    private const REGIONS = [
        'Москва' => ['moskva', 'zelenograd', 'troitsk', 'scherbinka'],
        'Санкт-Петербург' => ['sankt-peterburg'],
        'Севастополь' => ['sevastopol', 'balaklava'],
        'Московская область' => ['balashiha', 'beloozyorskiy', 'bronnitsy', 'vidnoe', 'dedovsk', 'dzerzhinskiy', 'dolgoprudnyy', 'domodedovo', 'zhukovskiy', 'klin', 'kolomna', 'korolyov', 'kotelniki', 'kp-nikolino-park', 'krasnogorsk', 'lobnya', 'lyubertsy', 'mytischi', 'noginsk', 'odintsovo', 'orehovo-zuevo', 'pavlovskiy-posad', 'podolsk', 'pushkino', 'ramenskoe', 'reutov', 'serpuhov', 'staraya-kupavna', 'fryazino', 'himki', 'schyolkovo', 'elektrostal', 'elektrougli'],
        'Ленинградская область' => ['gatchina', 'murino'],
        'Республика Адыгея' => ['maykop'],
        'Республика Башкортостан' => ['ishimbay', 'neftekamsk', 'oktyabrskiy', 'salavat', 'sterlitamak', 'ufa'],
        'Республика Бурятия' => ['ulan-ude'],
        'Республика Дагестан' => ['dagestanskie-ogni', 'derbent', 'kaspiysk', 'mahachkala', 'hasavyurt'],
        'Республика Ингушетия' => ['magas', 'nazran'],
        'Кабардино-Балкарская Республика' => ['nalchik'],
        'Республика Калмыкия' => ['elista'],
        'Карачаево-Черкесская Республика' => ['cherkessk'],
        'Республика Карелия' => ['petrozavodsk'],
        'Республика Коми' => ['syktyvkar', 'uhta'],
        'Республика Крым' => ['evpatoriya', 'kerch', 'simferopol'],
        'Республика Марий Эл' => ['yoshkar-ola'],
        'Республика Мордовия' => ['krasnoslobodsk', 'ruzaevka', 'saransk'],
        'Республика Саха (Якутия)' => ['yakutsk'],
        'Республика Северная Осетия — Алания' => ['vladikavkaz'],
        'Республика Татарстан' => ['almetevsk', 'bugulma', 'zelenodolsk', 'kazan', 'naberezhnye-chelny', 'nizhnekamsk'],
        'Республика Тыва' => ['kyzyl'],
        'Удмуртская Республика' => ['votkinsk', 'izhevsk', 'sarapul'],
        'Республика Хакасия' => ['abakan'],
        'Чеченская Республика' => ['groznyy'],
        'Чувашская Республика' => ['novocheboksarsk', 'cheboksary'],
        'Алтайский край' => ['barnaul', 'biysk', 'rubtsovsk', 'stantsiya-polzunovo'],
        'Забайкальский край' => ['chita'],
        'Камчатский край' => ['petropavlovsk-kamchatskiy'],
        'Краснодарский край' => ['anapa', 'armavir', 'gelendzhik', 'eysk', 'krasnodar', 'novorossiysk', 'sochi'],
        'Красноярский край' => ['kansk', 'krasnoyarsk', 'norilsk'],
        'Пермский край' => ['berezniki', 'kungur', 'perm', 'solikamsk', 'chaykovskiy'],
        'Приморский край' => ['artyom', 'vladivostok', 'nahodka', 'ussuriysk'],
        'Ставропольский край' => ['essentuki', 'kislovodsk', 'mineralnye-vody', 'mihaylovsk', 'nevinnomyssk', 'pyatigorsk', 'stavropol'],
        'Хабаровский край' => ['komsomolsk-na-amure', 'habarovsk'],
        'Амурская область' => ['blagoveschensk'],
        'Архангельская область' => ['arhangelsk', 'severodvinsk'],
        'Астраханская область' => ['astrahan'],
        'Белгородская область' => ['belgorod', 'gubkin', 'staryy-oskol'],
        'Брянская область' => ['bryansk', 'seltso'],
        'Владимирская область' => ['vladimir', 'kovrov', 'murom'],
        'Волгоградская область' => ['volgograd', 'volzhskiy', 'kamyshin', 'nikolaevsk'],
        'Вологодская область' => ['vologda', 'cherepovets'],
        'Воронежская область' => ['voronezh', 'semiluki'],
        'Ивановская область' => ['ivanovo', 'kineshma', 'komsomolsk', 'kohma', 'navoloki'],
        'Иркутская область' => ['angarsk', 'bratsk', 'irkutsk', 'usole'],
        'Калининградская область' => ['kaliningrad'],
        'Калужская область' => ['kaluga', 'obninsk'],
        'Кемеровская область' => ['belovo', 'gurevsk', 'kemerovo', 'kiselyovsk', 'leninsk-kuznetskiy', 'mezhdurechensk', 'novokuznetsk', 'polysaevo', 'prokopevsk'],
        'Кировская область' => ['kirov'],
        'Костромская область' => ['kostroma'],
        'Курганская область' => ['kurgan'],
        'Курская область' => ['kursk', 'zheleznogorsk'],
        'Липецкая область' => ['elets', 'lipetsk'],
        'Магаданская область' => ['magadan'],
        'Мурманская область' => ['apatity', 'kola', 'murmansk', 'severomorsk'],
        'Нижегородская область' => ['arzamas', 'bor', 'dzerzhinsk', 'navashino', 'nizhniy-novgorod'],
        'Новгородская область' => ['velikiy-novgorod'],
        'Новосибирская область' => ['berdsk', 'novosibirsk'],
        'Омская область' => ['omsk'],
        'Оренбургская область' => ['orenburg', 'orsk'],
        'Орловская область' => ['oryol'],
        'Пензенская область' => ['penza'],
        'Псковская область' => ['pskov'],
        'Ростовская область' => ['azov', 'bataysk', 'volgodonsk', 'novocherkassk', 'novoshahtinsk', 'rostov-na-donu', 'taganrog', 'shahty'],
        'Рязанская область' => ['ryazan'],
        'Самарская область' => ['zhigulyovsk', 'kinel', 'novokuybyshevsk', 'samara', 'syzran', 'tolyatti', 'chapaevsk'],
        'Саратовская область' => ['balakovo', 'saratov', 'engels'],
        'Сахалинская область' => ['yuzhno-sahalinsk'],
        'Свердловская область' => ['aramil', 'beryozovskiy', 'verhnyaya-pyshma', 'ekaterinburg', 'kamensk-uralskiy', 'nizhniy-tagil', 'pervouralsk', 'serov'],
        'Смоленская область' => ['smolensk'],
        'Тамбовская область' => ['michurinsk', 'tambov'],
        'Тверская область' => ['tver'],
        'Томская область' => ['seversk', 'tomsk'],
        'Тульская область' => ['novomoskovsk', 'tula'],
        'Тюменская область' => ['tobolsk', 'tyumen'],
        'Ульяновская область' => ['dimitrovgrad', 'novoulyanovsk', 'ulyanovsk'],
        'Челябинская область' => ['zlatoust', 'kopeysk', 'magnitogorsk', 'miass', 'chelyabinsk'],
        'Ярославская область' => ['rybinsk', 'yaroslavl'],
        'Ханты-Мансийский автономный округ — Югра' => ['nefteyugansk', 'nizhnevartovsk', 'surgut', 'hanty-mansiysk'],
        'Ямало-Ненецкий автономный округ' => ['novyy-urengoy', 'noyabrsk'],
    ];

    public function up(): void
    {
        $now = now();
        $sort = 10;

        foreach (self::REGIONS as $name => $citySlugs) {
            $slug = Text::slug($name);
            $regionId = DB::table('regions')->where('slug', $slug)->value('id');
            if ($regionId === null) {
                $regionId = DB::table('regions')->insertGetId([
                    'name' => $name,
                    'slug' => $slug,
                    'sort' => $sort,
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
            $sort += 10;

            DB::table('cities')
                ->whereIn('slug', $citySlugs)
                ->update(['region_id' => $regionId, 'region' => $name, 'updated_at' => $now]);
        }
    }

    public function down(): void
    {
        // Данные справочника: откат не удаляет регионы, которые могли уже отредактировать в админке.
    }
};
