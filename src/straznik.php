<?php
/**
 * Strażnik porannego runu — CRON codziennie o 7:00. Sprawdza w data/today.json, czy run z 6:00 się udał, i wysyła mail
 * na ALERT_EMAIL, gdy nie. Łapie też to, o czym run.php sam nie napisze: że w ogóle nie ruszył albo został ubity.
 *
 *   php src/straznik.php          # gdy wszystko gra, nic nie wypisuje i nic nie wysyła
 *   php src/straznik.php --test   # wysyła próbny mail
 *
 * Leży w src/, bo ten katalog deploy.sh wysyła na serwer w całości.
 */
require_once __DIR__ . '/../bootstrap.php';

use Swagnar\Igapi\Helper\Alert;

/** Co jest nie tak z dzisiejszym wydaniem; null — wszystko gra. */
function runProblem(string $file): ?string
{
    if (!is_file($file)) {
        return "Nie ma pliku z wydaniem: {$file}";
    }
    $run = json_decode((string) file_get_contents($file), true);
    if (!is_array($run) || !is_array($run['slides'] ?? null)) {
        return "Plik z wydaniem jest uszkodzony: {$file}";
    }

    $today = date('Y-m-d');
    $date  = $run['date'] ?? 'nieznanego dnia';
    if ($date !== $today) {
        return "Brak dzisiejszego wydania ({$today}). Ostatnie jest z {$date}.";
    }
    if (!$run['slides']) {
        return 'Dzisiejsze wydanie nie ma żadnego slajdu.';
    }
    // "published" nie obejmuje slajdów, które się nie wygenerowały — te mają ok = false
    $broken = array_column(array_filter($run['slides'], fn($s) => ($s['ok'] ?? false) !== true), 'label');
    if ($broken) {
        return 'Te slajdy się nie wygenerowały: ' . implode(', ', $broken) . '.';
    }
    if (($run['published'] ?? false) !== true) {
        return 'Nie wszystkie slajdy trafiły na Instagram.';
    }
    if (($run['complete'] ?? false) !== true) {
        return 'Story poszło, ale run przerwał się przed końcem i strona jest niepełna.';
    }
    return null;
}

$test    = in_array('--test', $argv, true);
$problem = $test
    ? 'To tylko próba. Strażnik działa i maile dochodzą.'
    : runProblem(($_ENV['WEB_DIR'] ?? ROOT_DIR . '/../swagnar.dev') . '/data/today.json');

if ($problem === null) {
    exit(0);
}

// Wyjście crona cPanel też może wysyłać mailem — piszemy coś tylko, gdy nasz mail nie poszedł
ob_start();
$sent = Alert::send($test ? 'IGAPI: próba strażnika' : 'IGAPI: poranny run się nie udał', $problem);
$log  = ob_get_clean();
if (!$sent) {
    echo "{$problem}\n{$log}";
} elseif ($test) {
    echo $log;
}
exit($sent ? 0 : 1);
