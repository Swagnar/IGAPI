<?php
namespace Swagnar\Igapi\Template;

use Swagnar\Igapi\Contracts\StoryModule;
use Swagnar\Igapi\Data\DataCache;
use Swagnar\Igapi\Data\DataSource;
use Swagnar\Igapi\Data\SourceStore;
use Swagnar\Igapi\Helper\Console;
use Swagnar\Igapi\Http\JsonClient;
use Swagnar\Igapi\Modules\PalestineModule;
use Swagnar\Igapi\Modules\RemembranceModule;
use RuntimeException;

/**
 * Plan publikacji — stories.json: kolejność slajdów i które są włączone.
 *
 *   [ { "id": "palestine", "enabled": true }, { "id": "kosmos", "enabled": true }, … ]
 *
 * id to moduł z kodu (CODE_MODULES) albo nazwa pliku slides/<id>.json. CRON publikuje tylko włączone,
 * w tej kolejności; nowy slajd z edytora trafia tu jako wyłączony.
 *
 * Opcjonalne "days" — slajd wychodzi tylko w te dni tygodnia, po przecinku: "sun" albo "mon,thu" (DAYS).
 */
final class Playlist
{
    /** Slajdy rysowane kodem (np. tło z kropek w Palestynie) — nie da się ich opisać w JSON */
    public const CODE_MODULES = [
        'palestine'   => PalestineModule::class,
        'remembrance' => RemembranceModule::class,
    ];

    /** Dni tygodnia w polu "days" → numer dnia jak w date('N') */
    private const DAYS = ['mon' => 1, 'tue' => 2, 'wed' => 3, 'thu' => 4, 'fri' => 5, 'sat' => 6, 'sun' => 7];

    /** @param list<array{id: string, enabled: bool, days?: string}> $entries */
    public function __construct(
        private readonly string $file,
        private array $entries,
    ) {}

    public static function fromFile(string $file): self
    {
        $entries = is_file($file) ? json_decode((string) file_get_contents($file), true) : [];
        if (!is_array($entries) || !array_is_list($entries)) {
            throw new RuntimeException("Nieprawidłowy plan publikacji: {$file} (" . json_last_error_msg() . ')');
        }

        $entries = array_map(fn($e) => [
            'id'      => (string) ($e['id'] ?? throw new RuntimeException("{$file}: wpis bez pola 'id'")),
            'enabled' => (bool) ($e['enabled'] ?? true),
        ] + (isset($e['days']) ? ['days' => (string) $e['days']] : []), $entries);

        return new self($file, $entries);
    }

    /** @return list<array{id: string, enabled: bool, days?: string}> */
    public function entries(): array
    {
        return $this->entries;
    }

    /**
     * Nowa kolejność i włączenia z edytora; dni tygodnia edytuje się w pliku, więc zostają te, które były.
     * @param list<array{id: string, enabled: bool}> $entries
     */
    public function replace(array $entries): void
    {
        $ids = array_column($entries, 'id');
        if (count($ids) !== count(array_unique($ids))) {
            throw new RuntimeException('Plan publikacji: ten sam slajd występuje dwa razy');
        }
        $days = array_column($this->entries, 'days', 'id');
        $this->entries = array_map(fn($e) => ['id' => (string) $e['id'], 'enabled' => (bool) $e['enabled']]
            + (isset($days[$e['id']]) ? ['days' => $days[$e['id']]] : []), $entries);
    }

    public function add(string $id, bool $enabled): void
    {
        if (!in_array($id, array_column($this->entries, 'id'), true)) {
            $this->entries[] = ['id' => $id, 'enabled' => $enabled];
        }
    }

    public function save(): void
    {
        file_put_contents($this->file, SlideJson::encode($this->entries));
    }

    /**
     * Czy wpis wychodzi danego dnia ($weekday jak w date('N')); bez "days" — codziennie.
     * @param array{id: string, enabled: bool, days?: string} $entry
     */
    public static function runsOn(array $entry, int $weekday): bool
    {
        if (!isset($entry['days'])) {
            return true;
        }
        $days = array_map(
            fn($d) => self::DAYS[strtolower(trim($d))] ?? throw new RuntimeException("nieznany dzień '{$d}' w days (dostępne: " . implode(', ', array_keys(self::DAYS)) . ')'),
            explode(',', $entry['days']),
        );
        return in_array($weekday, $days, true);
    }

    public static function isCode(string $id): bool
    {
        return isset(self::CODE_MODULES[$id]);
    }

    /**
     * Moduły do uruchomienia dziś przez CRON — włączone, z pasującym dniem tygodnia, w kolejności z planu, kluczowane id slajdu.
     * Wpis bez modułu/pliku jest logowany i pomijany. $store — wspólne dane wszystkich slajdów (i strony WWW).
     *
     * @param array<string, DataSource> $sources
     * @return array<string, StoryModule>
     */
    public function modules(string $slidesDir, JsonClient $http, array $sources, DataCache $cache, ?SourceStore $store = null): array
    {
        $modules = [];
        foreach ($this->entries as $entry) {
            if (!$entry['enabled']) {
                continue;
            }

            $id = $entry['id'];
            try {
                if (!self::runsOn($entry, (int) date('N'))) {
                    Console::info("Plan publikacji: {$id} wychodzi tylko w wybrane dni ({$entry['days']}) — dziś pomijam");
                    continue;
                }
            } catch (RuntimeException $e) {
                Console::error("Plan publikacji: {$id} — {$e->getMessage()} — pomijam");
                continue;
            }

            if (self::isCode($id)) {
                $class     = self::CODE_MODULES[$id];
                $modules[$id] = new $class($http);
            } elseif (is_file("{$slidesDir}/{$id}.json")) {
                $modules[$id] = TemplateModule::fromFile("{$slidesDir}/{$id}.json", $sources, $cache, store: $store);
            } else {
                Console::error("Plan publikacji: brak modułu ani slides/{$id}.json — pomijam");
            }
        }
        return $modules;
    }
}
