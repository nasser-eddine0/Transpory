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

    /** PostgreSQL foreignId() columns compile to bigint. */
    private const FK_REFERENCES = [
        ['migration' => '2026_10_23_000001_create_whatsapp_accounts_table', 'table' => 'whatsapp_accounts', 'column' => 'user_id', 'target' => 'users'],
        ['migration' => '2026_10_23_000001_create_whatsapp_accounts_table', 'table' => 'whatsapp_accounts', 'column' => 'school_id', 'target' => 'schools'],
        ['migration' => '2026_10_23_000002_create_whatsapp_link_tokens_table', 'table' => 'whatsapp_link_tokens', 'column' => 'user_id', 'target' => 'users'],
        ['migration' => '2026_10_23_000002_create_whatsapp_link_tokens_table', 'table' => 'whatsapp_link_tokens', 'column' => 'school_id', 'target' => 'schools'],
        ['migration' => '2026_11_29_000002_create_trip_driver_assignments_table', 'table' => 'trip_driver_assignments', 'column' => 'school_id', 'target' => 'schools'],
        ['migration' => '2026_11_29_000002_create_trip_driver_assignments_table', 'table' => 'trip_driver_assignments', 'column' => 'trip_id', 'target' => 'trips'],
        ['migration' => '2026_11_29_000002_create_trip_driver_assignments_table', 'table' => 'trip_driver_assignments', 'column' => 'driver_id', 'target' => 'users'],
        ['migration' => '2026_11_29_000002_create_trip_driver_assignments_table', 'table' => 'trip_driver_assignments', 'column' => 'bus_id', 'target' => 'buses', 'nullable' => true],
        ['migration' => '2026_11_29_000002_create_trip_driver_assignments_table', 'table' => 'trip_driver_assignments', 'column' => 'changed_by', 'target' => 'users', 'nullable' => true],
        ['migration' => '2026_11_29_000003_create_trip_handovers_table', 'table' => 'trip_handovers', 'column' => 'school_id', 'target' => 'schools'],
        ['migration' => '2026_11_29_000003_create_trip_handovers_table', 'table' => 'trip_handovers', 'column' => 'trip_id', 'target' => 'trips'],
        ['migration' => '2026_11_29_000003_create_trip_handovers_table', 'table' => 'trip_handovers', 'column' => 'from_driver_id', 'target' => 'users'],
        ['migration' => '2026_11_29_000003_create_trip_handovers_table', 'table' => 'trip_handovers', 'column' => 'to_driver_id', 'target' => 'users'],
        ['migration' => '2026_11_29_000003_create_trip_handovers_table', 'table' => 'trip_handovers', 'column' => 'bus_id', 'target' => 'buses', 'nullable' => true],
        ['migration' => '2026_11_29_000003_create_trip_handovers_table', 'table' => 'trip_handovers', 'column' => 'initiated_by', 'target' => 'users'],
        ['migration' => '2026_11_29_000003_create_trip_handovers_table', 'table' => 'trip_handovers', 'column' => 'resolved_by', 'target' => 'users', 'nullable' => true],
    ];

    /**
     * All index relations PostgreSQL will create, including generated primary,
     * unique and ordinary index names, as well as explicitly named partial indexes.
     */
    private const PENDING_INDEX_NAMES = [
        'whatsapp_accounts_pkey',
        'whatsapp_accounts_user_id_unique',
        'whatsapp_accounts_bsuid_hash_unique',
        'whatsapp_accounts_destination_e164_hash_unique',
        'whatsapp_accounts_reverify_at_index',
        'whatsapp_accounts_revoked_at_index',
        'whatsapp_accounts_school_id_status_index',
        'whatsapp_link_tokens_pkey',
        'whatsapp_link_tokens_user_id_unique',
        'whatsapp_link_tokens_token_hash_unique',
        'whatsapp_link_tokens_expires_at_index',
        'whatsapp_link_tokens_claim_idx',
        'trip_driver_assignments_pkey',
        'trip_driver_assignments_school_id_trip_id_to_at_index',
        'trip_driver_assignments_school_id_driver_id_to_at_index',
        'trip_handovers_pkey',
        'trip_handovers_school_id_trip_id_status_index',
        'trip_handovers_school_id_to_driver_id_status_index',
        'trip_handovers_status_expires_at_escalated_at_index',
        'trip_driver_assignments_one_open_per_trip',
        'trip_handovers_one_open_per_trip',
        'demo_requests_pkey',
        'demo_requests_email_created_at_index',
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

            $this->reportPostgresServerVersion($driver);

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

            $this->reportForeignKeyTargets($driver);
            $this->reportPendingIndexNameCollisions($driver);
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

    private function reportPostgresServerVersion(string $driver): void
    {
        if ($driver !== 'pgsql') {
            $this->line('[schema-inspection] postgres_server_version_num=not_applicable');

            return;
        }

        $row = DB::selectOne("SELECT current_setting('server_version_num') AS server_version_num");
        $version = (string) ($row->server_version_num ?? '');

        if (preg_match('/^\\d+$/', $version) !== 1) {
            throw new \RuntimeException('PostgreSQL server version metadata was unavailable.');
        }

        $this->line('[schema-inspection] postgres_server_version_num='.$version);
    }

    private function reportForeignKeyTargets(string $driver): void
    {
        $targets = array_values(array_unique(array_column(self::FK_REFERENCES, 'target')));
        $metadata = [];

        foreach ($targets as $table) {
            $row = $driver === 'pgsql'
                ? $this->postgresPrimaryKeyMetadata($table)
                : $this->sqlitePrimaryKeyMetadata($table);

            $metadata[$table] = $row;
            if ($row === null) {
                $this->line(sprintf(
                    '[schema-inspection] fk_target table=%s column=id exists=no data_type=unavailable nullable=unavailable primary_key=no identity=unavailable default_class=unavailable',
                    $table
                ));
                continue;
            }

            $this->line(sprintf(
                '[schema-inspection] fk_target table=%s column=id exists=yes data_type=%s nullable=%s primary_key=%s identity=%s default_class=%s',
                $table,
                $this->safeTypeName((string) $row->data_type),
                self::databaseBoolean($row->nullable) ? 'yes' : 'no',
                self::databaseBoolean($row->is_primary_key) ? 'yes' : 'no',
                $row->identity_kind,
                $row->default_class
            ));
        }

        $expectedType = $driver === 'pgsql' ? 'bigint' : 'integer';
        foreach (self::FK_REFERENCES as $reference) {
            $target = $metadata[$reference['target']] ?? null;
            $compatible = $target !== null
                && self::isCompatibleForeignKeyTarget(
                    $driver,
                    (string) $target->data_type,
                    self::databaseBoolean($target->is_primary_key)
                );

            $this->line(sprintf(
                '[schema-inspection] fk_compatibility migration=%s column=%s.%s source_nullable=%s target=%s.id expected_type=%s actual_type=%s target_primary_key=%s fk_compatibility=%s',
                $reference['migration'],
                $reference['table'],
                $reference['column'],
                ($reference['nullable'] ?? false) ? 'yes' : 'no',
                $reference['target'],
                $expectedType,
                $target === null ? 'unavailable' : $this->safeTypeName((string) $target->data_type),
                $target !== null && self::databaseBoolean($target->is_primary_key) ? 'yes' : 'no',
                $compatible ? 'yes' : 'no'
            ));
        }
    }

    private function postgresPrimaryKeyMetadata(string $table): ?object
    {
        return DB::selectOne(
            <<<'SQL'
            SELECT
                format_type(a.atttypid, a.atttypmod) AS data_type,
                NOT a.attnotnull AS nullable,
                EXISTS (
                    SELECT 1
                    FROM pg_index i
                    WHERE i.indrelid = c.oid
                      AND i.indisprimary
                      AND i.indnkeyatts = 1
                      AND a.attnum = ANY(i.indkey)
                ) AS is_primary_key,
                CASE a.attidentity
                    WHEN 'a' THEN 'always'
                    WHEN 'd' THEN 'by_default'
                    ELSE 'no'
                END AS identity_kind,
                CASE
                    WHEN a.attidentity <> '' THEN 'identity'
                    WHEN pg_get_expr(d.adbin, d.adrelid) LIKE 'nextval(%' THEN 'sequence'
                    WHEN pg_get_expr(d.adbin, d.adrelid) IS NULL THEN 'none'
                    ELSE 'other'
                END AS default_class
            FROM pg_class c
            JOIN pg_namespace n ON n.oid = c.relnamespace
            JOIN pg_attribute a ON a.attrelid = c.oid AND a.attname = 'id' AND a.attnum > 0 AND NOT a.attisdropped
            LEFT JOIN pg_attrdef d ON d.adrelid = c.oid AND d.adnum = a.attnum
            WHERE n.nspname = current_schema()
              AND c.relname = ?
              AND c.relkind IN ('r', 'p')
            LIMIT 1
            SQL,
            [$table]
        );
    }

    private function sqlitePrimaryKeyMetadata(string $table): ?object
    {
        $rows = DB::select(sprintf('PRAGMA table_info("%s")', $table));
        $row = collect($rows)->firstWhere('name', 'id');

        if ($row === null) {
            return null;
        }

        $primaryColumns = collect($rows)->filter(fn (object $column): bool => (int) $column->pk > 0)->count();
        $isPrimary = (int) $row->pk > 0 && $primaryColumns === 1;
        $default = strtolower((string) ($row->dflt_value ?? ''));

        return (object) [
            'data_type' => strtolower((string) $row->type),
            'nullable' => ! ((bool) $row->notnull || $isPrimary),
            'is_primary_key' => $isPrimary,
            'identity_kind' => 'not_applicable',
            'default_class' => str_contains($default, 'nextval(') ? 'sequence' : ($default === '' ? 'none' : 'other'),
        ];
    }

    private static function isCompatibleForeignKeyTarget(string $driver, string $type, bool $isPrimaryKey): bool
    {
        $normalizedType = strtolower(trim($type));
        $expectedType = $driver === 'pgsql' ? 'bigint' : 'integer';

        return $isPrimaryKey && $normalizedType === $expectedType;
    }

    private static function databaseBoolean(mixed $value): bool
    {
        return in_array($value, [true, 1, '1', 't', 'true'], true);
    }

    private function reportPendingIndexNameCollisions(string $driver): void
    {
        foreach (self::PENDING_INDEX_NAMES as $indexName) {
            $objects = $driver === 'pgsql'
                ? DB::select(
                    <<<'SQL'
                    SELECT
                        c.relkind,
                        n.nspname AS schema_name,
                        target.relname AS table_name
                    FROM pg_class c
                    JOIN pg_namespace n ON n.oid = c.relnamespace
                    LEFT JOIN pg_index i ON i.indexrelid = c.oid
                    LEFT JOIN pg_class target ON target.oid = i.indrelid
                    WHERE n.nspname = current_schema()
                      AND c.relname = ?
                    SQL,
                    [$indexName]
                )
                : DB::select(
                    'SELECT type AS relkind, "main" AS schema_name, tbl_name AS table_name FROM sqlite_master WHERE name = ? AND type IN (?, ?, ?, ?)',
                    [$indexName, 'index', 'table', 'view', 'trigger']
                );

            if ($objects === []) {
                $this->line(sprintf('[schema-inspection] index_name=%s collision=no', $indexName));
                continue;
            }

            foreach ($objects as $object) {
                $objectType = $this->relationTypeName((string) $object->relkind);
                $this->line(sprintf(
                    '[schema-inspection] index_name=%s collision=yes object_type=%s schema=%s table=%s',
                    $indexName,
                    $objectType,
                    $this->safeTypeName((string) $object->schema_name),
                    $object->table_name === null ? 'none' : $this->safeTypeName((string) $object->table_name)
                ));
            }
        }
    }

    private function relationTypeName(string $relkind): string
    {
        return match ($relkind) {
            'index' => 'index',
            'table' => 'table',
            'view' => 'view',
            'trigger' => 'trigger',
            'i' => 'index',
            'I' => 'partitioned_index',
            'r' => 'table',
            'p' => 'partitioned_table',
            'S' => 'sequence',
            'v' => 'view',
            'm' => 'materialized_view',
            'f' => 'foreign_table',
            't' => 'toast_table',
            default => 'other_relation',
        };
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
