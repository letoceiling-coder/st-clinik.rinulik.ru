<?php

namespace App\Console\Commands;

use App\Models\Clinic;
use App\Models\OrganizationContact;
use App\Rules\RussianPhone;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Сводка каналов связи клиник: мобильные номера, найденные по ним Telegram, WhatsApp и MAX,
 * ссылки на мессенджеры из открытых источников, ВКонтакте, e-mail. С --csv — файл по каждой клинике.
 */
class PhonePresenceReport extends Command
{
    protected $signature = 'outreach:presence-report {--csv : сохранить построчный отчёт по клиникам}';

    protected $description = 'Отчёт: какие каналы связи доступны у каждой клиники';

    private const CHANNELS = ['telegram', 'whatsapp', 'max'];

    public function handle(): int
    {
        $clinics = Clinic::query()->published()->with('city:id,name')->orderBy('id')->get(['id', 'name', 'city_id']);
        $contacts = OrganizationContact::query()->whereIn('clinic_id', $clinics->pluck('id'))->where('do_not_contact', false)
            ->get(['clinic_id', 'type', 'value', 'source', 'check_status', 'presence'])->groupBy('clinic_id');

        $totals = ['clinics' => $clinics->count(), 'mobile' => 0, 'email' => 0, 'vk' => 0, 'any_messenger' => 0, 'none' => 0];
        $progress = [];
        foreach (self::CHANNELS as $channel) {
            $totals[$channel] = 0;
            $progress[$channel] = ['checked' => 0, 'found' => 0, 'pending' => 0];
        }
        $rows = [];

        foreach ($clinics as $clinic) {
            $list = $contacts->get($clinic->id, collect());
            $mobiles = [];
            $found = array_fill_keys(self::CHANNELS, []);
            foreach ($list as $contact) {
                if ($contact->type === 'phone') {
                    $phone = RussianPhone::normalize((string) $contact->value);
                    if (! preg_match('/^\+79\d{9}$/', $phone) || isset($mobiles[$phone])) {
                        continue;
                    }
                    $mobiles[$phone] = true;
                    foreach (self::CHANNELS as $channel) {
                        $row = ((array) ($contact->presence ?? []))[$channel] ?? null;
                        if (is_array($row) && array_key_exists('exists', $row) && $row['exists'] !== null) {
                            $progress[$channel]['checked']++;
                            if ($row['exists']) {
                                $progress[$channel]['found']++;
                            }
                        } else {
                            $progress[$channel]['pending']++;
                        }
                    }
                }
                if (in_array($contact->type, self::CHANNELS, true) && ! in_array((string) $contact->check_status, ['not_found', 'invalid', 'service', 'bot'], true)) {
                    $found[$contact->type][] = $contact->source === 'phone_check' ? $contact->value : $contact->value.' (ссылка)';
                }
            }
            $emails = $list->where('type', 'email')->pluck('value')->unique()->values()->all();
            $vk = $list->where('type', 'vk')->pluck('value')->unique()->values()->all();

            $totals['mobile'] += $mobiles !== [] ? 1 : 0;
            $totals['email'] += $emails !== [] ? 1 : 0;
            $totals['vk'] += $vk !== [] ? 1 : 0;
            $hasMessenger = false;
            foreach (self::CHANNELS as $channel) {
                if ($found[$channel] !== []) {
                    $totals[$channel]++;
                    $hasMessenger = true;
                }
            }
            $totals['any_messenger'] += $hasMessenger ? 1 : 0;
            $totals['none'] += (! $hasMessenger && $emails === [] && $vk === []) ? 1 : 0;

            $rows[] = [
                $clinic->id, $clinic->name, $clinic->city?->name,
                implode(' ', array_keys($mobiles)),
                implode(' ', array_unique($found['telegram'])), implode(' ', array_unique($found['whatsapp'])), implode(' ', array_unique($found['max'])),
                implode(' ', $vk), implode(' ', $emails),
            ];
        }

        $this->table(['Показатель', 'Клиник'], [
            ['Опубликованных клиник', $totals['clinics']],
            ['С мобильным номером', $totals['mobile']],
            ['Есть Telegram', $totals['telegram']],
            ['Есть WhatsApp', $totals['whatsapp']],
            ['Есть MAX', $totals['max']],
            ['Хотя бы один мессенджер', $totals['any_messenger']],
            ['ВКонтакте', $totals['vk']],
            ['E-mail', $totals['email']],
            ['Ни мессенджера, ни ВК, ни e-mail', $totals['none']],
        ]);
        $this->table(['Канал', 'Номеров проверено', 'Найдено', 'Осталось проверить'], array_map(
            fn (string $channel) => [$channel, $progress[$channel]['checked'], $progress[$channel]['found'], $progress[$channel]['pending']],
            self::CHANNELS,
        ));

        if ($this->option('csv')) {
            $path = 'reports/clinic-channels-'.now()->format('Y-m-d-His').'.csv';
            $out = fopen('php://temp', 'r+');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['ID', 'Клиника', 'Город', 'Мобильные', 'Telegram', 'WhatsApp', 'MAX', 'ВКонтакте', 'E-mail'], ';');
            foreach ($rows as $row) {
                fputcsv($out, $row, ';');
            }
            rewind($out);
            Storage::disk('local')->put($path, (string) stream_get_contents($out));
            fclose($out);
            $this->info('CSV: '.Storage::disk('local')->path($path));
        }

        return self::SUCCESS;
    }
}
