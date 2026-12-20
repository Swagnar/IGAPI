#!/usr/bin/env bash
# Deploy na hosting jednym poleceniem — albo przyciskiem „Wdróż” w edytorze (composer admin).
#
#   ./deploy.sh          # pokaż, co pójdzie na produkcję i co przyjdzie z produkcji, zapytaj raz i wdróż
#   ./deploy.sh --pull   # tylko pobierz ustawienia z produkcji (zmiany z panelu admina) do lokalnej kopii
#   ./deploy.sh --run    # deploy + próbne uruchomienie w trybie debug (bez publikacji)
#
# Kod (src/, geo/, data/, sources/, pliki w katalogu głównym) i stronę web/ wysyła zawsze w aktualnej wersji.
# Ustawienia — stories.json, slides/*.json, plugins/*.json — łączy pole po polu (bin/settings-sync.php):
# co zmieniłeś lokalnie od ostatniej synchronizacji, idzie na produkcję; co zmieniono w panelu na produkcji
# (np. "enabled" pluginu, plan slajdów), zostaje tam i trafia do Twojej lokalnej kopii. Gdy to samo pole zmieniono
# w obu miejscach, pyta, którą wersję wziąć. Stan z ostatniej synchronizacji: .igapi/settings-base/,
# a lokalne ustawienia sprzed każdej zmiany: .igapi/settings-backup-*.tgz.
#
# Dane produkcyjne — .env, btc_data.txt, wygenerowane obrazki, web/data/ z porannego runu — zostają nietknięte.
# Harmonogram (CRON 06:00) jest ustawiony w cPanelu i wskazuje na $REMOTE_DIR/run.php.
#
# Opcje dla edytora: --plan (tylko podsumowanie), --json, --yes (bez pytania), --choices PLIK (rozstrzygnięte konflikty).
set -euo pipefail

SSH_HOST="${SSH_HOST:-vh13519@v102.vh.net.pl}"
SSH_KEY="${SSH_KEY:-$HOME/.ssh/id_ed25519}"
REMOTE_DIR="${REMOTE_DIR:-IGAPI}"                       # względem katalogu domowego
PUBLIC_DIR="${PUBLIC_DIR:-swagnar.dev/ig-stories}"      # obrazki story w document root swagnar.dev
WEB_DIR="${WEB_DIR:-swagnar.dev}"                       # document root swagnar.dev — gdy .env na serwerze nie ma WEB_DIR
PHP_BIN="${PHP_BIN:-/usr/local/bin/php}"                # PHP na serwerze
LOCAL_PHP="${LOCAL_PHP:-php}"                           # PHP lokalnie

RUN=false PULL=false PLAN=false JSON=false YES=false CHOICES=""
while [[ $# -gt 0 ]]; do
    case "$1" in
        --run)     RUN=true ;;
        --pull)    PULL=true ;;
        --plan)    PLAN=true ;;
        --json)    JSON=true ;;
        --yes|-y)  YES=true ;;
        --choices) shift; CHOICES="${1:?--choices wymaga pliku}" ;;
        -h|--help) sed -n '2,19p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
        *) echo "Nieznana opcja: $1 (./deploy.sh --help)" >&2; exit 2 ;;
    esac
    shift
done

cd "$(dirname "$0")"

log() { echo "$@" >&2; }
ssh_remote() { ssh -o BatchMode=yes -i "$SSH_KEY" "$SSH_HOST" "$@"; }
# Pytanie w terminalu; bez terminala (edytor) trzeba podać --yes
ask() {
    if $YES; then return 0; fi
    if [[ ! -r /dev/tty ]]; then log "Brak terminala — uruchom z --yes"; exit 1; fi
    local ans
    read -r -p "$1 [T/n] " ans < /dev/tty
    [[ -z "$ans" || "$ans" =~ ^[tTyY]$ ]]
}

SETTINGS=(stories.json slides plugins)
BASE_DIR=.igapi/settings-base
TMP=$(mktemp -d)
trap 'rm -rf "$TMP"' EXIT
mkdir -p "$TMP/prod" "$TMP/base" .igapi

# ------------------------------------------------------------------ 1. Ustawienia z produkcji
log "==> Pobieram ustawienia z produkcji ($SSH_HOST:~/$REMOTE_DIR)"
ssh_remote "
    cd ~/$REMOTE_DIR 2>/dev/null || exit 0
    set --
    for p in ${SETTINGS[*]}; do [ -e \"\$p\" ] && set -- \"\$@\" \"\$p\"; done
    [ \$# -eq 0 ] || tar -czf - \"\$@\"
" > "$TMP/prod.tgz"
[[ -s "$TMP/prod.tgz" ]] && tar -xzf "$TMP/prod.tgz" -C "$TMP/prod"

# ------------------------------------------------------------------ 2. Baza: ustawienia z ostatniej synchronizacji
# Kolejno: zapis z ostatniego deployu/pobrania → commit z ostatniego deployu (.igapi/last-deploy.json) → brak.
BASE_ARG=(--base "$TMP/base")
if [[ -z "$(ls -A "$TMP/prod")" ]]; then
    log "    Na serwerze nie ma jeszcze ustawień — wyślę lokalne."
elif [[ -d "$BASE_DIR" ]]; then
    cp -R "$BASE_DIR/." "$TMP/base/"
else
    COMMIT=$(sed -n 's/.*"commit":"\([0-9a-f]*\)".*/\1/p' .igapi/last-deploy.json 2>/dev/null || true)
    if [[ -n "$COMMIT" ]] && git archive "$COMMIT" -- "${SETTINGS[@]}" 2>/dev/null | tar -xf - -C "$TMP/base" 2>/dev/null; then
        log "    Pierwsza synchronizacja: punkt odniesienia to commit $COMMIT z ostatniego deployu."
    else
        BASE_ARG=()
        log "    Pierwsza synchronizacja bez punktu odniesienia — o każdą różnicę zapytam."
    fi
fi

# ------------------------------------------------------------------ 3. Połączenie i podsumowanie
SYNC=("$LOCAL_PHP" bin/settings-sync.php --local . --prod "$TMP/prod" --out "$TMP/merged" ${BASE_ARG[@]+"${BASE_ARG[@]}"})
$PULL && SYNC+=(--pull)
$JSON && SYNC+=(--json)
[[ -n "$CHOICES" ]] && SYNC+=(--choices "$CHOICES")
if ! $YES && ! $JSON && [[ -r /dev/tty ]]; then
    "${SYNC[@]}" --ask < /dev/tty
else
    "${SYNC[@]}"
fi

$PLAN && exit 0

if $PULL; then ask "Pobrać?" || { log "Przerwano — nic nie zmieniono."; exit 1; }
else ask "Wdrożyć?" || { log "Przerwano — nic nie zostało wysłane."; exit 1; }
fi

# ------------------------------------------------------------------ 4. Połączone ustawienia do lokalnej kopii
BACKUP=".igapi/settings-backup-$(date +%Y%m%d-%H%M%S).tgz"
tar -czf "$BACKUP" $(ls -d "${SETTINGS[@]}" 2>/dev/null)
ls -t .igapi/settings-backup-*.tgz | tail -n +21 | xargs rm -f   # 20 ostatnich wystarczy

if [[ -f "$TMP/merged/stories.json" ]]; then cp "$TMP/merged/stories.json" stories.json; else rm -f stories.json; fi
for d in slides plugins; do
    mkdir -p "$d"
    for f in "$d"/*.json; do
        [[ -e "$f" && ! -e "$TMP/merged/$f" ]] && rm -f "$f"
    done
    [[ -d "$TMP/merged/$d" ]] && cp "$TMP/merged/$d"/*.json "$d/"
done
log "==> Lokalna kopia ma teraz ustawienia z produkcji (poprzednie: $BACKUP)"

save_base() { rm -rf "$BASE_DIR"; mkdir -p "$BASE_DIR"; cp -R "$1/." "$BASE_DIR/"; }

if $PULL; then
    save_base "$TMP/prod"
    log "==> Gotowe"
    exit 0
fi

# ------------------------------------------------------------------ 5. Deploy
# Tylko to, czego skrypt potrzebuje w runtime
FILES=(run.php collect-planes.php bootstrap.php stories.json token.php composer.json composer.lock Inter-Regular.ttf Inter-Bold.ttf .env.example src geo slides data sources plugins)

log "==> Wysyłam kod i ustawienia do $SSH_HOST:~/$REMOTE_DIR"
# Najpierw całe archiwum rozpakowuje się do .deploy-new/ — zerwane połączenie nie zostawi serwera z połową kodu.
# Dopiero potem podmiana przez mv (chwila): katalogi w całości, żeby usunięte lokalnie pliki nie zostawały na serwerze.
# Poprzednia wersja zostaje w .deploy-prev/ (ręczny powrót: przenieść jej zawartość z powrotem).
DIRS="src geo slides data sources plugins"
tar -czf - "${FILES[@]}" | ssh_remote "
    set -e
    mkdir -p ~/$REMOTE_DIR
    cd ~/$REMOTE_DIR
    rm -rf .deploy-new
    mkdir .deploy-new
    tar -xzf - -C .deploy-new
    rm -rf .deploy-prev
    mkdir .deploy-prev
    for d in $DIRS; do
        if [ -e \"\$d\" ]; then mv \"\$d\" .deploy-prev/; fi
        mv \".deploy-new/\$d\" .
    done
    for f in \$(ls -A .deploy-new); do
        if [ -e \"\$f\" ]; then cp -p \"\$f\" .deploy-prev/; fi
        mv -f \".deploy-new/\$f\" .
    done
    rmdir .deploy-new
"
save_base "$TMP/merged"

log "==> Instaluję zależności i przygotowuję katalogi"
ssh_remote "
    set -e
    cd ~/$REMOTE_DIR
    composer install --no-dev --optimize-autoloader --no-interaction --quiet
    mkdir -p debug/images ig-stories ~/$PUBLIC_DIR

    if [ ! -f .env ]; then
        echo 'BŁĄD: brak ~/$REMOTE_DIR/.env — skopiuj .env.example i uzupełnij (DEBUG=false na produkcji).' >&2
        exit 1
    fi
    if ! grep -qE '^DEBUG=(false|0)' .env; then
        echo 'UWAGA: .env nie ma DEBUG=false — CRON będzie działał w trybie debug (bez publikacji).' >&2
    fi
    touch btc_data.txt
"

# Ta sama ścieżka, której używa run.php: WEB_DIR z .env na serwerze, a bez niego ~/swagnar.dev (= ROOT_DIR/../swagnar.dev)
WEB_PATH=$(ssh_remote "grep -E '^WEB_DIR=' ~/$REMOTE_DIR/.env | tail -n1 | cut -d= -f2- | tr -d \"'\\\"\r \"" || true)
WEB_PATH="${WEB_PATH:-~/$WEB_DIR}"

log "==> Wysyłam stronę WWW do $SSH_HOST:$WEB_PATH"
# Bez web/data/ — to eksport porannego runu na serwerze. Pliki nadpisujemy, nic nie kasujemy (w document root jest też ig-stories/)
tar -czf - -C web --exclude=./data . | ssh_remote "
    set -e
    mkdir -p $WEB_PATH
    cd $WEB_PATH
    tar -xzf -
"

if $RUN; then
    log "==> Próbne uruchomienie (DEBUG=true, bez publikacji)"
    # Eksport strony idzie do prawdziwego document root, żeby wynik próbnego runu był widoczny na swagnar.dev
    ssh_remote "cd ~/$REMOTE_DIR && DEBUG=true IGAPI_WEB_DIR=$WEB_PATH $PHP_BIN run.php" >&2
fi

# Ślad dla paska statusu edytora: kiedy i z którego commita poszedł deploy (i czy z niezacommitowanymi zmianami)
printf '{"at":%s,"commit":"%s","dirty":%s,"run":%s}\n' \
    "$(date +%s)" "$(git rev-parse --short HEAD 2>/dev/null || true)" \
    "$(git status --porcelain 2>/dev/null | wc -l | tr -d ' ')" \
    "$RUN" > .igapi/last-deploy.json

log "==> Gotowe"
