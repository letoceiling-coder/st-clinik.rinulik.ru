<?php

/**
 * Проверяет, что в .claude/skills лежат ровно ожидаемые навыки
 * и у каждого SKILL.md есть frontmatter и обязательные разделы.
 */
$root = dirname(__DIR__, 2);
$skillsDir = $root.DIRECTORY_SEPARATOR.'.claude'.DIRECTORY_SEPARATOR.'skills';

$expected = [
    'laravel-best-practices',
    'mirklinik-architecture',
    'database-engineering',
    'redis-queue-engineering',
    'api-integration-engineering',
    'inertia-react-development',
    'design-system',
    'react-component-engineering',
    'responsive-mobile-ux',
    'interactive-ui-engineering',
    'testing-best-practices',
    'qa-test-strategy',
    'playwright-e2e-testing',
    'visual-regression-testing',
    'bug-hunting-and-fixing',
    'integration-contract-testing',
    'security-testing',
    'medical-data-privacy',
    'medical-forms',
    'authentication-authorization',
    'clinic-catalog-engineering',
    'booking-workflow-engineering',
    'payment-engineering',
    'ai-rag-engineering',
    'notifications-engineering',
    'performance-optimization',
    'docker-production-deployment',
    'production-observability',
    'accessibility-engineering',
    'infer-conventions',
];

$sections = [
    '## Назначение',
    '## Когда применять',
    '## Границы',
    '## Порядок работы',
    '## Правила',
    '## Ориентиры в коде',
    '## Типичные ошибки',
    '## Проверки',
    '## Контрольный список',
    '## Связанные навыки',
];

$errors = [];

if (! is_dir($skillsDir)) {
    fwrite(STDERR, "Нет каталога {$skillsDir}\n");
    exit(1);
}

$found = [];
foreach (scandir($skillsDir) ?: [] as $entry) {
    if ($entry === '.' || $entry === '..') {
        continue;
    }
    $path = $skillsDir.DIRECTORY_SEPARATOR.$entry;
    if (! is_dir($path)) {
        $errors[] = "В .claude/skills лишний файл: {$entry}";

        continue;
    }
    $found[] = $entry;
    $skillFile = $path.DIRECTORY_SEPARATOR.'SKILL.md';
    if (! is_file($skillFile)) {
        $errors[] = "{$entry}: нет SKILL.md";

        continue;
    }
    $text = file_get_contents($skillFile);
    if (! is_string($text) || ! preg_match('/\A---\Rname:\s*([a-z0-9-]+)\Rdescription:\s*.+\R---\R/s', $text, $m)) {
        $errors[] = "{$entry}: нет frontmatter name/description";

        continue;
    }
    if ($m[1] !== $entry) {
        $errors[] = "{$entry}: name во frontmatter равен {$m[1]}";
    }
    foreach ($sections as $section) {
        if (! str_contains($text, $section)) {
            $errors[] = "{$entry}: нет раздела {$section}";
        }
    }
    if (strlen($text) < 800) {
        $errors[] = "{$entry}: SKILL.md короче 800 символов, похоже на заглушку";
    }
}

sort($found);
$expectedSorted = $expected;
sort($expectedSorted);
$missing = array_diff($expectedSorted, $found);
$extra = array_diff($found, $expectedSorted);
foreach ($missing as $name) {
    $errors[] = "Не найден навык {$name}";
}
foreach ($extra as $name) {
    $errors[] = "Лишний навык {$name}";
}

if ($errors !== []) {
    fwrite(STDERR, implode(PHP_EOL, $errors).PHP_EOL);
    exit(1);
}

fwrite(STDOUT, 'Skills OK: '.count($expected).PHP_EOL);
exit(0);
