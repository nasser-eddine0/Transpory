<?php

namespace Tests\Feature;

use App\Models\School;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class StudentImportUploadTest extends TestCase
{
    use RefreshDatabase;

    public function test_school_admin_can_upload_and_parse_a_valid_csv_header_row(): void
    {
        Storage::fake('local');
        [$school, $admin] = $this->schoolAndAdmin();

        $response = $this->actingAs($admin, 'sanctum')->withHeader('Accept', 'application/json')->post('/api/admin/students/parse-import-headers', [
            'file' => UploadedFile::fake()->createWithContent(
                'students.csv',
                "Student Name,Parent CIN\nStudent One,CIN-001\n",
            ),
        ]);

        $response->assertOk();
        $this->assertContains('student_name', $response->json('headers'));
        $this->assertContains('parent_cin', $response->json('headers'));

        $path = $response->json('temporary_file_path');
        $this->assertStringStartsWith("temp/imports/{$school->id}/", $path);
        Storage::disk('local')->assertExists($path);
    }

    public function test_school_admin_upload_rejects_an_unapproved_file_type_without_storing_it(): void
    {
        Storage::fake('local');
        [, $admin] = $this->schoolAndAdmin();

        $response = $this->actingAs($admin, 'sanctum')->withHeader('Accept', 'application/json')->post('/api/admin/students/parse-import-headers', [
            'file' => UploadedFile::fake()->createWithContent('payload.pdf', 'not a spreadsheet'),
        ]);

        $response->assertUnprocessable();
        $this->assertSame([], Storage::disk('local')->allFiles('temp/imports'));
    }

    /** @return array{School, User} */
    private function schoolAndAdmin(): array
    {
        $school = School::create([
            'name' => 'Import Test School',
            'subdomain' => 'import-test',
            'max_buses' => 20,
            'is_active' => true,
            'subscription_status' => 'active',
        ]);

        $admin = User::create([
            'school_id' => $school->id,
            'name' => 'Import Test Admin',
            'email' => 'import-admin@example.com',
            'password' => 'password123',
            'role' => 'admin',
            'status' => 'active',
        ]);

        return [$school, $admin];
    }
}
