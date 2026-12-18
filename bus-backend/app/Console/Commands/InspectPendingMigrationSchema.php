<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class InspectPendingMigrationSchema extends Command
{
    protected $signature = 'schema:inspect-pending-migrations';

    protected $description = 'Read-only schema inventory for the pending production migrations.';

    private const TABLES = [
        'whatsapp_accounts',
        'whatsapp_link_tokens',
        'trip_driver_assignments',
        'trip_handovers',
        'demo_requests',
    ];

    private const COLUMNS = [
        'schools' => [
            'stripe_last_event_at',
            'address',
            'phone',
            'email',
            'school_hours',
            'holidays',
        ],
        'users' => [
            'two_factor_enabled',
            'two_factor_secret',
            'license_expires_at',
        ],
        'buses' => [
            'last_location_captured_at',
            'last_location_received_at',
            'insurance_expires_at',
            'inspection_expires_at',
        ],
        'trips' => [
            'incident_reason',
            'incident_severity',
            'incident_reported_at',
        ],
    ];

    private const INDEXES = [
        'trip_driver_assignments' => 'trip_driver_assignments_one_open_per_trip',
        'trip_handovers' => 'trip_handovers_one_open_per_trip',
    ];

    private const PENDING_MIGRATIONS = [
        '2026_10_23_000001_create_whatsapp_accounts_table',
        '2026_10_23_000002_create_whatsapp_link_tokens_table',
        '2026_11_28_000001_add_stripe_last_event_at_to_schools_table',
        '2026_11_28_000002_add_school_profile_settings_to_schools_table',
        '2026_11_28_000003_add_two_factor_to_users_table',
        '2026_11_29_000001_add_safety_gps_and_expiry_fields',
        '2026_11_29_000002_create_trip_driver_assignments_table',
        '2026_11_29_000003_create_trip_handovers_table',
        '2026_11_29_000004_add_postgres_partial_unique_indexes_for_handovers',
        '2026_12_17_000001_create_demo_requests_table',
    ];

    public function handle(): int
    {
        $connection = DB::connection();
        $driver = $connection->getDriverName();

        if ($driver !== 'pgsql' && ! ($driver === 'sqlite' && app()->environment('testing'))) {
            $this->error('[schema-inspection] PostgreSQL is required; inspection stopped without querying schema.');

            return self::FAILURE;
        }

        $schema = $connection->getSchemaBuilder();

        try {
            $this->line('[schema-inspection] access=read-only');

            $tableExists = [];
            foreach (self::TABLES as $table) {
                $tableExists[$table] = $schema->hasTable($table);
                $this->line(sprintf(
                    '[schema-inspection] table %s exists=%s',
                    $table,
                    $tableExists[$table] ? 'yes' : 'no'
                ));
            }

            foreach (self::COLUMNS as $table => $columns) {
                $hasTable = $schema->hasTable($table);
                $columnMetadata = $hasTable
                    ? collect($schema->getColumns($table))->keyBy('name')
                    : collect();

                foreach ($columns as $columnName) {
                    $column = $columnMetadata->get($columnName);

                    if ($column === null) {
                        $this->line(sprintf(
                            '[schema-inspection] column %s.%s exists=no',
                            $table,
                            $columnName
                        ));
                        continue;
                    }

                    $type = $this->safeTypeName((string) ($column['type_name'] ?? $column['type'] ?? 'unknown'));
                    $nullable = ($column['nullable'] ?? false) ? 'yes' : 'no';
                    $default = $this->safeDefault($table, $columnName, $column['default'] ?? null);

                    $this->line(sprintf(
                        '[schema-inspection] column %s.%s exists=yes type=%s nullable=%s default=%s',
                        $table,
                        $columnName,
                        $type,
                        $nullable,
                        $default
                    ));
                }
            }

            foreach (self::INDEXES as $table => $indexName) {
                if (! $schema->hasTable($table)) {
                    $this->line(sprintf('[schema-inspection] index %s exists=no table_absent=yes', $indexName));
                    $this->line(sprintf('[schema-inspection] duplicate_check table=%s status=skipped_table_absent', $table));
                    continue;
                }

                $this->reportIndex($driver, $table, $indexName);
                $this->reportDuplicateSummary($table);
            }

            $this->reportMigrationLedger($schema);
        } catch (Throwable $exception) {
            Log::error('Read-only schema inspection failed.', [
                'exception_class' => get_class($exception),
            ]);
            $this->error('[schema-inspection] inspection failed; diagnostic details withheld.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function reportIndex(string $driver, string $table, string $indexName): void
    {
        if ($driver === 'pgsql') {
            $row = DB::selectOne(
                'SELECT indexdef FROM pg_indexes WHERE schemaname = current_schema() AND tablename = ? AND indexname = ?',
                [$table, $indexName]
            );
            $definition = $row?->indexdef;
        } else {
            $row = DB::selectOne(
                'SELECT sql AS indexdef FROM sqlite_master WHERE type = ? AND tbl_name = ? AND name = ?',
                ['index', $table, $indexName]
            );
            $definition = $row?->indexdef;
        }

        if ($definition === null) {
            $this->line(sprintf('[schema-inspection] index %s exists=no', $indexName));

            return;
        }

        $this->line(sprintf('[schema-inspection] index %s exists=yes definition=%s', $indexName, trim((string) $definition)));
    }

    private function reportDuplicateSummary(string $table): void
    {
        try {
            $baseQuery = DB::table($table)->select('trip_id')->groupBy('trip_id');

            if ($table === 'trip_driver_assignments') {
                $duplicateGroups = $baseQuery
                    ->whereNull('to_at')
                    ->selectRaw('COUNT(*) AS duplicate_count')
                    ->havingRaw('COUNT(*) > 1');
            } else {
                $duplicateGroups = $baseQuery
                    ->whereIn('status', ['pending', 'mismatch_frozen'])
                    ->selectRaw('COUNT(*) AS duplicate_count')
                    ->havingRaw('COUNT(*) > 1');
            }

            $summary = DB::query()
                ->fromSub($duplicateGroups, 'duplicate_groups')
                ->selectRaw('COUNT(*) AS group_count, COALESCE(MAX(duplicate_count), 0) AS maximum_duplicates')
                ->first();

            $this->line(sprintf(
                '[schema-inspection] duplicate_check table=%s duplicate_groups=%d max_duplicates_per_trip=%d',
                $table,
                (int) ($summary->group_count ?? 0),
                (int) ($summary->maximum_duplicates ?? 0)
            ));
        } catch (Throwable $exception) {
            Log::error('Read-only duplicate preflight failed.', [
                'table' => $table,
                'exception_class' => get_class($exception),
            ]);
            $this->line(sprintf('[schema-inspection] duplicate_check table=%s status=unavailable', $table));
        }
    }

    private function reportMigrationLedger($schema): void
    {
        if (! $schema->hasTable('migrations')) {
            $this->line('[schema-inspection] migration_ledger exists=no');
            foreach (self::PENDING_MIGRATIONS as $migration) {
                $this->line(sprintf('[schema-inspection] migration %s recorded=no', $migration));
            }

            return;
        }

        $this->line('[schema-inspection] migration_ledger exists=yes');

        if (! $schema->hasColumn('migrations', 'migration')) {
            $this->line('[schema-inspection] migration_ledger status=unavailable');
            return;
        }

        $recorded = DB::table('migrations')
            ->whereIn('migration', self::PENDING_MIGRATIONS)
            ->pluck('migration')
            ->all();
        $recorded = array_fill_keys($recorded, true);

        foreach (self::PENDING_MIGRATIONS as $migration) {
            $this->line(sprintf(
                '[schema-inspection] migration %s recorded=%s',
                $migration,
                isset($recorded[$migration]) ? 'yes' : 'no'
            ));
        }
    }

    private function safeTypeName(string $type): string
    {
        return preg_match('/^[a-zA-Z0-9_ ().,\[\]]+$/', $type) === 1
            ? $type
            : 'custom_type_omitted';
    }

    private function safeDefault(string $table, string $column, mixed $default): string
    {
        if ($default === null) {
            return 'none';
        }

        $value = strtolower(trim((string) $default));
        $value = preg_replace('/^\((.*)\)$/', '$1', $value) ?? $value;
        $value = preg_replace("/^'([^']*)'(?:\\:\\:.*)?$/", '$1', $value) ?? $value;
        $value = trim($value, "'() ");

        $knownDefaults = [
            'users.two_factor_enabled' => ['false', '0'],
        ];

        if (in_array($value, $knownDefaults[$table.'.'.$column] ?? [], true)) {
            return 'false';
        }

        return 'present_value_omitted';
    }
}
