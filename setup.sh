#!/usr/bin/env bash
# Native install/bootstrap. Run as the checkout owner, not with sudo.
set -euo pipefail
cd -- "$(dirname -- "${BASH_SOURCE[0]}")"
umask 077

skip_system=false
no_start=false
plan=false
port=8080
manager=
while (($#)); do
    case "$1" in
        --skip-system) skip_system=true ;;
        --no-start) no_start=true ;;
        --plan) plan=true ;;
        --package-manager=*) manager=${1#*=} ;;
        --port=*) port=${1#*=} ;;
        --help|-h)
            echo 'Usage: bash setup.sh [--port=8080] [--no-start] [--skip-system] [--plan]'
            echo 'Installs native dependencies, prepares a new checkout and starts in the background.'
            echo 'Existing configuration, keys, databases and running instances are preserved.'
            echo '--skip-system validates preinstalled dependencies without package-manager changes.'
            echo '--plan prints dependency packages without making changes.'
            exit 0 ;;
        *) echo "Unknown setup option: $1" >&2; exit 2 ;;
    esac
    shift
done
[[ "$port" =~ ^[0-9]{4,5}$ ]] && ((10#$port >= 1024 && 10#$port <= 65535)) || {
    echo 'Use --port=1024 through --port=65535.' >&2; exit 2;
}
port=$((10#$port))
[[ $(uname -s) == Linux ]] || { echo 'Native execution requires Linux; use Docker on other platforms.' >&2; exit 1; }
if [[ -n "$manager" && "$plan" != true ]]; then
    echo '--package-manager is available only with --plan.' >&2; exit 2
fi
if [[ -z "$manager" ]]; then
    if command -v apt-get >/dev/null; then manager=apt
    elif command -v pacman >/dev/null; then manager=pacman
    elif [[ "$skip_system" == true ]]; then manager=preinstalled
    else echo 'Automatic installation supports Debian/Ubuntu and Arch Linux. Install dependencies and use --skip-system elsewhere.' >&2; exit 1
    fi
fi

apt_packages=(ca-certificates curl unzip openssl python3 perl socat bubblewrap util-linux coreutils composer
    libauthen-ntlm-perl libcgi-pm-perl libcrypt-openssl-rsa-perl libdata-uniqid-perl libdigest-hmac-perl
    libencode-imaputf7-perl libfile-copy-recursive-perl libfile-tail-perl libhtml-parser-perl
    libio-socket-inet6-perl libio-socket-ssl-perl libio-tee-perl libjson-webtoken-perl libwww-perl
    libmail-imapclient-perl libmodule-scandeps-perl libproc-processtable-perl libreadonly-perl
    libregexp-common-perl libsys-meminfo-perl libterm-readkey-perl libunicode-string-perl liburi-perl)
arch_packages=(ca-certificates curl unzip openssl python perl socat bubblewrap util-linux coreutils composer php php-sqlite
    perl-ntlm perl-cgi perl-crypt-openssl-rsa perl-data-uniqid perl-digest-hmac perl-encode-imaputf7
    perl-file-copy-recursive perl-file-tail perl-html-parser perl-io-socket-inet6 perl-io-socket-ssl
    perl-io-tee perl-json-webtoken perl-libwww perl-mail-imapclient perl-module-scandeps
    perl-proc-processtable perl-readonly perl-regexp-common perl-sys-meminfo perl-term-readkey
    perl-unicode-string perl-uri)
case "$manager" in apt|pacman|preinstalled) ;; *) echo 'Unknown package manager.' >&2; exit 2 ;; esac
if [[ "$plan" == true ]]; then
    if [[ "$manager" == apt ]]; then
        printf 'apt-get install: %s\n' "${apt_packages[*]} php8.4-cli (or php8.5-cli), matching curl/mbstring/xml/sqlite3 extensions"
    elif [[ "$manager" == pacman ]]; then
        printf 'pacman -S --needed: %s\n' "${arch_packages[*]}"
        echo 'If required, enable missing PHP extensions in a new conf.d file; existing INI files are never replaced.'
    fi
    echo 'Then: verify pinned imapsync, composer install, prepare missing configuration/database, start Laravel.'
    exit 0
fi
[[ $(id -u) != 0 ]] || { echo 'Run as a non-root checkout owner with sudo access, not sudo bash setup.sh.' >&2; exit 1; }

# Never change dependencies underneath a live instance.
if [[ -f vendor/autoload.php ]] && command -v php >/dev/null && php artisan migrator:dev status >/dev/null 2>&1; then
    echo 'The app is already running. Configuration, data and dependencies were left unchanged.'
    echo 'Stop it with php artisan migrator:dev stop before running setup for an upgrade.'
    exit 0
fi
mkdir -p storage/framework
exec 9>storage/framework/setup.lock
flock -n 9 || { echo 'Another setup is already running.' >&2; exit 1; }
if [[ -f bootstrap/cache/config.php ]]; then
    echo 'Cached Laravel configuration exists. Clear it deliberately while stopped, then rerun setup; setup will not replace it.' >&2
    exit 1
fi

if [[ "$skip_system" != true ]]; then
    command -v sudo >/dev/null || { echo 'Install sudo or ask an administrator to install the dependencies, then use --skip-system.' >&2; exit 1; }
    if [[ "$manager" == apt ]]; then
        sudo apt-get update
        php_version=
        if command -v php >/dev/null && php -r 'exit(version_compare(PHP_VERSION,"8.4.0",">=") ? 0 : 1);'; then
            php_version=$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')
        fi
        candidates=("${php_version:-8.5}" 8.5 8.4)
        php_version=
        for candidate in "${candidates[@]}"; do
            if apt-cache policy "php$candidate-cli" | sed -n '/Candidate:/p' | grep -qv '\(none\)'; then
                php_version=$candidate; break
            fi
        done
        [[ -n "$php_version" ]] || { echo 'Your configured repositories need PHP 8.4+. Use Debian 13+, Ubuntu 26.04+, a suitable PHP repository, or Docker.' >&2; exit 1; }
        sudo env DEBIAN_FRONTEND=noninteractive UCF_FORCE_CONFFOLD=1 apt-get install -y --no-install-recommends -o Dpkg::Options::=--force-confold "${apt_packages[@]}" \
            "php$php_version-cli" "php$php_version-curl" "php$php_version-mbstring" "php$php_version-xml" "php$php_version-sqlite3"
    elif [[ "$manager" == pacman ]]; then
        # Do not silently perform a full system upgrade or a partial database sync.
        sudo pacman -S --needed --noconfirm "${arch_packages[@]}"
    fi
fi

for executable in php composer python3 perl socat bwrap openssl sha256sum setsid flock timeout; do
    command -v "$executable" >/dev/null || { echo "Missing dependency: $executable" >&2; exit 1; }
done
php -r 'if (version_compare(PHP_VERSION,"8.4.0","<")) {fwrite(STDERR,"PHP 8.4+ is required.\n"); exit(1);}'
extensions=(ctype curl dom fileinfo filter hash iconv json libxml mbstring openssl pcntl pcre pdo pdo_sqlite phar posix session sodium sqlite3 tokenizer xml xmlreader xmlwriter)
missing=()
for extension in "${extensions[@]}"; do
    if ! php -r 'exit(extension_loaded($argv[1]) ? 0 : 1);' "$extension"; then missing+=("$extension"); fi
done
if ((${#missing[@]})) && [[ "$manager" == pacman && "$skip_system" != true ]]; then
    # Arch ships several modules disabled. Add one new file instead of editing php.ini.
    temporary=$(mktemp)
    trap 'rm -f -- "${temporary:-}"' EXIT
    for extension in "${missing[@]}"; do
        php -d "extension=$extension" -r 'exit(extension_loaded($argv[1]) ? 0 : 1);' "$extension" || {
            echo "PHP extension $extension cannot be loaded; check installed PHP packages." >&2; exit 1;
        }
        printf 'extension=%s\n' "$extension" >>"$temporary"
    done
    sudo python3 - "$temporary" <<'PY'
import pathlib, sys
target = pathlib.Path('/etc/php/conf.d/99-arcane-mail-migrator.ini')
with target.open('x') as output:
    output.write('; Additional native app dependencies; existing PHP configuration is preserved.\n')
    output.write(pathlib.Path(sys.argv[1]).read_text())
target.chmod(0o644)
PY
    rm -f -- "$temporary"
fi
php -r 'foreach(array_slice($argv,1) as $extension) {if(!extension_loaded($extension)) {fwrite(STDERR,"Missing PHP extension: ".$extension."\n"); exit(1);}}' "${extensions[@]}"

expected=d81180a612f69678d0fed5286ac4459559380df5fa5b5a8976e262a9066cb69d
printf '%s  %s\n' "$expected" third_party/imapsync/imapsync | sha256sum --check --status || {
    echo 'Bundled imapsync checksum mismatch; refusing to execute it.' >&2; exit 1;
}
[[ "$(perl third_party/imapsync/imapsync --version)" == 2.326 ]] || { echo 'imapsync or its Perl modules failed validation.' >&2; exit 1; }
isolated_version=$(bwrap --unshare-all --die-with-parent --ro-bind /usr /usr --symlink usr/bin /bin \
    --symlink usr/lib /lib --symlink usr/lib64 /lib64 --proc /proc --dev /dev \
    --ro-bind "$PWD/third_party/imapsync" /opt/arcane-tools --clearenv --setenv PATH /usr/bin:/bin \
    /usr/bin/perl /opt/arcane-tools/imapsync --version) || {
    echo 'The isolated transfer dependency check failed. Native mode needs unprivileged namespaces and system Perl modules. Isolation was not disabled; use Docker if this host cannot support them.' >&2
    exit 1
}
[[ "$isolated_version" == 2.326 ]] || { echo 'Unexpected isolated imapsync version.' >&2; exit 1; }
composer install --no-interaction --prefer-dist
php ops/setup.php "$port"
if [[ "$no_start" == true ]]; then
    echo 'Setup complete. Start with composer dev.'
else
    php artisan migrator:dev --background --port="$port"
    echo "Setup complete. Health check for a fresh local install: http://localhost:$port/up"
    echo 'Operator access and provider credentials: see README.md.'
fi
