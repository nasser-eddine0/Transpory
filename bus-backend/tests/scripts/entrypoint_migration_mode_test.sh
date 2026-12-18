#!/bin/sh
set -eu

SCRIPT_DIR=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)
ENTRYPOINT="$SCRIPT_DIR/../../docker/entrypoint.sh"
MIGRATION_DISPATCH=$(sed -n '/^# BEGIN MIGRATION MODE DISPATCH$/,/^# END MIGRATION MODE DISPATCH$/p' "$ENTRYPOINT" | sed '1d;$d')

if [ -z "$MIGRATION_DISPATCH" ]; then
    echo 'Migration mode dispatch block was not found.' >&2
    exit 1
fi

export MIGRATION_DISPATCH
export APP_KEY='APP_KEY_SENTINEL_DO_NOT_LOG'
export DB_URL='DB_URL_SENTINEL_DO_NOT_LOG'

run_case() {
    case_name=$1
    case_mode=$2
    php_exit=${3:-0}

    set +e
    output=$(CASE_NAME="$case_name" CASE_MODE="$case_mode" PHP_STUB_EXIT="$php_exit" sh -c '
        set -e
        php() {
            printf "CALL:%s\n" "$*"
            return "$PHP_STUB_EXIT"
        }

        case "$CASE_NAME" in
            unset) unset MIGRATION_MODE ;;
            invalid) MIGRATION_MODE=invalid-value ;;
            *) MIGRATION_MODE=$CASE_MODE ;;
        esac

        eval "$MIGRATION_DISPATCH"
        printf "%s\n" STARTUP_CONTINUED
    ' 2>&1)
    status=$?
    set -e

    case "$output" in
        *APP_KEY_SENTINEL_DO_NOT_LOG*|*DB_URL_SENTINEL_DO_NOT_LOG*)
            echo "$case_name mode logged an environment sentinel." >&2
            exit 1
            ;;
    esac

    case "$case_name" in
        unset|off)
            [ "$status" -eq 0 ] || { echo "$case_name mode returned $status." >&2; exit 1; }
            case "$output" in *CALL:*) echo "$case_name mode invoked a command." >&2; exit 1 ;; esac
            case "$output" in *STARTUP_CONTINUED*) ;; *) echo "$case_name mode stopped startup." >&2; exit 1 ;; esac
            ;;
        status)
            [ "$status" -eq 0 ] || { echo "status mode returned $status." >&2; exit 1; }
            case "$output" in *'CALL:artisan migrate:status'*) ;; *) echo 'status mode did not call migrate:status.' >&2; exit 1 ;; esac
            case "$output" in *'CALL:artisan schema:inspect-pending-migrations'*|*'CALL:artisan migrate --force'*) echo 'status mode called an unexpected command.' >&2; exit 1 ;; esac
            case "$output" in *STARTUP_CONTINUED*) ;; *) echo 'status mode did not continue startup.' >&2; exit 1 ;; esac
            ;;
        inspect)
            [ "$status" -eq 0 ] || { echo "inspect mode returned $status." >&2; exit 1; }
            case "$output" in *'CALL:artisan schema:inspect-pending-migrations'*) ;; *) echo 'inspect mode did not call the inspection command.' >&2; exit 1 ;; esac
            case "$output" in *'CALL:artisan migrate:status'*|*'CALL:artisan migrate --force'*) echo 'inspect mode called an unexpected command.' >&2; exit 1 ;; esac
            case "$output" in *STARTUP_CONTINUED*) ;; *) echo 'inspect mode did not continue startup.' >&2; exit 1 ;; esac
            ;;
        migrate)
            [ "$status" -eq 0 ] || { echo "migrate mode returned $status." >&2; exit 1; }
            case "$output" in *'CALL:artisan migrate --force'*) ;; *) echo 'migrate mode did not map to migrate --force.' >&2; exit 1 ;; esac
            case "$output" in *'CALL:artisan migrate:status'*|*'CALL:artisan schema:inspect-pending-migrations'*) echo 'migrate mode called an unexpected command.' >&2; exit 1 ;; esac
            case "$output" in *STARTUP_CONTINUED*) ;; *) echo 'successful migrate mode did not continue startup.' >&2; exit 1 ;; esac
            ;;
        migrate_failure)
            [ "$status" -eq "$php_exit" ] || { echo "failed migration returned $status instead of $php_exit." >&2; exit 1; }
            case "$output" in *'CALL:artisan migrate --force'*) ;; *) echo 'failed migration was not attempted.' >&2; exit 1 ;; esac
            case "$output" in *STARTUP_CONTINUED*) echo 'failed migration did not stop startup.' >&2; exit 1 ;; esac
            ;;
        invalid)
            [ "$status" -ne 0 ] || { echo 'invalid mode was accepted.' >&2; exit 1; }
            case "$output" in *'Invalid MIGRATION_MODE'*) ;; *) echo 'invalid mode error was not clear.' >&2; exit 1 ;; esac
            case "$output" in *CALL:*) echo 'invalid mode invoked a command.' >&2; exit 1 ;; esac
            ;;
    esac

    printf '%s mode: PASS\n' "$case_name"
}

run_case unset unset
run_case off off
run_case status status
run_case inspect inspect
run_case migrate migrate
run_case migrate_failure migrate 47
run_case invalid invalid
