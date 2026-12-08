<?php

namespace App\Console\Commands;

use App\Models\Specialty;
use App\Repositories\Contracts\CatalogRepository;
use App\Services\ClinicPhotos\ClinicPhotoEncoder;
use App\Services\ClinicPhotos\HarnessImageClient;
use App\Services\Seo;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

class GenerateSpecialtyCovers extends Command
{
    protected $signature = 'specialties:generate-covers
        {--slug=* : only these slugs}
        {--force : replace covers already generated}';

    protected $description = 'Generate topical AI cover images for specialties via harness.';

    public function handle(HarnessImageClient $client, ClinicPhotoEncoder $encoder): int
    {
        $slugFilter = array_values(array_filter(array_map('strval', (array) $this->option('slug'))));
        $force = (bool) $this->option('force');

        $query = Specialty::query()->orderBy('sort')->orderBy('id');
        if ($slugFilter !== []) {
            $query->whereIn('slug', $slugFilter);
        }

        $generated = 0;
        $skipped = 0;
        $failed = 0;

        foreach ($query->get() as $specialty) {
            if ($this->shouldSkip($specialty, $force)) {
                $skipped++;

                continue;
            }

            try {
                $this->generateFor($specialty, $client, $encoder);
                $generated++;
                $this->line("OK {$specialty->slug}");
            } catch (Throwable $e) {
                $failed++;
                $this->warn("{$specialty->slug}: {$e->getMessage()}");
            }
        }

        app(CatalogRepository::class)->flush();
        Seo::flush();

        $this->info("Generated: {$generated}, skipped: {$skipped}, failed: {$failed}.");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function shouldSkip(Specialty $specialty, bool $force): bool
    {
        $path = $specialty->cover_path;

        return is_string($path)
            && str_starts_with($path, 'specialty-covers/ai-')
            && ! $force;
    }

    private function generateFor(Specialty $specialty, HarnessImageClient $client, ClinicPhotoEncoder $encoder): void
    {
        $slug = $specialty->slug;
        $prompts = config('specialty-covers.prompts', []);
        $subject = $prompts[$slug] ?? str_replace(
            '{name}',
            $specialty->name,
            (string) config('specialty-covers.default', '{name}, dentistry'),
        );
        $prompt = $subject.(string) config('specialty-covers.common', '');
        $seed = crc32($slug) % 2147483647;

        $binary = $client->generate($prompt, [
            'aspect' => (string) config('specialty-covers.aspect', '4:3'),
            'resolution' => (string) config('specialty-covers.resolution', '1K'),
            'negative' => (string) config('specialty-covers.negative', ''),
            'seed' => $seed,
        ]);

        $webp = $encoder->encodeFull(
            $binary,
            (int) config('specialty-covers.max_width', 1200),
            (int) config('specialty-covers.webp_quality', 82),
        );

        $path = 'specialty-covers/ai-'.$slug.'-'.Str::lower(Str::random(8)).'.webp';
        Storage::disk('public')->put($path, $webp, ['Content-Type' => 'image/webp']);

        $oldPath = $specialty->cover_path;
        $specialty->update(['cover_path' => $path]);

        if (is_string($oldPath) && $oldPath !== $path && str_starts_with($oldPath, 'specialty-covers/')) {
            Storage::disk('public')->delete($oldPath);
        }
    }
}
