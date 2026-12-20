<?php
/**
 * Łączy ustawienia lokalne z produkcyjnymi (patrz src/Deploy/SettingsMerge.php). Wywołuje go deploy.sh.
 *
 *   php bin/settings-sync.php --local . --prod DIR --out DIR [--base DIR] [--choices FILE] [--pull] [--json] [--ask]
 *
 * --out     tu trafia komplet połączonych ustawień (stories.json, slides/, plugins/)
 * --base    ustawienia z ostatniej synchronizacji; bez niego każda różnica jest konfliktem
 * --choices JSON {"plugins/x.json: enabled": "local"|"prod"} — rozstrzygnięcia konfliktów (domyślnie produkcja)
 * --ask     pyta o każdy konflikt w terminalu
 * --json    podsumowanie jako JSON (dla edytora), inaczej tekst
 */
require dirname(__DIR__) . '/vendor/autoload.php';

use Swagnar\Igapi\Deploy\SettingsMerge;

$opts = getopt('', ['local:', 'prod:', 'out:', 'base:', 'choices:', 'pull', 'json', 'ask']);
foreach (['local', 'prod', 'out'] as $required) {
    if (!isset($opts[$required])) {
        fwrite(STDERR, "Brak --{$required}\n");
        exit(2);
    }
}
$choices = isset($opts['choices']) && is_file($opts['choices'])
    ? (json_decode((string) file_get_contents($opts['choices']), true) ?: [])
    : [];
$pull = isset($opts['pull']);

$run = function (array $choices) use ($opts): array {
    if (is_dir($opts['out'])) {
        removeTree($opts['out']);
    }
    mkdir($opts['out'], 0775, true);
    return (new SettingsMerge($choices))->mergeDirs($opts['base'] ?? null, $opts['local'], $opts['prod'], $opts['out']);
};

try {
    $summary = $run($choices);
    if (isset($opts['ask']) && $summary['conflicts']) {
        echo "\nTo samo pole zmieniono lokalnie i na produkcji — którą wersję zostawić?\n";
        foreach ($summary['conflicts'] as $c) {
            echo "\n  {$c['path']}\n";
            echo '    [p] produkcja: ' . show($c['prod'], $c['prodMissing']) . "\n";
            echo '    [l] lokalna:   ' . show($c['local'], $c['localMissing']) . "\n";
            echo '  Wybór [P/l]: ';
            $answer = strtolower(trim((string) fgets(STDIN)));
            $choices[$c['path']] = $answer === 'l' ? 'local' : 'prod';
        }
        $summary = $run($choices);
    }
} catch (\Throwable $e) {
    fwrite(STDERR, 'BŁĄD: ' . $e->getMessage() . "\n");
    exit(1);
}

if (isset($opts['json'])) {
    echo json_encode($summary + ['pull' => $pull], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), "\n";
    exit(0);
}

$toProd  = array_filter($summary['files'], fn($f) => $f['toProd'] !== null);
$toLocal = array_filter($summary['files'], fn($f) => $f['toLocal'] !== null);
$list    = fn(array $files, string $side) => implode('', array_map(fn($f) => '    ' . describe($f, $side) . "\n", $files));

echo "\n";
if ($pull) {
    echo $toLocal ? "Z produkcji do Twojej lokalnej kopii:\n" . $list($toLocal, 'toLocal') : "Na produkcji nie ma nic nowego.\n";
    if ($toProd) {
        echo "Twoje lokalne zmiany zostają (pójdą przy następnym deployu):\n" . $list($toProd, 'toProd');
    }
} else {
    echo "Kod: wysyłam aktualną wersję.\n";
    echo $toProd ? "Ustawienia na produkcję:\n" . $list($toProd, 'toProd') : "Ustawienia na produkcji: bez zmian.\n";
    if ($toLocal) {
        echo "Z produkcji do Twojej lokalnej kopii (zmiany z panelu):\n" . $list($toLocal, 'toLocal');
    }
}
if ($summary['newInPlan']) {
    echo 'Nowe w planie publikacji jako wyłączone (włącz w panelu): ' . implode(', ', $summary['newInPlan']) . "\n";
}
foreach ($summary['conflicts'] as $c) {
    echo "Konflikt {$c['path']}: zostaje wersja " . ($c['choice'] === 'local' ? 'lokalna' : 'z produkcji') . "\n";
}

function describe(array $f, string $side): string
{
    if ($f['deleted']) {
        return "{$f['file']} (usunięty)";
    }
    if ($f[$side === 'toProd' ? 'newOnProd' : 'newLocally']) {
        return "{$f['file']} (nowy)";
    }
    $keys = $f[$side];
    return $f['file'] . ($keys ? ' (' . implode(', ', $keys) . ')' : '');
}

function show(mixed $value, bool $missing): string
{
    if ($missing) {
        return '(brak)';
    }
    $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return mb_strlen($json) > 100 ? mb_substr($json, 0, 100) . '…' : $json;
}

function removeTree(string $dir): void
{
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
        $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
    }
    rmdir($dir);
}
