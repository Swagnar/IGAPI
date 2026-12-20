<?php
namespace Swagnar\Igapi\Deploy;

use RuntimeException;
use Swagnar\Igapi\Template\SlideJson;

/**
 * Łączenie ustawień lokalnych z produkcyjnymi (stories.json, slides/*.json, plugins/*.json) — jak git merge, pole po polu.
 *
 * Punktem odniesienia jest „baza”: ustawienia z chwili ostatniej synchronizacji z produkcją (deploy albo pobranie).
 * Co od tamtej pory zmieniło się tylko lokalnie (np. wygląd pluginu), idzie na produkcję. Co zmieniło się tylko
 * na produkcji (np. "enabled" przełączone w panelu), zostaje i trafia do lokalnej kopii. Gdy to samo pole zmieniono
 * w obu miejscach inaczej — konflikt: wygrywa wybór z $choices, a bez wyboru produkcja.
 *
 * Bez bazy (nie wiadomo, kto co zmienił) każda różnica jest konfliktem.
 */
final class SettingsMerge
{
    public const STORIES = 'stories.json';
    public const DIRS    = ['slides', 'plugins'];

    /** Brak pola / brak pliku */
    private static object $missing;
    /** Baza nieznana */
    private static object $unknown;

    /** @var list<array{path: string, prod: mixed, local: mixed, choice: string}> */
    private array $conflicts = [];

    /** @param array<string, 'local'|'prod'> $choices ścieżka konfliktu → wybrana wersja */
    public function __construct(private readonly array $choices = []) {}

    /**
     * @param ?string $baseDir null = baza nieznana
     * @return array{files: list<array>, conflicts: list<array>, newInPlan: list<string>}
     */
    public function mergeDirs(?string $baseDir, string $localDir, string $prodDir, string $outDir): array
    {
        $files     = [];
        $newInPlan = [];
        foreach ($this->names($baseDir, $localDir, $prodDir) as $name) {
            $base  = $baseDir === null ? self::unknown() : self::read("{$baseDir}/{$name}");
            $local = self::read("{$localDir}/{$name}");
            $prod  = self::read("{$prodDir}/{$name}");

            $result = $name === self::STORIES
                ? $this->mergeStories($base, $local, $prod, $newInPlan)
                : $this->merge($base, $local, $prod, $name);

            // W planie publikacji pokazujemy zmienione slajdy (po id), a nie numery pozycji
            $keyed   = fn($v) => $name === self::STORIES && is_array($v) && array_is_list($v) ? array_column($v, null, 'id') : $v;
            $toProd  = self::changedKeys($keyed($prod), $keyed($result));
            $toLocal = self::changedKeys($keyed($local), $keyed($result));
            if ($name === self::STORIES && $toProd === [] && !self::same($prod, $result) && is_array($prod)) {
                $toProd = ['kolejność'];
            }
            if ($name === self::STORIES && $toLocal === [] && !self::same($local, $result) && is_array($local)) {
                $toLocal = ['kolejność'];
            }
            $files[] = ['file' => $name, 'toProd' => $toProd, 'toLocal' => $toLocal, 'deleted' => $result === self::missing(),
                'newOnProd' => $prod === self::missing(), 'newLocally' => $local === self::missing()];

            if ($result === self::missing()) {
                continue;
            }
            $target = "{$outDir}/{$name}";
            if (!is_dir(dirname($target))) {
                mkdir(dirname($target), 0775, true);
            }
            // Bez zmian względem którejś strony — zostawiamy jej plik bajt w bajt (formatowanie, końce linii)
            $raw = match (true) {
                $toLocal === null => file_get_contents("{$localDir}/{$name}"),
                $toProd === null  => file_get_contents("{$prodDir}/{$name}"),
                default           => SlideJson::encode($result),
            };
            file_put_contents($target, $raw);
        }

        return [
            'files'     => array_values(array_filter($files, fn($f) => $f['toProd'] !== null || $f['toLocal'] !== null)),
            'conflicts' => $this->conflicts,
            'newInPlan' => $newInPlan,
        ];
    }

    /** Trójstronne łączenie dwóch wersji JSON względem bazy. */
    public function merge(mixed $base, mixed $local, mixed $prod, string $path): mixed
    {
        if (self::same($local, $prod)) {
            return $local;
        }
        if ($base !== self::unknown()) {
            if (self::same($local, $base)) {
                return $prod;
            }
            if (self::same($prod, $base)) {
                return $local;
            }
        }

        // Obie strony zmieniły — schodzimy głębiej: obiekty pole po polu, listy tej samej długości element po elemencie
        $baseOk = fn(callable $is) => $base === self::unknown() || $is($base);
        if (self::isMap($local) && self::isMap($prod) && $baseOk(self::isMap(...))) {
            $out = [];
            foreach (array_unique([...array_keys($local), ...array_keys($prod)]) as $key) {
                $value = $this->merge(
                    $base === self::unknown() ? $base : (array_key_exists($key, $base) ? $base[$key] : self::missing()),
                    array_key_exists($key, $local) ? $local[$key] : self::missing(),
                    array_key_exists($key, $prod) ? $prod[$key] : self::missing(),
                    self::join($path, $key),
                );
                if ($value !== self::missing()) {
                    $out[$key] = $value;
                }
            }
            return $out;
        }
        if (is_array($local) && array_is_list($local) && is_array($prod) && array_is_list($prod)
            && count($local) === count($prod) && $baseOk(fn($b) => is_array($b) && array_is_list($b) && count($b) === count($local))) {
            $out = [];
            foreach ($local as $i => $item) {
                $out[] = $this->merge($base === self::unknown() ? $base : $base[$i], $item, $prod[$i], self::join($path, (string) $i));
            }
            return $out;
        }

        return $this->conflict($path, $local, $prod);
    }

    /**
     * stories.json — lista wpisów {id, enabled, days}: łączymy wpisy po id, kolejność bierzemy ze strony, która ją zmieniła
     * (obie — produkcja). Wpis nowy lokalnie trafia na koniec jako wyłączony: włącza się go w panelu.
     */
    private function mergeStories(mixed $base, mixed $local, mixed $prod, array &$newInPlan): mixed
    {
        if (self::same($local, $prod)) {
            return $local;
        }
        if ($local === self::missing() || $prod === self::missing()) {
            return $this->merge($base, $local, $prod, self::STORIES);
        }
        $byId  = fn($list) => $list === self::unknown() || $list === self::missing() ? $list : array_column($list, null, 'id');
        $order = fn($list) => $list === self::unknown() || $list === self::missing() ? $list : array_column($list, 'id');

        $merged = $this->merge($byId($base), $byId($local), $byId($prod), self::STORIES);

        $ids = match (true) {
            $base !== self::unknown() && $base !== self::missing() && self::same($order($prod), $order($base)) => $order($local),
            default => $order($prod),
        };
        $ids = [...$ids, ...$order($local)];

        $out = [];
        foreach (array_unique($ids) as $id) {
            if (!isset($merged[$id])) {
                continue;
            }
            $entry = $merged[$id];
            $isNew = !isset($byId($prod)[$id]) && ($base === self::unknown() || $base === self::missing() || !isset($byId($base)[$id]));
            if ($isNew && ($entry['enabled'] ?? true) !== false) {
                $entry['enabled'] = false;
                $newInPlan[] = $id;
            }
            $out[] = $entry;
        }
        return $out;
    }

    private function conflict(string $path, mixed $local, mixed $prod): mixed
    {
        $choice = ($this->choices[$path] ?? 'prod') === 'local' ? 'local' : 'prod';
        $this->conflicts[] = [
            'path'   => $path,
            'local'  => $local === self::missing() ? null : $local,
            'prod'   => $prod === self::missing() ? null : $prod,
            'localMissing' => $local === self::missing(),
            'prodMissing'  => $prod === self::missing(),
            'choice' => $choice,
        ];
        return $choice === 'local' ? $local : $prod;
    }

    /** @return ?list<string> null = bez zmian; lista zmienionych pól najwyższego poziomu (pusta = cały plik) */
    private static function changedKeys(mixed $from, mixed $to): ?array
    {
        if (self::same($from, $to)) {
            return null;
        }
        if (!self::isMap($from) || !self::isMap($to)) {
            return [];
        }
        $keys = [];
        foreach (array_unique([...array_keys($from), ...array_keys($to)]) as $key) {
            if (!array_key_exists($key, $from) || !array_key_exists($key, $to) || !self::same($from[$key], $to[$key])) {
                $keys[] = (string) $key;
            }
        }
        return $keys;
    }

    /** @return list<string> */
    private function names(?string ...$dirs): array
    {
        $names = [];
        foreach (array_filter($dirs) as $dir) {
            if (is_file("{$dir}/" . self::STORIES)) {
                $names[] = self::STORIES;
            }
            foreach (self::DIRS as $sub) {
                foreach (glob("{$dir}/{$sub}/*.json") ?: [] as $file) {
                    $names[] = $sub . '/' . basename($file);
                }
            }
        }
        $names = array_unique($names);
        sort($names);
        return $names;
    }

    private static function read(string $file): mixed
    {
        if (!is_file($file)) {
            return self::missing();
        }
        $data = json_decode((string) file_get_contents($file), true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new RuntimeException("{$file}: nieprawidłowy JSON (" . json_last_error_msg() . ')');
        }
        return $data;
    }

    private static function same(mixed $a, mixed $b): bool
    {
        return self::normalize($a) === self::normalize($b);
    }

    /** Kolejność pól w obiekcie nie ma znaczenia, kolejność w liście — ma. */
    private static function normalize(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $value = array_map(self::normalize(...), $value);
        if (!array_is_list($value)) {
            ksort($value);
        }
        return $value;
    }

    private static function isMap(mixed $v): bool
    {
        return is_array($v) && ($v === [] || !array_is_list($v));
    }

    private static function join(string $path, string|int $key): string
    {
        return str_contains($path, '.json') && !str_contains($path, ': ') ? "{$path}: {$key}" : "{$path}.{$key}";
    }

    public static function missing(): object
    {
        return self::$missing ??= new \stdClass();
    }

    public static function unknown(): object
    {
        return self::$unknown ??= new \stdClass();
    }
}
