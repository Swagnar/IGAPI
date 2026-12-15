<?php
namespace Swagnar\Igapi\Plugins;

use Swagnar\Igapi\Contracts\AbstractPlugin;
use Swagnar\Igapi\Helper\Console;
use Swagnar\Igapi\Http\JsonClient;
use RuntimeException;

/**
 * Podatności (CVE) opublikowane w tym roku i ile z nich ma ocenę CVSS ≥ 9,0 — NVD (NIST), bez odrzuconych.
 *
 * Filtr cvssV3Severity=CRITICAL w API NVD się do tego nie nadaje: obejmuje tylko oceny samego NIST, a ten od
 * kwietnia 2026 nie ocenia większości CVE (zgłaszający robią to sami). Dlatego czytamy wszystkie rekordy i bierzemy
 * najwyższą ocenę CVSS 3.x/4.0 z każdego, niezależnie od tego, kto ją wystawił.
 *
 * Rok to ponad 100 tys. rekordów, więc stan (CVE → miesiąc i ocena) leży w cache/cve/<rok>.json: pierwsze
 * pobranie idzie miesiącami (kilkanaście minut, po przerwaniu rusza od ostatniego zapisanego miesiąca), a każde
 * kolejne dociąga tylko rekordy zmienione od poprzedniego. Wygląd — plugins/cve.json.
 */
class CvePlugin extends AbstractPlugin
{
    private const URL = 'https://services.nvd.nist.gov/rest/json/cves/2.0';
    private const DIR = ROOT_DIR . '/cache/cve';

    /** API pozwala na 2000, ale zdekodowana strona zajmowałaby wtedy ponad 100 MB pamięci */
    private const PER_PAGE = 1000;

    /** Najdłuższy zakres dat, jaki przyjmuje API, to 120 dni — z zapasem */
    private const MAX_RANGE = 100 * 86400;

    private const CRITICAL = 90;   // ocena × 10
    private const ATTEMPTS = 4;

    private const MONTHS = ['sty', 'lut', 'mar', 'kwi', 'maj', 'cze', 'lip', 'sie', 'wrz', 'paź', 'lis', 'gru'];

    private float $lastRequest = 0;

    public function __construct(private readonly JsonClient $http)
    {
        Console::boot("CvePlugin zainicjalizowany");
    }

    public function getLabel(): string { return 'Podatności CVE'; }

    public function getCredit(): string { return 'NVD (NIST)'; }

    public function fetchData(): array
    {
        $now   = time();
        $year  = (int) gmdate('Y', $now);
        $state = $this->load($year) ?? ['since' => $now, 'built' => gmmktime(0, 0, 0, 1, 1, $year), 'cves' => []];

        if ($state['built'] < $state['since']) {
            // Edytor (php -S) obsługuje jedno zapytanie naraz — kilkanaście minut pobierania by go zablokowało
            if (PHP_SAPI === 'cli-server') {
                throw new RuntimeException('NVD: brak zebranych danych za ten rok — uruchom najpierw php run.php');
            }
            Console::plugin("CvePlugin: pierwsze pobranie CVE z {$year} roku — potrwa kilkanaście minut...");
        }
        while ($state['built'] < $state['since']) {
            $end = min(gmmktime(0, 0, 0, (int) gmdate('n', $state['built']) + 1, 1, $year), $state['since']);
            $this->collect($state, $year, 'pub', $state['built'], $end);
            $state['built'] = $end;
            $this->save($year, $state);
            Console::plugin('CvePlugin: ' . gmdate('Y-m-d', $end - 1) . ' — razem ' . count($state['cves']));
        }

        // Nowe i zmienione od ostatniego razu (ocena bywa dopisana później, CVE bywa odrzucone); godzina zakładki
        for ($from = $state['since'] - 3600; $from < $now; $from = $to) {
            $to = min($from + self::MAX_RANGE, $now);
            $this->collect($state, $year, 'lastMod', $from, $to);
        }
        $state['since'] = $state['built'] = $now;
        $this->save($year, $state);

        $months = array_fill(1, (int) gmdate('n', $now), [0, 0]);
        foreach ($state['cves'] as $packed) {
            $month = intdiv($packed, 1000);
            if (isset($months[$month])) {
                $months[$month][0]++;
                $months[$month][1] += $packed % 1000 >= self::CRITICAL ? 1 : 0;
            }
        }
        $total    = array_sum(array_column($months, 0));
        $critical = array_sum(array_column($months, 1));
        Console::success("CvePlugin: {$total} CVE w {$year} roku, {$critical} z oceną co najmniej 9,0");
        return ['year' => $year, 'asOf' => date('Y-m-d', $now), 'total' => $total, 'critical' => $critical, 'months' => $months];
    }

    /** Pola dla plugins/cve.json: obie liczby i słupki miesięcy z wyróżnioną częścią krytyczną. */
    public function present(array $data): array
    {
        $num  = fn(int $v) => number_format($v, 0, ',', ' ');
        $bars = [];
        foreach ($data['months'] as $month => [$count, $critical]) {
            $bars[] = ['label' => self::MONTHS[$month - 1], 'value' => $count, 'part' => $critical, 'tick' => true];
        }

        return [
            'totalText'    => $num($data['total']),
            'criticalText' => $num($data['critical']),
            'bars'         => $bars,
        ] + $data;
    }

    /** Wszystkie strony CVE z zakresu dat [$from, $to] do stanu; $by: 'pub' (publikacja) albo 'lastMod' (zmiana). */
    private function collect(array &$state, int $year, string $by, int $from, int $to): void
    {
        $start = 0;
        do {
            $page  = $this->page([
                'resultsPerPage'  => self::PER_PAGE,
                'startIndex'      => $start,
                "{$by}StartDate"  => gmdate('Y-m-d\TH:i:s.000', $from),
                "{$by}EndDate"    => gmdate('Y-m-d\TH:i:s.999', $to - 1),
            ]);
            $items = $page['vulnerabilities'] ?? [];
            $total = (int) ($page['totalResults'] ?? throw new RuntimeException('NVD: odpowiedź bez totalResults'));
            foreach ($items as ['cve' => $cve]) {
                $published = (string) $cve['published'];
                if ((int) substr($published, 0, 4) !== $year || ($cve['vulnStatus'] ?? '') === 'Rejected') {
                    unset($state['cves'][$cve['id']]);
                    continue;
                }
                $state['cves'][$cve['id']] = (int) substr($published, 5, 2) * 1000 + $this->score($cve['metrics'] ?? []);
            }
            $start += count($items);
            if (!$items && $start < $total) {
                throw new RuntimeException("NVD: niepełna odpowiedź ({$start} z {$total})");
            }
        } while ($start < $total);
    }

    /** Najwyższa ocena CVSS 3.x/4.0 × 10 (0 = brak); wersja 2 ma inną skalę zagrożeń, więc się nie liczy. */
    private function score(array $metrics): int
    {
        $best = 0;
        foreach ($metrics as $version => $scores) {
            if (!preg_match('/^cvssMetricV[34]/', (string) $version)) {
                continue;
            }
            foreach ($scores as $s) {
                $best = max($best, (int) round((float) ($s['cvssData']['baseScore'] ?? 0) * 10));
            }
        }
        return $best;
    }

    /** Jedno zapytanie: NVD prosi o 6 s przerwy, a pod obciążeniem odsyła 403/503 — ponawiamy z rosnącą przerwą. */
    private function page(array $params): array
    {
        $key = trim((string) ($_ENV['NVD_API_KEY'] ?? ''));
        for ($attempt = 1; ; $attempt++) {
            $this->pause(($key !== '' ? 1 : 6) - (microtime(true) - $this->lastRequest));
            try {
                return $this->http->get(self::URL . '?' . http_build_query($params), $key !== '' ? ["apiKey: {$key}"] : []);
            } catch (RuntimeException $e) {
                if ($attempt >= self::ATTEMPTS) {
                    throw $e;
                }
                Console::warn("CvePlugin: {$e->getMessage()} — ponawiam");
                $this->pause(15 * $attempt);
            } finally {
                $this->lastRequest = microtime(true);
            }
        }
    }

    protected function pause(float $seconds): void
    {
        if ($seconds > 0) {
            usleep((int) ($seconds * 1e6));
        }
    }

    private function load(int $year): ?array
    {
        $state = json_decode((string) @file_get_contents(self::DIR . "/{$year}.json"), true);
        return is_array($state) && isset($state['since'], $state['built'], $state['cves']) ? $state : null;
    }

    private function save(int $year, array $state): void
    {
        if (!is_dir(self::DIR)) {
            mkdir(self::DIR, 0775, true);
        }
        $file = self::DIR . "/{$year}.json";
        file_put_contents($file . '.tmp', json_encode($state));
        rename($file . '.tmp', $file);
    }
}
