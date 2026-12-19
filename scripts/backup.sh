#!/bin/sh
# Schoolchoice backup: PostgreSQL dump + storage archive, one bundle.
#
# A database-only backup loses children's documents (storage/app/private
# is not in the database), so this always backs up BOTH unless
# BACKUP_INCLUDE_STORAGE=false is set explicitly (e.g. a DB-only host
# that cannot see the storage volume).
#
# Usage:
#   scripts/backup.sh
#   docker compose --profile backup run --rm backup   # compose service
#
# Environment:
#   DATABASE_URL              postgres://... (preferred), OR
#   PGHOST/PGPORT/PGUSER/PGPASSWORD/PGDATABASE, OR Laravel-style
#   DB_HOST/DB_PORT/DB_USERNAME/DB_PASSWORD/DB_DATABASE as fallback.
#   BACKUP_DIR                destination dir (default: ./backups)
#   STORAGE_PATH              storage/app equivalent; its private/ and
#                             public/ subdirs are archived (default:
#                             <repo>/backend/storage/app). If neither
#                             subdir exists, the whole dir is archived.
#   BACKUP_INCLUDE_STORAGE    "false" for a database-only backup.
#   BACKUP_RETENTION_DAYS     prune bundles older than N days
#                             (default 14; 0 = keep everything).
#   BACKUP_AGE_RECIPIENT      encrypt bundle with age to this recipient
#                             (age1... public key). Requires `age`.
#   BACKUP_GPG_PASSPHRASE_FILE
#                             encrypt bundle with gpg symmetric AES256,
#                             passphrase read from this file. Requires
#                             `gpg`. Mutually exclusive with age.
#   Encryption is REQUIRED by default: with neither recipient nor
#   passphrase file set the script refuses to run (a plaintext bundle
#   is the full database + children's documents). The only escape is
#   the explicit BACKUP_ALLOW_PLAINTEXT=true, for a destination that
#   is itself encrypted. Encryption requested but the tool missing
#   is likewise a hard failure, never a silent plaintext backup.
#
# Output (atomic-ish: built in a temp dir inside BACKUP_DIR, then
# renamed into place, so a crashed run never looks like a backup):
#   $BACKUP_DIR/schoolchoice-backup-YYYYmmdd-HHMMSS/
#       database.dump     pg_dump custom format (pg_restore)
#       storage.tar.gz    private/ + public/ (unless disabled)
#       manifest.txt      timestamp, db name, sha256 of each file
#   or, encrypted:
#   $BACKUP_DIR/schoolchoice-backup-YYYYmmdd-HHMMSS.tar.gz.age|.gpg
#   $BACKUP_DIR/schoolchoice-backup-YYYYmmdd-HHMMSS.manifest.txt
#
# Copy bundles OFF the host/object-storage afterwards; a backup on the
# same disk as the database is not a backup. Restore with
# scripts/restore.sh (defaults to a scratch database).
set -eu
umask 077

die() { echo "backup: $*" >&2; exit 1; }

command -v pg_dump >/dev/null 2>&1 || die "pg_dump not found (install postgresql-client)"

script_dir=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)
backup_dir="${BACKUP_DIR:-./backups}"
storage_path="${STORAGE_PATH:-$script_dir/../backend/storage/app}"
include_storage="${BACKUP_INCLUDE_STORAGE:-true}"
retention_days="${BACKUP_RETENTION_DAYS:-14}"

case "$retention_days" in
    ''|*[!0-9]*) die "BACKUP_RETENTION_DAYS must be a non-negative integer (got '$retention_days')" ;;
esac

# --- encryption preflight (fail loudly, before doing any work) -------------
encrypt=""
if [ -n "${BACKUP_AGE_RECIPIENT:-}" ] && [ -n "${BACKUP_GPG_PASSPHRASE_FILE:-}" ]; then
    die "set only one of BACKUP_AGE_RECIPIENT / BACKUP_GPG_PASSPHRASE_FILE"
fi
if [ -n "${BACKUP_AGE_RECIPIENT:-}" ]; then
    command -v age >/dev/null 2>&1 || die "BACKUP_AGE_RECIPIENT set but 'age' is not installed; refusing to write a plaintext backup"
    encrypt="age"
fi
if [ -n "${BACKUP_GPG_PASSPHRASE_FILE:-}" ]; then
    command -v gpg >/dev/null 2>&1 || die "BACKUP_GPG_PASSPHRASE_FILE set but 'gpg' is not installed; refusing to write a plaintext backup"
    [ -r "$BACKUP_GPG_PASSPHRASE_FILE" ] || die "BACKUP_GPG_PASSPHRASE_FILE '$BACKUP_GPG_PASSPHRASE_FILE' is not readable"
    encrypt="gpg"
fi
if [ -z "$encrypt" ] && [ "${BACKUP_ALLOW_PLAINTEXT:-false}" != "true" ]; then
    die "backup encryption is required: set BACKUP_AGE_RECIPIENT (age public key) or BACKUP_GPG_PASSPHRASE_FILE (file with a gpg passphrase). Only if the destination itself is encrypted, set BACKUP_ALLOW_PLAINTEXT=true to write a plaintext bundle."
fi
if [ -z "$encrypt" ]; then
    echo "backup: WARNING BACKUP_ALLOW_PLAINTEXT=true: writing an UNENCRYPTED bundle (full database + documents)" >&2
fi

# --- database connection ----------------------------------------------------
# Sets: dump_target (argument for pg_dump), db_name (for the manifest).
if [ -n "${DATABASE_URL:-}" ]; then
    dump_target="$DATABASE_URL"
    # db name = path segment, minus any query string.
    db_name=$(printf '%s' "$DATABASE_URL" | sed -E 's#^[a-zA-Z][a-zA-Z0-9+.-]*://[^/]*/##; s#[?].*$##')
elif [ -n "${PGDATABASE:-}" ] || [ -n "${DB_DATABASE:-}" ]; then
    # Map Laravel DB_* onto PG* only where PG* is unset.
    PGHOST="${PGHOST:-${DB_HOST:-127.0.0.1}}"
    PGPORT="${PGPORT:-${DB_PORT:-5432}}"
    PGUSER="${PGUSER:-${DB_USERNAME:-postgres}}"
    PGPASSWORD="${PGPASSWORD:-${DB_PASSWORD:-}}"
    PGDATABASE="${PGDATABASE:-$DB_DATABASE}"
    export PGHOST PGPORT PGUSER PGPASSWORD PGDATABASE
    dump_target="$PGDATABASE"
    db_name="$PGDATABASE"
else
    die "no database configured: set DATABASE_URL or PGDATABASE (or DB_DATABASE)"
fi
[ -n "$db_name" ] || die "could not determine database name"

sha256() {
    if command -v sha256sum >/dev/null 2>&1; then
        sha256sum "$1" | awk '{print $1}'
    elif command -v shasum >/dev/null 2>&1; then
        shasum -a 256 "$1" | awk '{print $1}'
    else
        die "neither sha256sum nor shasum found"
    fi
}

mkdir -p "$backup_dir"
backup_dir=$(CDPATH= cd -- "$backup_dir" && pwd)

# Refuse concurrent runs against the same destination. The lock
# carries the owner's pid: a lock whose pid is dead (crashed /
# killed run, container replaced) is stale and is reclaimed with a
# warning instead of blocking backups forever; a lock with a live
# pid, or no pid file but younger than 6 hours, still blocks.
lock_dir="$backup_dir/.backup.lock"
if ! mkdir "$lock_dir" 2>/dev/null; then
    lock_pid=$(cat "$lock_dir/pid" 2>/dev/null || true)
    case "$lock_pid" in
        ''|*[!0-9]*)
            # No usable pid (pre-pid lock or crash between mkdir and
            # pid write): reclaim only when clearly old.
            if [ -n "$(find "$lock_dir" -maxdepth 0 -mmin +360 2>/dev/null)" ]; then
                echo "backup: reclaiming stale lock $lock_dir (no pid, older than 6h)" >&2
                rm -rf "$lock_dir"
                mkdir "$lock_dir" || die "could not acquire backup lock $lock_dir"
            else
                die "another backup appears to be running (lock: $lock_dir); remove it only if no backup is running"
            fi
            ;;
        *)
            if kill -0 "$lock_pid" 2>/dev/null; then
                die "another backup is running (pid $lock_pid, lock: $lock_dir)"
            fi
            echo "backup: reclaiming stale lock $lock_dir (pid $lock_pid is not running)" >&2
            rm -rf "$lock_dir"
            mkdir "$lock_dir" || die "could not acquire backup lock $lock_dir"
            ;;
    esac
fi
printf '%s\n' "$$" > "$lock_dir/pid"

timestamp=$(date +%Y%m%d-%H%M%S)
bundle_name="schoolchoice-backup-$timestamp"
tmp_dir="$backup_dir/.tmp.$bundle_name.$$"
mkdir -p "$tmp_dir"
cleanup() {
    rm -rf "$tmp_dir"
    rm -rf "$lock_dir"
}
trap cleanup EXIT INT TERM

echo "backup: dumping database '$db_name'..."
# Custom format: compressed, restorable selectively with pg_restore.
pg_dump --format=custom --no-owner --no-privileges \
    --file="$tmp_dir/database.dump" "$dump_target"
[ -s "$tmp_dir/database.dump" ] || die "pg_dump produced an empty file"

if [ "$include_storage" = "true" ]; then
    [ -d "$storage_path" ] || die "STORAGE_PATH '$storage_path' is not a directory (set BACKUP_INCLUDE_STORAGE=false for a DB-only backup)"
    echo "backup: archiving storage from $storage_path..."
    if [ -d "$storage_path/private" ] || [ -d "$storage_path/public" ]; then
        # Archive only the document trees, with stable relative paths
        # (private/..., public/...) so restore can drop them into a
        # fresh storage/app. A missing subdir is simply absent (the
        # storage mount may be read-only, e.g. compose backup profile).
        set --
        [ -d "$storage_path/private" ] && set -- "$@" private
        [ -d "$storage_path/public" ] && set -- "$@" public
        tar -czf "$tmp_dir/storage.tar.gz" -C "$storage_path" "$@"
    else
        tar -czf "$tmp_dir/storage.tar.gz" -C "$storage_path" .
    fi
    [ -s "$tmp_dir/storage.tar.gz" ] || die "storage archive is empty"
else
    echo "backup: WARNING BACKUP_INCLUDE_STORAGE=false: documents are NOT in this backup" >&2
fi

{
    echo "schoolchoice-backup"
    echo "created_at=$(date -u +%Y-%m-%dT%H:%M:%SZ)"
    echo "db_name=$db_name"
    echo "include_storage=$include_storage"
    echo "encrypted=${encrypt:-none}"
    for f in database.dump storage.tar.gz; do
        if [ -f "$tmp_dir/$f" ]; then
            echo "sha256:$f=$(sha256 "$tmp_dir/$f")"
            echo "bytes:$f=$(wc -c < "$tmp_dir/$f" | tr -d ' ')"
        fi
    done
} > "$tmp_dir/manifest.txt"

# --- publish (rename into place) --------------------------------------------
if [ -n "$encrypt" ]; then
    set -- database.dump manifest.txt
    [ -f "$tmp_dir/storage.tar.gz" ] && set -- "$@" storage.tar.gz
    tar -czf "$tmp_dir/bundle.tar.gz" -C "$tmp_dir" "$@"
    case "$encrypt" in
        age)
            age -r "$BACKUP_AGE_RECIPIENT" \
                -o "$tmp_dir/bundle.tar.gz.age" "$tmp_dir/bundle.tar.gz"
            final="$backup_dir/$bundle_name.tar.gz.age"
            ;;
        gpg)
            gpg --batch --yes --pinentry-mode loopback \
                --passphrase-file "$BACKUP_GPG_PASSPHRASE_FILE" \
                --symmetric --cipher-algo AES256 \
                --output "$tmp_dir/bundle.tar.gz.gpg" "$tmp_dir/bundle.tar.gz"
            final="$backup_dir/$bundle_name.tar.gz.gpg"
            ;;
    esac
    # Sidecar manifest (checksums of the PLAINTEXT files stay inside the
    # encrypted bundle; the sidecar identifies the bundle + ciphertext).
    {
        cat "$tmp_dir/manifest.txt"
        echo "bundle_file=$(basename "$final")"
        echo "sha256:bundle=$(sha256 "$tmp_dir/bundle.tar.gz.$encrypt")"
    } > "$backup_dir/.$bundle_name.manifest.txt.tmp.$$"
    mv "$tmp_dir/bundle.tar.gz.$encrypt" "$final"
    mv "$backup_dir/.$bundle_name.manifest.txt.tmp.$$" \
       "$backup_dir/$bundle_name.manifest.txt"
else
    final="$backup_dir/$bundle_name"
    [ ! -e "$final" ] || die "$final already exists (two backups in the same second?)"
    mv "$tmp_dir" "$final"
    # tmp_dir was moved; recreate an empty one for the trap to remove.
    mkdir -p "$tmp_dir"
fi

echo "backup: wrote $final"

# --- retention ---------------------------------------------------------------
if [ "$retention_days" -gt 0 ]; then
    echo "backup: pruning bundles older than $retention_days day(s)..."
    find "$backup_dir" -maxdepth 1 \
        \( -name 'schoolchoice-backup-*' \) \
        -mtime "+$retention_days" \
        ! -name "$bundle_name*" \
        -exec rm -rf {} +
fi

trap - EXIT INT TERM
cleanup
echo "backup: done"
