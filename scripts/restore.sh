#!/bin/sh
# Schoolchoice restore: database + storage from a scripts/backup.sh bundle.
#
# SAFETY MODEL (read before running against anything real):
#   * Default target is a SCRATCH database named <db>_restore_test and
#     a scratch storage directory. The live database/storage are never
#     touched unless you name them AND pass --i-understand-this-is-live.
#   * Naming the live database (RESTORE_DB equal to the backed-up db
#     name or to PGDATABASE/DB_DATABASE) without that flag is refused.
#   * Same for storage: RESTORE_STORAGE_PATH resolving to the live
#     STORAGE_PATH (default backend/storage/app) — or anywhere inside
#     it — is refused without the flag. Comparison is on
#     canonicalised paths (symlinks resolved; trailing slashes and
#     ./ ../ components normalised), so symlink/trailing-slash/
#     dot-dot spellings of the live path do not bypass the guard.
#   * Nothing is dropped. pg_restore --clean replaces objects present
#     in the dump; a scratch database is created if it does not exist.
#   * Manifest sha256 checksums are verified before anything is
#     restored. Tar entries with absolute or ../ paths are refused.
#
# Usage:
#   scripts/restore.sh <bundle-dir|bundle.tar.gz.age|bundle.tar.gz.gpg>
#   RESTORE_DB=school_platform_restore_test scripts/restore.sh <bundle>
#   # Deliberate live restore (maintenance window, app stopped):
#   RESTORE_DB=school_platform RESTORE_STORAGE_PATH=/var/www/html/storage/app \
#     scripts/restore.sh --i-understand-this-is-live <bundle>
#
# Environment:
#   DATABASE_URL or PG*/DB_*     connection to the TARGET server
#                                (same variables as backup.sh; the
#                                database name in them is the "live"
#                                name the guard compares against).
#   RESTORE_DB                   target database (default:
#                                <backed-up db>_restore_test)
#   RESTORE_STORAGE_PATH         target storage/app equivalent
#                                (default: ./restore-test-storage)
#   STORAGE_PATH                 live storage path for the guard
#                                (default: <repo>/backend/storage/app)
#   RESTORE_INCLUDE_STORAGE      "false" to restore the database only.
#   BACKUP_AGE_IDENTITY_FILE     age private key file (.age bundles).
#   BACKUP_GPG_PASSPHRASE_FILE   gpg passphrase file (.gpg bundles).
set -eu
umask 077

die() { echo "restore: $*" >&2; exit 1; }

live_flag=false
bundle=""
for arg in "$@"; do
    case "$arg" in
        --i-understand-this-is-live) live_flag=true ;;
        --*) die "unknown option: $arg" ;;
        *)
            [ -z "$bundle" ] || die "exactly one bundle argument is required"
            bundle="$arg"
            ;;
    esac
done
[ -n "$bundle" ] || die "usage: restore.sh [--i-understand-this-is-live] <bundle>"
[ -e "$bundle" ] || die "bundle '$bundle' does not exist"

command -v pg_restore >/dev/null 2>&1 || die "pg_restore not found (install postgresql-client)"
command -v psql >/dev/null 2>&1 || die "psql not found (install postgresql-client)"

script_dir=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)
live_storage="${STORAGE_PATH:-$script_dir/../backend/storage/app}"
restore_storage="${RESTORE_STORAGE_PATH:-./restore-test-storage}"
include_storage="${RESTORE_INCLUDE_STORAGE:-true}"

work_dir=$(mktemp -d "${TMPDIR:-/tmp}/schoolchoice-restore.XXXXXX")
cleanup() { rm -rf "$work_dir"; }
trap cleanup EXIT INT TERM

# --- unpack bundle ------------------------------------------------------------
case "$bundle" in
    *.age)
        command -v age >/dev/null 2>&1 || die "bundle is age-encrypted but 'age' is not installed"
        [ -n "${BACKUP_AGE_IDENTITY_FILE:-}" ] || die "set BACKUP_AGE_IDENTITY_FILE to the age private key file"
        [ -r "$BACKUP_AGE_IDENTITY_FILE" ] || die "BACKUP_AGE_IDENTITY_FILE is not readable"
        age -d -i "$BACKUP_AGE_IDENTITY_FILE" -o "$work_dir/bundle.tar.gz" "$bundle"
        tar -xzf "$work_dir/bundle.tar.gz" -C "$work_dir"
        bundle_dir="$work_dir"
        ;;
    *.gpg)
        command -v gpg >/dev/null 2>&1 || die "bundle is gpg-encrypted but 'gpg' is not installed"
        [ -n "${BACKUP_GPG_PASSPHRASE_FILE:-}" ] || die "set BACKUP_GPG_PASSPHRASE_FILE to the passphrase file"
        [ -r "$BACKUP_GPG_PASSPHRASE_FILE" ] || die "BACKUP_GPG_PASSPHRASE_FILE is not readable"
        gpg --batch --yes --pinentry-mode loopback \
            --passphrase-file "$BACKUP_GPG_PASSPHRASE_FILE" \
            --decrypt --output "$work_dir/bundle.tar.gz" "$bundle"
        tar -xzf "$work_dir/bundle.tar.gz" -C "$work_dir"
        bundle_dir="$work_dir"
        ;;
    *)
        [ -d "$bundle" ] || die "bundle must be a backup directory or a .tar.gz.age/.gpg file"
        bundle_dir="$bundle"
        ;;
esac

[ -f "$bundle_dir/database.dump" ] || die "bundle has no database.dump"
manifest="$bundle_dir/manifest.txt"
[ -f "$manifest" ] || die "bundle has no manifest.txt (not a scripts/backup.sh bundle?)"

manifest_value() {
    sed -n "s/^$1=//p" "$manifest" | head -n 1
}
source_db=$(manifest_value db_name)
[ -n "$source_db" ] || die "manifest has no db_name"

sha256() {
    if command -v sha256sum >/dev/null 2>&1; then
        sha256sum "$1" | awk '{print $1}'
    elif command -v shasum >/dev/null 2>&1; then
        shasum -a 256 "$1" | awk '{print $1}'
    else
        die "neither sha256sum nor shasum found"
    fi
}

for f in database.dump storage.tar.gz; do
    expected=$(sed -n "s/^sha256:$f=//p" "$manifest" | head -n 1)
    if [ -n "$expected" ]; then
        [ -f "$bundle_dir/$f" ] || die "manifest lists $f but it is missing from the bundle"
        actual=$(sha256 "$bundle_dir/$f")
        [ "$actual" = "$expected" ] || die "checksum mismatch for $f (bundle is corrupt or tampered)"
        echo "restore: checksum ok: $f"
    fi
done

# --- target database + live guard ----------------------------------------------
# Connection to the target SERVER. The database named here (if any) is
# treated as "live" for the guard, as is the backed-up db name.
live_db=""
if [ -n "${DATABASE_URL:-}" ]; then
    live_db=$(printf '%s' "$DATABASE_URL" | sed -E 's#^[a-zA-Z][a-zA-Z0-9+.-]*://[^/]*/##; s#[?].*$##')
    # URL with the database swapped for $1.
    url_for_db() {
        printf '%s' "$DATABASE_URL" | sed -E "s#^([a-zA-Z][a-zA-Z0-9+.-]*://[^/]*/)[^?]*#\\1$1#"
    }
    conn_for_db() { url_for_db "$1"; }
else
    PGHOST="${PGHOST:-${DB_HOST:-127.0.0.1}}"
    PGPORT="${PGPORT:-${DB_PORT:-5432}}"
    PGUSER="${PGUSER:-${DB_USERNAME:-postgres}}"
    PGPASSWORD="${PGPASSWORD:-${DB_PASSWORD:-}}"
    export PGHOST PGPORT PGUSER PGPASSWORD
    live_db="${PGDATABASE:-${DB_DATABASE:-}}"
    conn_for_db() { printf '%s' "$1"; }
fi

restore_db="${RESTORE_DB:-${source_db}_restore_test}"
case "$restore_db" in
    ''|*[!A-Za-z0-9_]*)
        die "RESTORE_DB '$restore_db' must contain only letters, digits and underscores" ;;
esac

if [ "$live_flag" != "true" ]; then
    if [ "$restore_db" = "$source_db" ] || { [ -n "$live_db" ] && [ "$restore_db" = "$live_db" ]; }; then
        die "refusing to restore into '$restore_db': that is the live database name. Default is ${source_db}_restore_test; a deliberate live restore needs --i-understand-this-is-live"
    fi
fi

# Storage guard: compare CANONICAL paths. A plain string compare is
# bypassed by a trailing slash (live/), dot components
# (live/../live), or a symlink pointing at the live tree — all of
# which extract straight into live storage. canonical_path resolves
# symlinks in existing components (including a dangling final
# symlink), then normalises . and .. lexically for the remainder.
#
# GNU realpath -m does exactly this where available (Debian backend
# image, most Linux hosts). The fallback is portable POSIX sh for
# hosts whose realpath lacks -m (older macOS/BSD, busybox).
canonical_path() {
    _cp_depth=${2:-0}
    [ "$_cp_depth" -le 40 ] || die "too many symlink levels resolving '$1'"
    case "$1" in
        /*) _cp_path=$1 ;;
        *) _cp_path="$(pwd)/$1" ;;
    esac

    if command -v realpath >/dev/null 2>&1; then
        _cp_real=$(realpath -m -- "$_cp_path" 2>/dev/null) && {
            printf '%s' "$_cp_real"
            return 0
        }
    fi

    # Longest existing prefix (a symlink counts as existing even if
    # its target does not: it still redirects the restore).
    _cp_suffix=""
    while [ ! -e "$_cp_path" ] && [ ! -L "$_cp_path" ]; do
        _cp_suffix="/${_cp_path##*/}$_cp_suffix"
        _cp_path=${_cp_path%/*}
        [ -n "$_cp_path" ] || _cp_path="/"
    done

    if [ -L "$_cp_path" ] && [ ! -d "$_cp_path" ]; then
        # Symlink to a file or dangling: follow it manually.
        _cp_target=$(readlink "$_cp_path") || die "cannot readlink '$_cp_path'"
        case "$_cp_target" in
            /*) ;;
            *) _cp_target="$(dirname -- "$_cp_path")/$_cp_target" ;;
        esac
        canonical_path "$_cp_target$_cp_suffix" $((_cp_depth + 1))
        return 0
    fi

    if [ -d "$_cp_path" ]; then
        _cp_base=$(CDPATH= cd -- "$_cp_path" 2>/dev/null && pwd -P) \
            || die "cannot resolve directory '$_cp_path'"
    else
        # Existing non-directory: resolve its parent, keep basename.
        _cp_parent=$(dirname -- "$_cp_path")
        _cp_base=$(CDPATH= cd -- "$_cp_parent" 2>/dev/null && pwd -P) \
            || die "cannot resolve directory '$_cp_parent'"
        _cp_base="$_cp_base/${_cp_path##*/}"
    fi

    # Lexically normalise base+suffix (collapse //, ., ..).
    _cp_rest="$_cp_base$_cp_suffix"
    _cp_out=""
    while [ -n "$_cp_rest" ]; do
        case "$_cp_rest" in
            */*) _cp_comp=${_cp_rest%%/*}; _cp_rest=${_cp_rest#*/} ;;
            *) _cp_comp=$_cp_rest; _cp_rest="" ;;
        esac
        case "$_cp_comp" in
            ''|.) ;;
            ..) _cp_out=${_cp_out%/*} ;;
            *) _cp_out="$_cp_out/$_cp_comp" ;;
        esac
    done
    printf '%s' "${_cp_out:-/}"
}

if [ "$include_storage" = "true" ] && [ "$live_flag" != "true" ]; then
    canon_live=$(canonical_path "$live_storage")
    canon_restore=$(canonical_path "$restore_storage")
    # Live path "/" would make every target "inside" it.
    [ "$canon_live" = "/" ] && canon_live=""
    case "$canon_restore" in
        "$canon_live"|"$canon_live"/*)
            die "refusing to restore storage into '$restore_storage' (resolves to '$canon_restore', inside the live path '$canon_live') without --i-understand-this-is-live"
            ;;
    esac
fi

# --- restore database ------------------------------------------------------------
echo "restore: target database '$restore_db' (source backup: '$source_db')"
exists=$(psql "$(conn_for_db postgres)" -tAc \
    "SELECT 1 FROM pg_database WHERE datname = '$restore_db'")
if [ "$exists" != "1" ]; then
    echo "restore: creating database '$restore_db'..."
    psql "$(conn_for_db postgres)" -v ON_ERROR_STOP=1 -c "CREATE DATABASE \"$restore_db\""
else
    echo "restore: database '$restore_db' already exists; pg_restore --clean will replace objects in the dump"
fi

# --single-transaction + --exit-on-error: a failed restore rolls
# back whole instead of leaving a half-restored database that
# looks usable.
pg_restore --clean --if-exists --no-owner --no-privileges \
    --single-transaction --exit-on-error \
    --dbname="$(conn_for_db "$restore_db")" \
    "$bundle_dir/database.dump"
echo "restore: database restored into '$restore_db'"

# --- restore storage ---------------------------------------------------------------
if [ "$include_storage" = "true" ]; then
    if [ -f "$bundle_dir/storage.tar.gz" ]; then
        # Refuse path-traversal entries before extracting anything.
        if tar -tzf "$bundle_dir/storage.tar.gz" | grep -Eq '(^/|(^|/)\.\.(/|$))'; then
            die "storage archive contains absolute or ../ paths; refusing to extract"
        fi
        mkdir -p "$restore_storage"
        tar -xzf "$bundle_dir/storage.tar.gz" -C "$restore_storage"
        echo "restore: storage restored into '$restore_storage'"
    else
        echo "restore: WARNING bundle has no storage.tar.gz; documents were not restored" >&2
    fi
else
    echo "restore: RESTORE_INCLUDE_STORAGE=false: storage not restored"
fi

trap - EXIT INT TERM
cleanup
echo "restore: done (database '$restore_db', storage '$restore_storage')"
if [ "$live_flag" != "true" ]; then
    echo "restore: this was a scratch restore; live data was not touched."
fi
