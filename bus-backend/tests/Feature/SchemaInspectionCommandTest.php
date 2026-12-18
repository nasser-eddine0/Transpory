<?php

namespace Tests\Feature;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use App\Console\Commands\InspectPendingMigrationSchema;
use Tests\TestCase;

class SchemaInspectionCommandTest extends TestCase
{
    use RefreshDatabase;

    private array $inspectionQueries = [];

    public function test_postgres_server_version_is_reported_with_a_read_only_query(): void
    {
        $driver = DB::connection()->getDriverName();
        $expectedVersion = $driver === 'pgsql'
            ? (string) DB::selectOne("SELECT current_setting('server_version_num') AS server_version_num")->server_version_num
            : 'not_applicable';

        $this->captureInspectionQueries();

        $this->assertSame(0, Artisan::call('schema:inspect-pending-migrations'));
        $output = Artisan::output();

        $this->assertStringContainsString(
            '[schema-inspection] postgres_server_version_num='.$expectedVersion,
            $output
        );
        if ($driver === 'pgsql') {
            $this->assertMatchesRegularExpression('/^[0-9]+$/', $expectedVersion);
        }
        $this->assertOnlyReadQueries($this->inspectionQueries);
    }

    public function test_absent_tables_are_reported_and_never_queried_for_rows(): void
    {
        foreach ([
            'trip_handovers',
            'trip_driver_assignments',
            'whatsapp_link_tokens',
            'whatsapp_accounts',
            'demo_requests',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        $this->captureInspectionQueries();

        $this->assertSame(0, Artisan::call('schema:inspect-pending-migrations'));
        $output = Artisan::output();
        foreach ([
            'whatsapp_accounts',
            'whatsapp_link_tokens',
            'trip_driver_assignments',
            'trip_handovers',
            'demo_requests',
        ] as $table) {
            $this->assertStringContainsString("table {$table} exists=no", $output);
        }

        $this->assertStringContainsString('duplicate_check table=trip_driver_assignments status=skipped_table_absent', $output);
        $this->assertStringContainsString('duplicate_check table=trip_handovers status=skipped_table_absent', $output);
        $this->assertOnlyReadQueries($this->inspectionQueries);
    }

    public function test_present_schema_and_ledger_are_reported_without_writes_or_record_data(): void
    {
        $schoolSentinel = 'SCHEMA_INSPECTION_PRIVATE_SCHOOL_SENTINEL';
        $emailSentinel = 'schema-inspection-private@example.invalid';
        $schoolId = 918273645;
        DB::table('schools')->insert([
            'id' => $schoolId,
            'name' => $schoolSentinel,
            'subdomain' => 'schema-inspection-sentinel',
            'email' => $emailSentinel,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $schoolCountBefore = DB::table('schools')->count();
        $ledgerCountBefore = DB::table('migrations')->count();
        $this->captureInspectionQueries();
        $previousAppKey = getenv('APP_KEY');
        $previousDbUrl = getenv('DB_URL');
        putenv('APP_KEY=APP_KEY_SCHEMA_SECRET_SENTINEL');
        putenv('DB_URL=DB_URL_SCHEMA_SECRET_SENTINEL');

        try {
            $this->assertSame(0, Artisan::call('schema:inspect-pending-migrations'));
            $output = Artisan::output();
        } finally {
            $previousAppKey === false ? putenv('APP_KEY') : putenv('APP_KEY='.$previousAppKey);
            $previousDbUrl === false ? putenv('DB_URL') : putenv('DB_URL='.$previousDbUrl);
        }

        $this->assertStringContainsString('[schema-inspection] access=read-only', $output);
        $this->assertStringContainsString('table demo_requests exists=yes', $output);
        $this->assertStringContainsString('column schools.stripe_last_event_at exists=yes', $output);
        $this->assertStringContainsString('column users.two_factor_enabled exists=yes', $output);
        $this->assertStringContainsString('default=false', $output);
        $this->assertStringContainsString('index trip_driver_assignments_one_open_per_trip exists=yes', $output);
        $this->assertStringContainsString('index trip_handovers_one_open_per_trip exists=yes', $output);
        $this->assertStringContainsString('migration 2026_12_17_000001_create_demo_requests_table recorded=yes', $output);
        $this->assertStringNotContainsString($schoolSentinel, $output);
        $this->assertStringNotContainsString($emailSentinel, $output);
        $this->assertStringNotContainsString((string) $schoolId, $output);
        $this->assertStringNotContainsString('APP_KEY_SCHEMA_SECRET_SENTINEL', $output);
        $this->assertStringNotContainsString('DB_URL_SCHEMA_SECRET_SENTINEL', $output);
        $this->assertSame($schoolCountBefore, DB::table('schools')->count());
        $this->assertSame($ledgerCountBefore, DB::table('migrations')->count());
        $this->assertOnlyReadQueries($this->inspectionQueries);
    }

    public function test_foreign_key_target_metadata_and_compatibility_are_reported_without_sensitive_values(): void
    {
        $driver = DB::connection()->getDriverName();
        $expectedType = $driver === 'pgsql' ? 'bigint' : 'integer';
        $expectedIdentity = $driver === 'pgsql' ? 'no' : 'not_applicable';
        $expectedDefault = $driver === 'pgsql' ? 'sequence' : 'none';
        $previousAppKey = getenv('APP_KEY');
        $previousDbUrl = getenv('DB_URL');
        putenv('APP_KEY=FK_METADATA_APP_KEY_SENTINEL');
        putenv('DB_URL=FK_METADATA_DB_URL_SENTINEL');
        $this->captureInspectionQueries();

        try {
            $this->assertSame(0, Artisan::call('schema:inspect-pending-migrations'));
            $output = Artisan::output();
        } finally {
            $previousAppKey === false ? putenv('APP_KEY') : putenv('APP_KEY='.$previousAppKey);
            $previousDbUrl === false ? putenv('DB_URL') : putenv('DB_URL='.$previousDbUrl);
        }

        foreach (['schools', 'users', 'trips', 'buses'] as $table) {
            $this->assertStringContainsString(
                "[schema-inspection] fk_target table={$table} column=id exists=yes data_type={$expectedType} nullable=no primary_key=yes identity={$expectedIdentity} default_class={$expectedDefault}",
                $output
            );
        }
        $this->assertStringContainsString(
            "fk_compatibility migration=2026_11_29_000002_create_trip_driver_assignments_table column=trip_driver_assignments.trip_id source_nullable=no target=trips.id expected_type={$expectedType} actual_type={$expectedType} target_primary_key=yes fk_compatibility=yes",
            $output
        );
        $this->assertStringNotContainsString('FK_METADATA_APP_KEY_SENTINEL', $output);
        $this->assertStringNotContainsString('FK_METADATA_DB_URL_SENTINEL', $output);
        $this->assertStringNotContainsString('SCHEMA_INSPECTION_PRIVATE', $output);
        $this->assertStringNotContainsString('41001', $output);
        $this->assertSame(16, substr_count($output, '[schema-inspection] fk_compatibility migration='));
        $this->assertOnlyReadQueries($this->inspectionQueries);

        $compatibility = new \ReflectionMethod(InspectPendingMigrationSchema::class, 'isCompatibleForeignKeyTarget');
        $compatibility->setAccessible(true);
        $this->assertTrue($compatibility->invoke(null, 'pgsql', 'bigint', true));
        $this->assertFalse($compatibility->invoke(null, 'pgsql', 'integer', true));
        $this->assertFalse($compatibility->invoke(null, 'pgsql', 'bigint', false));
    }

    public function test_all_pending_index_names_are_checked_globally_for_collisions(): void
    {
        DB::statement('DROP INDEX IF EXISTS trip_driver_assignments_one_open_per_trip');
        DB::statement('DROP INDEX IF EXISTS trip_handovers_one_open_per_trip');
        Schema::create('schema_inspection_index_fixture', function ($table): void {
            $table->id();
            $table->string('marker');
            $table->index('marker', 'trip_driver_assignments_one_open_per_trip');
        });

        $schemaName = DB::connection()->getDriverName() === 'pgsql'
            ? DB::selectOne('SELECT current_schema() AS schema_name')->schema_name
            : 'main';

        $this->captureInspectionQueries();
        $this->assertSame(0, Artisan::call('schema:inspect-pending-migrations'));
        $output = Artisan::output();

        $this->assertStringContainsString(
            "[schema-inspection] index_name=trip_driver_assignments_one_open_per_trip collision=yes object_type=index schema={$schemaName} table=schema_inspection_index_fixture",
            $output
        );
        $this->assertStringContainsString(
            '[schema-inspection] index_name=trip_handovers_one_open_per_trip collision=no',
            $output
        );
        $pendingIndexNames = [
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
        foreach ($pendingIndexNames as $indexName) {
            $this->assertStringContainsString("[schema-inspection] index_name={$indexName} ", $output);
        }
        $this->assertSame(count($pendingIndexNames), substr_count($output, '[schema-inspection] index_name='));
        $this->assertStringNotContainsString('marker', $output);
        $this->assertOnlyReadQueries($this->inspectionQueries);
    }

    public function test_duplicate_preflight_returns_only_group_counts_and_does_not_mutate_data(): void
    {
        Schema::dropIfExists('trip_handovers');
        Schema::dropIfExists('trip_driver_assignments');

        Schema::create('trip_driver_assignments', function ($table): void {
            $table->id();
            $table->unsignedBigInteger('trip_id');
            $table->timestamp('to_at')->nullable();
        });
        Schema::create('trip_handovers', function ($table): void {
            $table->id();
            $table->unsignedBigInteger('trip_id');
            $table->string('status');
        });

        DB::table('trip_driver_assignments')->insert([
            ['trip_id' => 41001, 'to_at' => null],
            ['trip_id' => 41001, 'to_at' => null],
            ['trip_id' => 41002, 'to_at' => now()],
        ]);
        DB::table('trip_handovers')->insert([
            ['trip_id' => 42001, 'status' => 'pending'],
            ['trip_id' => 42001, 'status' => 'mismatch_frozen'],
            ['trip_id' => 42001, 'status' => 'pending'],
            ['trip_id' => 42002, 'status' => 'cancelled'],
            ['trip_id' => 42002, 'status' => 'cancelled'],
        ]);

        $assignmentCountBefore = DB::table('trip_driver_assignments')->count();
        $handoverCountBefore = DB::table('trip_handovers')->count();
        $this->captureInspectionQueries();

        $this->assertSame(0, Artisan::call('schema:inspect-pending-migrations'));
        $output = Artisan::output();
        $this->assertStringContainsString('duplicate_check table=trip_driver_assignments duplicate_groups=1 max_duplicates_per_trip=2', $output);
        $this->assertStringContainsString('duplicate_check table=trip_handovers duplicate_groups=1 max_duplicates_per_trip=3', $output);
        $this->assertStringNotContainsString('41001', $output);
        $this->assertStringNotContainsString('41002', $output);
        $this->assertStringNotContainsString('42001', $output);
        $this->assertStringNotContainsString('42002', $output);
        $this->assertSame($assignmentCountBefore, DB::table('trip_driver_assignments')->count());
        $this->assertSame($handoverCountBefore, DB::table('trip_handovers')->count());
        $this->assertOnlyReadQueries($this->inspectionQueries);
    }

    private function captureInspectionQueries(): void
    {
        $this->inspectionQueries = [];
        DB::listen(function (QueryExecuted $query): void {
            $this->inspectionQueries[] = $query->sql;
        });
    }

    /** @param list<string> $queries */
    private function assertOnlyReadQueries(array $queries): void
    {
        $this->assertNotEmpty($queries);

        foreach ($queries as $sql) {
            $this->assertMatchesRegularExpression('/^\s*(select|pragma)\b/i', $sql, $sql);
        }
    }
}
