<?php

namespace App\Services\ClinicPhotos;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class HarnessImageClient
{
    public function __construct(
        private readonly string $baseUrl,
        private readonly ?string $apiKey,
        private readonly string $model,
        private int $pollDelaySeconds = 3,
        private readonly int $maxWaitSeconds = 240,
    ) {}

    public static function fromConfig(): self
    {
        return new self(
            rtrim((string) config('services.harness.base_url'), '/'),
            config('services.harness.api_key') ?: null,
            (string) config('services.harness.image_model', 'media-z-image-turbo'),
        );
    }

    public function configured(): bool
    {
        return $this->baseUrl !== '' && filled($this->apiKey);
    }

    public function withPollDelaySeconds(int $seconds): self
    {
        $clone = clone $this;
        $clone->pollDelaySeconds = max(0, $seconds);

        return $clone;
    }

    /**
     * @param  array<string, mixed>  $params
     */
    public function generate(string $prompt, array $params = []): string
    {
        if (! $this->configured()) {
            throw new RuntimeException('Сервис генерации изображений не настроен.');
        }

        $create = $this->http()->post("{$this->baseUrl}/v1/media/generations", [
            'model' => $this->model,
            'prompt' => $prompt,
            'params' => $params,
        ]);

        if (! $create->successful()) {
            throw new RuntimeException('Не удалось создать задачу генерации изображения (HTTP '.$create->status().').');
        }

        /** @var array<string, mixed> $body */
        $body = $create->json();
        $id = $body['id'] ?? null;
        if (! is_string($id) || $id === '') {
            throw new RuntimeException('Сервис генерации не вернул идентификатор задачи.');
        }

        $deadline = time() + $this->maxWaitSeconds;
        $status = (string) ($body['status'] ?? 'pending');

        while (! in_array($status, ['completed', 'failed', 'cancelled', 'expired'], true)) {
            if (time() >= $deadline) {
                throw new RuntimeException('Превышено время ожидания генерации изображения.');
            }

            if ($this->pollDelaySeconds > 0) {
                sleep($this->pollDelaySeconds);
            }

            $poll = $this->http()->get("{$this->baseUrl}/v1/media/generations/{$id}");
            if (! $poll->successful()) {
                throw new RuntimeException('Не удалось проверить статус генерации (HTTP '.$poll->status().').');
            }

            /** @var array<string, mixed> $pollBody */
            $pollBody = $poll->json();
            $status = (string) ($pollBody['status'] ?? 'failed');
            $body = $pollBody;
        }

        if ($status !== 'completed') {
            $message = is_string($body['error'] ?? null) ? $body['error'] : "Генерация завершилась со статусом «{$status}».";

            throw new RuntimeException($message);
        }

        $output = $body['output'] ?? null;
        if (! is_array($output) || ! isset($output[0]) || ! is_array($output[0])) {
            throw new RuntimeException('Сервис генерации не вернул URL изображения.');
        }

        $url = $output[0]['url'] ?? null;
        if (! is_string($url) || $url === '') {
            throw new RuntimeException('Сервис генерации не вернул URL изображения.');
        }

        $image = $this->http()->get($url);
        if (! $image->successful()) {
            throw new RuntimeException('Не удалось скачать сгенерированное изображение.');
        }

        return $image->body();
    }

    private function http(): PendingRequest
    {
        return Http::withToken((string) $this->apiKey)
            ->acceptJson()
            ->timeout(120);
    }
}
