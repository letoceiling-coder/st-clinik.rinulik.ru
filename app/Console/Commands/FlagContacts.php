<?php

namespace App\Console\Commands;

use App\Models\OrganizationContact;
use App\Services\Offers\ContactValidator;
use Illuminate\Console\Command;

class FlagContacts extends Command
{
    protected $signature = 'outreach:flag-contacts {--apply : Сохранить статусы в БД}';

    protected $description = 'Проверяет синтаксис контактов outreach (без сети)';

    public function handle(ContactValidator $validator): int
    {
        $counts = [];
        $examples = [];
        $apply = (bool) $this->option('apply');

        OrganizationContact::query()
            ->whereIn('type', ['telegram', 'vk', 'max', 'email'])
            ->orderBy('id')
            ->chunkById(200, function ($rows) use ($validator, &$counts, &$examples, $apply): void {
                foreach ($rows as $contact) {
                    $channel = (string) $contact->type;
                    $syntax = $validator->syntax($channel, (string) $contact->value);
                    $status = $syntax['status'];
                    $counts[$status] = ($counts[$status] ?? 0) + 1;
                    if (count($examples) < 20) {
                        $examples[] = "{$channel}: {$contact->value} → {$status}";
                    }
                    if ($apply) {
                        $contact->forceFill([
                            'check_status' => $status,
                            'check_note' => $syntax['note'],
                            'checked_at' => now(),
                        ]);
                        if ($status === 'service') {
                            $contact->do_not_contact = true;
                            $contact->check_note = $contact->check_note ?? 'служебная ссылка агрегатора';
                        }
                        $contact->save();
                    }
                }
            });

        foreach ($counts as $status => $count) {
            $this->line("{$status}: {$count}");
        }
        foreach ($examples as $line) {
            $this->line("  {$line}");
        }
        $this->info($apply ? 'Изменения сохранены.' : 'Пробный прогон (без --apply ничего не изменено).');

        return self::SUCCESS;
    }
}
