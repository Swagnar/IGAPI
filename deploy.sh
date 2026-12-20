#!/usr/bin/env bash
# Deploy na hosting: wysyła bieżący kod (z working tree) do ~/IGAPI, instaluje zależności
# i wgrywa stronę web/ do document root swagnar.dev (WEB_DIR z serwerowego .env, domyślnie ~/swagnar.dev).
# Dane produkcyjne — .env, btc_data.txt, wygenerowane obrazki, web/data/ z porannego runu — zostają nietknięte.
#
# Ustawienia produkcji — stories.json (które slajdy, kolejność, dni), slides/*.json i plugins/*.json (w tym "enabled")
# — też zostają nietknięte. Deploy dokłada tylko slajdy i pluginy, których na serwerze jeszcze nie ma. Istniejący plik
# ustawień nadpisuje wyłącznie wtedy, gdy wskażesz go przez --settings: najpierw pokazuje różnice i pyta.
#
#   ./deploy.sh                                   # deploy kodu, ustawienia produkcji bez zmian
#   ./deploy.sh --settings plugins/planes.json    # + nadpisz ten jeden plik ustawień (pokaże diff i zapyta)
#   ./deploy.sh --diff                            # tylko pokaż, czym ustawienia produkcji różnią się od lokalnych
#   ./deploy.sh --pull                            # tylko ściągnij ustawienia z produkcji do lokalnej kopii
#   ./deploy.sh --run                             # deploy + próbne uruchomienie w trybie debug (bez publikacji)
#   ./deploy.sh --yes                             # nie pytaj przy --settings (np. w skrypcie)
#
# --settings można podać kilka razy. Pliki usunięte lokalnie ze slides/ i plugins/ zostają na serwerze.
# Harmonogram (CRON 06:00) jest ustawiony w cPanelu i wskazuje na $REMOTE_DIR/run.php.
set -euo pipefail

SSH_HOST="${SSH_HOST:-vh13519@v102.vh.net.pl}"
SSH_KEY="${SSH_KEY:-$HOME/.ssh/id_ed25519}"
REMOTE_DIR="${REMOTE_DIR:-IGAPI}"                       # względem katalogu domowego
PUBLIC_DIR="${PUBLIC_DIR:-swagnar.dev/ig-stories}"      # obrazki story w document root swagnar.dev
WEB_DIR="${WEB_DIR:-swagnar.dev}"                       # document root swagnar.dev — gdy .env na serwerze nie ma WEB_DIR
PHP_BIN="${PHP_BIN:-/usr/local/bin/php}"

usage() { sed -n '2,18p' "$0" | sed 's/^# \{0,1\}//'; }

RUN=false PULL=false DIFF=false YES=false
SETTINGS=()
while [[ $# -gt 0 ]]; do
    case "$1" in
        --run)        RUN=true ;;
        --pull)       PULL=true ;;
        --diff)       DIFF=true ;;
        --yes|-y)     YES=true ;;
        --settings)   shift; SETTINGS+=("${1:?--settings wymaga ścieżki, np. --settings plugins/planes.json}") ;;
        --settings=*) SETTINGS+=("${1#*=}") ;;
        -h|--help)    usage; exit 0 ;;
        *) echo "Nieznana opcja: $1 (./deploy.sh --help)" >&2; exit 2 ;;
    esac
    shift
done

cd "$(dirname "$0")"

# Kod — podmieniany w całości przy każdym deployu
CODE_FILES=(run.php collect-planes.php bootstrap.php token.php composer.json composer.lock Inter-Regular.ttf Inter-Bold.ttf .env.example src geo data sources)
CODE_DIRS="src geo data sources"
# Ustawienia — na serwerze wygrywa wersja produkcyjna
SETTINGS_PATHS=(stories.json slides plugins)

ssh_remote() { ssh -o BatchMode=yes -i "$SSH_KEY" "$SSH_HOST" "$@"; }
same() { diff -q --strip-trailing-cr "$1" "$2" >/dev/null 2>&1; }   # CRLF z Windowsa nie jest różnicą

for f in ${SETTINGS[@]+"${SETTINGS[@]}"}; do
    if [[ ! "$f" =~ ^(stories\.json|slides/[A-Za-z0-9_-]+\.json|plugins/[A-Za-z0-9_-]+\.json)$ ]]; then
        echo "BŁĄD: --settings $f — dozwolone: stories.json, slides/<nazwa>.json, plugins/<nazwa>.json" >&2; exit 2
    fi
    [[ -f "$f" ]] || { echo "BŁĄD: --settings $f — nie ma takiego pliku lokalnie" >&2; exit 2; }
done

# Kopia ustawień z produkcji do katalogu tymczasowego (pusta przy pierwszym deployu)
PROD=$(mktemp -d)
trap 'rm -rf "$PROD"' EXIT
echo "==> Pobieram ustawienia z produkcji ($SSH_HOST:~/$REMOTE_DIR)"
ssh_remote "
    cd ~/$REMOTE_DIR 2>/dev/null || exit 0
    set --
    for p in ${SETTINGS_PATHS[*]}; do [ -e \"\$p\" ] && set -- \"\$@\" \"\$p\"; done
    [ \$# -eq 0 ] || tar -czf - \"\$@\"
" > "$PROD/settings.tgz"
[[ -s "$PROD/settings.tgz" ]] && tar -xzf "$PROD/settings.tgz" -C "$PROD"
rm -f "$PROD/settings.tgz"

if $DIFF; then
    {
        diff -uN --strip-trailing-cr "$PROD/stories.json" stories.json || true
        for d in slides plugins; do
            diff -ruN --strip-trailing-cr "$PROD/$d" "$d" || true
        done
    } | sed "s|$PROD/|produkcja/|g"
    echo "==> Powyżej: '-' = produkcja, '+' = lokalnie. Nic nie zostało wysłane."
    exit 0
fi

if $PULL; then
    mkdir -p .igapi
    BACKUP=".igapi/settings-before-pull-$(date +%Y%m%d-%H%M%S).tgz"
    tar -czf "$BACKUP" "${SETTINGS_PATHS[@]}"
    [[ -f "$PROD/stories.json" ]] && cp "$PROD/stories.json" stories.json
    for d in slides plugins; do
        [[ -d "$PROD/$d" ]] && mkdir -p "$d" && cp -R "$PROD/$d/." "$d/"
    done
    echo "==> Ustawienia z produkcji zapisane lokalnie. Poprzednia lokalna wersja: $BACKUP"
    echo "    Slajdy i pluginy, których nie ma na produkcji, zostały lokalnie bez zmian."
    git status --short -- "${SETTINGS_PATHS[@]}" 2>/dev/null || true
    exit 0
fi

# Które pliki ustawień wysyłamy: nowe (brak na serwerze) + wskazane przez --settings
UPLOAD=() KEPT=()
for f in stories.json slides/*.json plugins/*.json; do
    [[ -f "$f" ]] || continue
    if [[ ! -e "$PROD/$f" ]]; then
        UPLOAD+=("$f"); echo "    + $f (nowy — nie ma go na produkcji)"
    elif ! same "$PROD/$f" "$f" && [[ ! " ${SETTINGS[*]-} " == *" $f "* ]]; then
        KEPT+=("$f")
    fi
done
if [[ ${#KEPT[@]} -gt 0 ]]; then
    echo "==> Zostawiam wersję z produkcji (lokalnie jest inaczej, nie podano --settings):"
    printf '    = %s\n' "${KEPT[@]}"
fi

for f in ${SETTINGS[@]+"${SETTINGS[@]}"}; do
    if [[ ! -e "$PROD/$f" ]]; then
        [[ " ${UPLOAD[*]-} " == *" $f "* ]] || UPLOAD+=("$f")
        continue
    fi
    if same "$PROD/$f" "$f"; then
        echo "==> $f: produkcja ma już tę samą wersję — pomijam"
        continue
    fi
    echo "==> $f: zmiany względem produkcji ('-' = produkcja, '+' = wysyłane)"
    diff -u --strip-trailing-cr --label "produkcja/$f" --label "lokalnie/$f" "$PROD/$f" "$f" || true
    if ! $YES; then
        read -r -p "Nadpisać $f na produkcji? [t/N] " ans < /dev/tty
        [[ "$ans" =~ ^[tTyY]$ ]] || { echo "Przerwano — nic nie zostało wysłane." >&2; exit 1; }
    fi
    UPLOAD+=("$f")
done

echo "==> Wysyłam kod do $SSH_HOST:~/$REMOTE_DIR"
# Najpierw całe archiwum rozpakowuje się do .deploy-new/ — zerwane połączenie nie zostawi serwera z połową kodu.
# Katalogi kodu podmieniamy w całości (usunięte lokalnie pliki nie zostają na serwerze), pliki ustawień pojedynczo.
# Poprzednia wersja wszystkiego, co podmieniono, zostaje w .deploy-prev/ (ręczny powrót: przenieść z powrotem).
read -r -d '' SWAP <<'EOS' || true
rm -rf .deploy-new .deploy-prev
mkdir .deploy-new .deploy-prev
tar -xzf - -C .deploy-new
for d in $CODE_DIRS; do
    if [ -e "$d" ]; then mv "$d" .deploy-prev/; fi
    mv ".deploy-new/$d" .
done
for d in slides plugins; do
    mkdir -p "$d"
    [ -d ".deploy-new/$d" ] || continue
    for f in ".deploy-new/$d"/*; do
        [ -e "$f" ] || continue
        n=$(basename "$f")
        if [ -e "$d/$n" ]; then mkdir -p ".deploy-prev/$d"; cp -p "$d/$n" ".deploy-prev/$d/"; fi
        mv -f "$f" "$d/"
    done
    rmdir ".deploy-new/$d"
done
for f in $(ls -A .deploy-new); do
    if [ -e "$f" ]; then cp -p "$f" .deploy-prev/; fi
    mv -f ".deploy-new/$f" .
done
rmdir .deploy-new
EOS
tar -czf - "${CODE_FILES[@]}" ${UPLOAD[@]+"${UPLOAD[@]}"} | ssh_remote "
    set -e
    mkdir -p ~/$REMOTE_DIR
    cd ~/$REMOTE_DIR
    CODE_DIRS='$CODE_DIRS'
    $SWAP
"

echo "==> Instaluję zależności i przygotowuję katalogi"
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

echo "==> Wysyłam stronę WWW do $SSH_HOST:$WEB_PATH"
# Bez web/data/ — to eksport porannego runu na serwerze. Pliki nadpisujemy, nic nie kasujemy (w document root jest też ig-stories/)
tar -czf - -C web --exclude=./data . | ssh_remote "
    set -e
    mkdir -p $WEB_PATH
    cd $WEB_PATH
    tar -xzf -
"

if $RUN; then
    echo "==> Próbne uruchomienie (DEBUG=true, bez publikacji)"
    # Eksport strony idzie do prawdziwego document root, żeby wynik próbnego runu był widoczny na swagnar.dev
    ssh_remote "cd ~/$REMOTE_DIR && DEBUG=true IGAPI_WEB_DIR=$WEB_PATH $PHP_BIN run.php"
fi

# Ślad dla paska statusu edytora: kiedy i z którego commita poszedł deploy (i czy z niezacommitowanymi zmianami)
mkdir -p .igapi
printf '{"at":%s,"commit":"%s","dirty":%s,"run":%s}\n' \
    "$(date +%s)" "$(git rev-parse --short HEAD 2>/dev/null || true)" \
    "$(git status --porcelain 2>/dev/null | wc -l | tr -d ' ')" \
    "$RUN" > .igapi/last-deploy.json

echo "==> Gotowe"
