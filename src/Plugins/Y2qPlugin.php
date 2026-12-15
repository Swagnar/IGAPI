<?php
namespace Swagnar\Igapi\Plugins;

use Swagnar\Igapi\Contracts\AbstractPlugin;
use Swagnar\Igapi\Helper\Console;
use RuntimeException;

/**
 * Y2Q (Q-Day): kiedy komputer kwantowy złamie dzisiejsze szyfrowanie. Daty nikt nie zna, więc pokazujemy medianę
 * prognoz z Metaculusa (faktoryzacja RSA-2048) i ich rozrzut.
 *
 * Liczby są wpisane ręcznie w data/y2q.json: API Metaculusa wymaga konta i nie każdemu oddaje prognozę społeczności.
 * Po pół roku od "checked" run przypomina o aktualizacji. Wygląd — plugins/y2q.json.
 */
class Y2qPlugin extends AbstractPlugin
{
    private const FILE = ROOT_DIR . '/data/y2q.json';

    public function __construct()
    {
        Console::boot("Y2qPlugin zainicjalizowany");
    }

    public function getLabel(): string { return 'Y2Q'; }

    public function getCredit(): string { return 'Metaculus'; }

    public function fetchData(): array
    {
        $data = json_decode((string) @file_get_contents(self::FILE), true);
        if (!isset($data['checked'], $data['median'], $data['low'], $data['high'])) {
            throw new RuntimeException('data/y2q.json: nieprawidłowy JSON albo brak pól');
        }
        if (strtotime($data['checked']) < strtotime('-6 months')) {
            Console::warn("Y2qPlugin: prognozy w data/y2q.json są z {$data['checked']} — sprawdź, czy się nie zmieniły");
        }
        return $data;
    }

    /** Pola dla plugins/y2q.json: rok mediany i rozrzut prognoz. */
    public function present(array $data): array
    {
        $year = fn(string $date) => substr($date, 0, 4);
        return [
            'yearText'  => 'ok. ' . $year($data['median']),
            'rangeText' => 'prognozy: ' . $year($data['low']) . '–' . $year($data['high']),
        ] + $data;
    }
}
