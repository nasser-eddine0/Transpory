<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Imports\HeadersOnlyImport;
use App\Imports\StudentsImport;
use App\Models\AuditLog;
use App\Models\Bus;
use App\Models\Notification;
use App\Models\Presence;
use App\Models\School;
use App\Models\Student;
use App\Models\Trip;
use App\Models\TripHandover;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\FirebaseMembershipSynchronizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\Response;

class AdminController extends Controller
{
    public function bootstrap(): JsonResponse
    {
        $admin = request()->user();
        $schoolId = (int) $admin->school_id;

        // Use select to reduce payload size and eager load only necessary relations
        $users = User::query()
            ->where('school_id', $schoolId)
            ->select(['id', 'name', 'email', 'phone', 'role', 'status', 'cin'])
            ->with([
                'drivenBus:id,driver_id,plate_number',
                'children:id,parent_id',
            ])
            ->orderBy('name')
            ->get();

        $buses = Bus::query()
            ->where('school_id', $schoolId)
            ->with(['driver:id,name,email', 'activeTrip'])
            ->orderBy('bus_name')
            ->get();

        $students = Student::query()
            ->where('school_id', $schoolId)
            ->with(['parent:id,name,email,phone', 'bus:id,bus_name'])
            ->orderBy('full_name')
            ->get();

        $drivers = $users->where('role', 'driver');
        $parents = $users->where('role', 'parent');

        return response()->json([
            'users' => $users->mapWithKeys(fn (User $user) => [(string) $user->id => $this->serializeUser($user)])->all(),
            'drivers' => $drivers->mapWithKeys(fn (User $user) => [(string) $user->id => $this->serializeDriver($user)])->all(),
            'parents' => $parents->mapWithKeys(fn (User $user) => [(string) $user->id => $this->serializeParent($user)])->all(),
            'students' => $students->mapWithKeys(fn (Student $student) => [(string) $student->id => $this->serializeStudent($student)])->all(),
            'buses' => $buses->mapWithKeys(fn (Bus $bus) => [(string) $bus->id => $this->serializeBus($bus)])->all(),
            'summary' => [
                'todayTrips' => Trip::query()->where('school_id', $schoolId)->whereDate('trip_date', today())->count(),
            ],
            'notifications' => $admin ? $this->serializeNotifications($schoolId, (int) $admin->id) : [],
        ]);
    }

    public function storeUser(Request $request): JsonResponse
    {
        $schoolId = $this->tenantSchoolId($request);

        $validated = $request->validate([
            'role' => ['required', Rule::in(['driver', 'parent'])],
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'phone' => ['nullable', 'string', 'max:40'],
            'cin' => ['nullable', 'string', 'max:100'],
            'licenseExpiresAt' => ['nullable', 'date'],
            'busId' => ['nullable', 'integer', $this->tenantExists('buses', $schoolId)],
        ]);

        $displacedDriverId = ! empty($validated['busId'])
            ? Bus::query()->where('school_id', $schoolId)->where('id', $validated['busId'])->value('driver_id')
            : null;

        $user = DB::transaction(function () use ($validated, $schoolId) {
            $user = User::create([
                'school_id' => $schoolId,
                'role' => $validated['role'],
                'name' => $validated['name'],
                'email' => strtolower($validated['email']),
                'phone' => $validated['phone'] ?? null,
                'password' => Str::random(64),
                'status' => 'invited',
                'cin' => $validated['cin'] ?? null,
                'license_expires_at' => $validated['licenseExpiresAt'] ?? null,
            ]);

            if ($user->role === 'driver' && $user->status === 'active') {
                $this->syncDriverBus($user, $validated['busId'] ?? null, $schoolId);
            }

            app(FirebaseMembershipSynchronizer::class)->enqueue($user);

            return $user;
        });

        if ($displacedDriverId && (int) $displacedDriverId !== (int) $user->id) {
            $displacedDriver = User::query()->where('school_id', $schoolId)->find($displacedDriverId);
            if ($displacedDriver) {
                $this->syncFirebaseMembership($displacedDriver->loadMissing('drivenBus'));
            }
        }

        return response()->json([
            'message' => 'User created.',
            'user' => $this->serializeUser($user->loadMissing(['drivenBus', 'children'])),
        ], 201);
    }

    public function updateUser(Request $request, User $user): JsonResponse
    {
        $schoolId = $this->tenantSchoolId($request);

        if ($user->role === 'admin' || $user->role === 'super_admin') {
            return response()->json(['message' => 'School administrators cannot modify administrator accounts.'], 403);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'phone' => ['nullable', 'string', 'max:40'],
            'password' => ['nullable', 'string', 'min:8'],
            'status' => ['required', Rule::in(['active', 'disabled', 'invited'])],
            'cin' => ['nullable', 'string', 'max:100'],
            'licenseExpiresAt' => ['nullable', 'date'],
            'busId' => ['nullable', 'integer', $this->tenantExists('buses', $schoolId)],
        ]);

        $displacedDriverId = ! empty($validated['busId'])
            ? Bus::query()->where('school_id', $schoolId)->where('id', $validated['busId'])->value('driver_id')
            : null;

        DB::transaction(function () use ($validated, $user, $schoolId) {
            $nextStatus = $user->status === 'invited' ? 'invited' : $validated['status'];
            $user->fill([
                'name' => $validated['name'],
                'email' => strtolower($validated['email']),
                'phone' => $validated['phone'] ?? null,
                'status' => $nextStatus,
                'cin' => $validated['cin'] ?? null,
                'license_expires_at' => $validated['licenseExpiresAt'] ?? null,
            ]);

            if (! empty($validated['password'])) {
                $user->password = $validated['password'];
            }

            $accessChanged = $user->isDirty(['email', 'status']);
            $user->save();
            if ($accessChanged) {
                $user->tokens()->delete();
            }

            if ($user->role === 'driver') {
                $this->syncDriverBus($user, $nextStatus === 'disabled' ? null : ($validated['busId'] ?? null), $schoolId);
            }

            if ($user->role !== 'driver') {
                Bus::query()->where('school_id', $schoolId)->where('driver_id', $user->id)->update(['driver_id' => null]);
            }

            app(FirebaseMembershipSynchronizer::class)->enqueue($user);
        });

        if ($displacedDriverId && (int) $displacedDriverId !== (int) $user->id) {
            $displacedDriver = User::query()->where('school_id', $schoolId)->find($displacedDriverId);
            if ($displacedDriver) {
                $this->syncFirebaseMembership($displacedDriver->loadMissing('drivenBus'));
            }
        }

        return response()->json([
            'message' => 'User updated.',
            'user' => $this->serializeUser($user->loadMissing(['drivenBus', 'children'])),
        ]);
    }

    public function disableUser(Request $request, User $user): JsonResponse
    {
        $schoolId = $this->tenantSchoolId($request);

        if ($user->role === 'admin' || $user->role === 'super_admin') {
            return response()->json(['message' => 'School administrators cannot disable administrator accounts.'], 403);
        }

        if ($user->role === 'driver' && $this->driverHasActiveTrip($schoolId, $user->id)) {
            return response()->json(['message' => 'Cannot disable a driver with an active trip in progress.'], 422);
        }

        DB::transaction(function () use ($user, $schoolId) {
            $user->update(['status' => 'disabled']);

            if ($user->role === 'driver') {
                Bus::query()->where('school_id', $schoolId)->where('driver_id', $user->id)->update(['driver_id' => null]);
            }

            app(FirebaseMembershipSynchronizer::class)->enqueue($user, $schoolId, false);
        });

        return response()->json(['message' => 'User disabled.']);
    }

    public function generateInviteLink(Request $request, User $user): JsonResponse
    {
        $schoolId = $this->tenantSchoolId($request);

        if ((int) $user->school_id !== $schoolId) {
            return response()->json(['message' => 'User not found.'], 404);
        }

        if ($user->role === 'admin' || $user->role === 'super_admin') {
            return response()->json(['message' => 'School administrators cannot generate invite links for administrator accounts.'], 403);
        }

        if ($user->status !== 'invited') {
            return response()->json(['message' => 'Invite links can only be generated for pending accounts.'], 422);
        }

        return response()->json($this->createOneTimeInviteToken($user));
    }

    public function revokeInvite(Request $request, User $user): JsonResponse
    {
        $schoolId = $this->tenantSchoolId($request);
        if ((int) $user->school_id !== $schoolId || in_array($user->role, ['admin', 'super_admin'], true)) {
            return response()->json(['message' => 'User not found.'], 404);
        }

        DB::table('password_reset_tokens')->where('email', strtolower($user->email))->delete();
        return response()->json(['message' => 'Invitation revoked.']);
    }

    public function destroyUser(Request $request, User $user): JsonResponse
    {
        $schoolId = $this->tenantSchoolId($request);

        if ($user->role === 'admin' || $user->role === 'super_admin') {
            return response()->json(['message' => 'School administrators cannot delete administrator accounts.'], 403);
        }

        if ($user->role === 'driver' && $this->driverHasActiveTrip($schoolId, $user->id)) {
            return response()->json(['message' => 'Cannot delete a driver with an active trip in progress.'], 422);
        }

        DB::transaction(function () use ($user, $schoolId) {
            if ($user->role === 'driver') {
                Bus::query()->where('school_id', $schoolId)->where('driver_id', $user->id)->update(['driver_id' => null]);
            }

            if ($user->role === 'parent') {
                Student::query()->where('school_id', $schoolId)->where('parent_id', $user->id)->update(['parent_id' => null]);
            }

            app(FirebaseMembershipSynchronizer::class)->enqueue($user, $schoolId, false);

            $user->delete();
        });

        return response()->json(['message' => 'User deleted.']);
    }

    public function storeStudent(Request $request, AuditLogger $auditLogger): JsonResponse
    {
        $schoolId = $this->tenantSchoolId($request);
        $validated = $this->validateStudent($request);

        if (! $this->busHasCapacityForStudent($schoolId, $validated['busId'] ?? null)) {
            return response()->json([
                'message' => 'Bus capacity would be exceeded.',
            ], 422);
        }

        $student = Student::create([
            'school_id' => $schoolId,
            'full_name' => $validated['name'],
            'grade' => $validated['grade'],
            'address' => $validated['address'],
            'reg_code' => $validated['regCode'] ?? strtoupper(Str::random(8)),
            'parent_id' => $validated['parentId'] ?? null,
            'bus_id' => $validated['busId'] ?? null,
            'home_lat' => $validated['pickupLat'] ?? null,
            'home_lng' => $validated['pickupLng'] ?? null,
            'latitude' => $validated['pickupLat'] ?? null,
            'longitude' => $validated['pickupLng'] ?? null,
            'location_conformee' => $validated['locationConformee'] ?? false,
            'status' => 'waiting',
        ]);

        $this->syncParentMemberships($schoolId, [$student->parent_id]);

        if ($student->parent_id) {
            $auditLogger->log([
                'school_id' => $schoolId,
                'auditable' => $student,
                'action' => 'parent_child_linked',
                'severity' => 'info',
                'description' => "School administrator linked parent #{$student->parent_id} to student {$student->full_name}.",
                'new_values' => ['parent_id' => $student->parent_id],
            ]);
        }

        return response()->json([
            'message' => 'Student created.',
            'student' => $this->serializeStudent($student->fresh(['parent', 'bus'])),
        ], 201);
    }

    public function updateStudent(Request $request, Student $student, AuditLogger $auditLogger): JsonResponse
    {
        $schoolId = $this->tenantSchoolId($request);
        $validated = $this->validateStudent($request, $student);

        if (! $this->busHasCapacityForStudent($schoolId, $validated['busId'] ?? null, $student)) {
            return response()->json([
                'message' => 'Bus capacity would be exceeded.',
            ], 422);
        }

        $previousParentId = $student->parent_id;
        $student->update([
            'full_name' => $validated['name'],
            'grade' => $validated['grade'],
            'address' => $validated['address'],
            'reg_code' => $validated['regCode'] ?? $student->reg_code,
            'parent_id' => $validated['parentId'] ?? null,
            'bus_id' => $validated['busId'] ?? null,
            'home_lat' => $validated['pickupLat'] ?? null,
            'home_lng' => $validated['pickupLng'] ?? null,
            'latitude' => $validated['pickupLat'] ?? null,
            'longitude' => $validated['pickupLng'] ?? null,
            'location_conformee' => $validated['locationConformee'] ?? $student->location_conformee,
        ]);

        $this->syncParentMemberships($schoolId, [$previousParentId, $student->parent_id]);

        if ((int) $previousParentId !== (int) $student->parent_id) {
            $auditLogger->log([
                'school_id' => $schoolId,
                'auditable' => $student,
                'action' => $student->parent_id ? 'parent_child_linked' : 'parent_child_unlinked',
                'severity' => 'info',
                'description' => "Updated parent link for student {$student->full_name}.",
                'old_values' => ['parent_id' => $previousParentId],
                'new_values' => ['parent_id' => $student->parent_id],
            ]);
        }

        return response()->json([
            'message' => 'Student updated.',
            'student' => $this->serializeStudent($student->fresh(['parent', 'bus'])),
        ]);
    }

    public function destroyStudent(Request $request, Student $student): JsonResponse
    {
        $student->delete();
        $this->syncParentMemberships($this->tenantSchoolId($request), [$student->parent_id]);

        return response()->json(['message' => 'Student deleted.']);
    }

    public function bulkDestroyStudents(Request $request): JsonResponse
    {
        $schoolId = $this->tenantSchoolId($request);

        $validated = $request->validate([
            'studentIds' => ['required', 'array'],
            'studentIds.*' => ['integer', $this->tenantExists('students', $schoolId)],
        ]);

        $parentIds = Student::where('school_id', $schoolId)
            ->whereIn('id', $validated['studentIds'])->pluck('parent_id')->all();
        Student::where('school_id', $schoolId)->whereIn('id', $validated['studentIds'])->delete();
        $this->syncParentMemberships($schoolId, $parentIds);

        return response()->json(['message' => 'Students deleted.']);
    }

    public function importPreviewRows(Request $request): JsonResponse
    {
        $schoolId = $this->tenantSchoolId($request);

        $validated = $request->validate([
            'rows' => ['required', 'array', 'min:1'],
            'rows.*.name' => ['required', 'string', 'max:255'],
            'rows.*.grade' => ['nullable', 'string', 'max:255'],
            'rows.*.address' => ['required', 'string'],
            'rows.*.parentName' => ['required', 'string', 'max:255'],
            'rows.*.parentEmail' => ['required', 'email', 'max:255'],
            'rows.*.parentPhone' => ['nullable', 'string', 'max:40'],
            'rows.*.regCode' => ['nullable', 'string', 'max:100'],
        ]);

        $parentIds = DB::transaction(function () use ($validated, $schoolId): array {
            $affectedParentIds = [];

            foreach ($validated['rows'] as $row) {
                $requestedEmail = strtolower(trim($row['parentEmail']));
                $existingUser = User::withoutGlobalScope('school')
                    ->withTrashed()
                    ->where('email', $requestedEmail)
                    ->first();

                if ($existingUser && (int) $existingUser->school_id === $schoolId && ! $existingUser->trashed()) {
                    $parent = $existingUser;
                } else {
                    $email = $existingUser ? $this->uniquePreviewFallbackEmail($schoolId) : $requestedEmail;
                    $parent = User::create([
                        'school_id' => $schoolId,
                        'email' => $email,
                        'name' => $row['parentName'],
                        'phone' => $row['parentPhone'] ?? null,
                        'role' => 'parent',
                        'status' => 'active',
                        'password' => Str::password(12),
                    ]);
                }

                $affectedParentIds[] = (int) $parent->id;

                $regCode = $row['regCode'] ?? null;
                if (! $regCode || Student::withoutGlobalScope('school')->where('reg_code', $regCode)->exists()) {
                    do {
                        $regCode = strtoupper(Str::random(8));
                    } while (Student::withoutGlobalScope('school')->where('reg_code', $regCode)->exists());
                }

                Student::create([
                    'school_id' => $schoolId,
                    'full_name' => $row['name'],
                    'grade' => $row['grade'] ?? null,
                    'address' => $row['address'],
                    'reg_code' => $regCode,
                    'parent_id' => $parent->id,
                    'bus_id' => null,
                    'location_conformee' => false,
                    'status' => 'waiting',
                ]);
            }

            return $affectedParentIds;
        });

        $this->syncParentMemberships($schoolId, $parentIds);

        return response()->json(['message' => 'Preview import saved.']);
    }

    private function uniquePreviewFallbackEmail(int $schoolId): string
    {
        do {
            $candidate = 'preview-'.Str::lower(Str::random(8)).".school-{$schoolId}@parent.generated";
        } while (User::withoutGlobalScope('school')->withTrashed()->where('email', $candidate)->exists());

        return $candidate;
    }

    public function parseImportHeaders(Request $request): JsonResponse
    {
        $schoolId = $this->tenantSchoolId($request);

        $request->validate([
            'file' => ['required', 'mimes:xlsx,csv,xls', 'max:10240'],
        ]);

        // Store the file temporarily
        $path = $request->file('file')->store("temp/imports/{$schoolId}", 'local');

        // Extract headers using the lightweight HeadersOnlyImport
        $import = new HeadersOnlyImport;
        try {
            Excel::import($import, $path, 'local');
        } catch (\Throwable $exception) {
            Storage::disk('local')->delete($path);

            throw $exception;
        }

        return response()->json([
            'headers' => $import->getHeaders(),
            'temporary_file_path' => $path,
        ]);
    }

    public function finalizeImport(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'temporary_file_path' => ['required', 'string'],
            'mapping' => ['required', 'array'],
            'mapping.student_name' => ['required', 'string'],
            'mapping.parent_cin' => ['required', 'string'],
            'mapping.*' => ['nullable', 'string'],
        ]);

        $path = $validated['temporary_file_path'];
        $schoolId = $this->tenantSchoolId($request);
        $path = str_replace('\\', '/', $path);
        $expectedPrefix = "temp/imports/{$schoolId}/";

        if (! str_starts_with($path, $expectedPrefix) || str_contains($path, '..')) {
            return response()->json(['message' => 'Invalid temporary import path. Please re-upload.'], 422);
        }

        if (! Storage::disk('local')->exists($path)) {
            return response()->json(['message' => 'Temporary file not found. Please re-upload.'], 422);
        }

        $import = new StudentsImport($validated['mapping'], $schoolId);

        // Run the import with the user-defined mapping and school_id
        Excel::import(
            $import,
            $path,
            'local'
        );

        $this->syncParentMemberships($schoolId, $import->getAffectedParentIds());

        // Clean up the temporary file
        Storage::disk('local')->delete($path);

        return response()->json(['message' => 'Import completed successfully.']);
    }

    public function storeBus(Request $request): JsonResponse
    {
        $schoolId = $this->tenantSchoolId($request);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'routeName' => ['required', 'string', 'max:255'],
            'plateNumber' => ['required', 'string', 'max:255', 'unique:buses,plate_number'],
            'capacity' => ['nullable', 'integer', 'min:1'],
            'schoolName' => ['nullable', 'string', 'max:255'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'insuranceExpiresAt' => ['nullable', 'date'],
            'inspectionExpiresAt' => ['nullable', 'date'],
        ]);

        $bus = DB::transaction(function () use ($schoolId, $validated): ?Bus {
            $school = School::query()->lockForUpdate()->find($schoolId);

            if ($school && (int) $school->max_buses > 0) {
                $currentCount = Bus::query()->where('school_id', $schoolId)->count();
                if ($currentCount >= (int) $school->max_buses) {
                    return null;
                }
            }

            return Bus::create([
                'school_id' => $schoolId,
                'bus_name' => $validated['name'],
                'route_name' => $validated['routeName'],
                'plate_number' => $validated['plateNumber'],
                'capacity' => $validated['capacity'] ?? 24,
                'school_name' => $validated['schoolName'] ?? 'BusTracker',
                'latitude_actuelle' => $validated['latitude'] ?? null,
                'longitude_actuelle' => $validated['longitude'] ?? null,
                'insurance_expires_at' => $validated['insuranceExpiresAt'] ?? null,
                'inspection_expires_at' => $validated['inspectionExpiresAt'] ?? null,
                'trip_status' => 'idle',
            ]);
        });

        if (! $bus) {
            return response()->json([
                'message' => 'Bus quota reached for your current subscription plan. Please upgrade to add more buses.',
            ], 422);
        }

        return response()->json([
            'message' => 'Bus created.',
            'bus' => $this->serializeBus($bus->fresh(['driver', 'students'])),
        ], 201);
    }

    public function updateBus(Request $request, Bus $bus): JsonResponse
    {
        $schoolId = $this->tenantSchoolId($request);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'routeName' => ['required', 'string', 'max:255'],
            'plateNumber' => ['required', 'string', 'max:255', Rule::unique('buses', 'plate_number')->ignore($bus->id)],
            'capacity' => ['nullable', 'integer', 'min:1'],
            'driverId' => [
                'nullable',
                'integer',
                Rule::exists('users', 'id')->where(fn ($query) => $query
                    ->where('role', 'driver')
                    ->where('school_id', $schoolId)
                    ->where('status', 'active')),
            ],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'insuranceExpiresAt' => ['nullable', 'date'],
            'inspectionExpiresAt' => ['nullable', 'date'],
        ]);

        $previousDriverId = $bus->driver_id ? (int) $bus->driver_id : null;
        $nextDriverId = ! empty($validated['driverId']) ? (int) $validated['driverId'] : null;
        $nextCapacity = $validated['capacity'] ?? 24;

        $assignedStudentsCount = Student::query()
            ->where('school_id', $schoolId)
            ->where('bus_id', $bus->id)
            ->count();

        if ($nextCapacity < $assignedStudentsCount) {
            return response()->json([
                'message' => 'Bus capacity cannot be lower than assigned students.',
            ], 422);
        }

        DB::transaction(function () use ($validated, $bus, $schoolId, $nextCapacity) {
            $bus->update([
                'bus_name' => $validated['name'],
                'route_name' => $validated['routeName'],
                'plate_number' => $validated['plateNumber'],
                'capacity' => $nextCapacity,
                'latitude_actuelle' => $validated['latitude'] ?? null,
                'longitude_actuelle' => $validated['longitude'] ?? null,
                'insurance_expires_at' => $validated['insuranceExpiresAt'] ?? null,
                'inspection_expires_at' => $validated['inspectionExpiresAt'] ?? null,
            ]);

            $this->assignDriverToBus($bus, $validated['driverId'] ?? null, $schoolId);
        });

        User::query()
            ->where('school_id', $schoolId)
            ->whereIn('id', array_values(array_filter([$previousDriverId, $nextDriverId])))
            ->get()
            ->each(fn (User $driver) => $this->syncFirebaseMembership($driver->loadMissing('drivenBus')));

        return response()->json([
            'message' => 'Bus updated.',
            'bus' => $this->serializeBus($bus->fresh(['driver', 'students'])),
        ]);
    }

    public function assignStudents(Request $request): JsonResponse
    {
        $schoolId = $this->tenantSchoolId($request);

        $validated = $request->validate([
            'studentIds' => ['required', 'array', 'min:1'],
            'studentIds.*' => ['integer', $this->tenantExists('students', $schoolId)],
            'busId' => ['nullable', 'integer', $this->tenantExists('buses', $schoolId)],
        ]);

        $bus = ! empty($validated['busId']) ? Bus::where('school_id', $schoolId)->withCount('students')->findOrFail($validated['busId']) : null;
        $students = Student::query()->where('school_id', $schoolId)->whereIn('id', $validated['studentIds'])->get();

        if ($bus) {
            $additional = $students->filter(fn (Student $student) => $student->bus_id !== $bus->id)->count();
            if (($bus->students_count + $additional) > $bus->capacity) {
                return response()->json([
                    'message' => 'Bus capacity would be exceeded.',
                ], 422);
            }
        }

        Student::query()->where('school_id', $schoolId)->whereIn('id', $validated['studentIds'])->update([
            'bus_id' => $validated['busId'] ?? null,
        ]);

        $this->syncParentMemberships($schoolId, $students->pluck('parent_id')->all());

        return response()->json([
            'message' => 'Assignments updated.',
        ]);
    }

    public function destroyBus(Request $request, Bus $bus): JsonResponse
    {
        $schoolId = $this->tenantSchoolId($request);

        if ($this->hasActiveTrips($schoolId, [$bus->id])) {
            return response()->json([
                'message' => 'Cannot delete a bus with an active trip.',
            ], 422);
        }

        $parentIds = $bus->students()->pluck('parent_id')->all();
        $driverId = $bus->driver_id;
        DB::transaction(function () use ($bus, $schoolId) {
            Student::query()->where('school_id', $schoolId)->where('bus_id', $bus->id)->update(['bus_id' => null]);
            $bus->update(['driver_id' => null]);
            $bus->delete();
        });

        $this->syncParentMemberships($schoolId, $parentIds);
        $driver = User::where('school_id', $schoolId)->find($driverId);
        if ($driver) {
            $this->syncFirebaseMembership($driver);
        }

        return response()->json(['message' => 'Bus deleted.']);
    }

    public function bulkDestroyUsers(Request $request): JsonResponse
    {
        $schoolId = $this->tenantSchoolId($request);

        $validated = $request->validate([
            'userIds' => ['required', 'array'],
            'userIds.*' => ['integer', $this->tenantExists('users', $schoolId)],
        ]);

        $hasAdmin = User::query()
            ->where('school_id', $schoolId)
            ->whereIn('id', $validated['userIds'])
            ->whereIn('role', ['admin', 'super_admin'])
            ->exists();

        if ($hasAdmin) {
            return response()->json(['message' => 'School administrators cannot delete administrator accounts.'], 403);
        }

        if ($this->driverHasActiveTrip($schoolId, $validated['userIds'])) {
            return response()->json(['message' => 'Cannot delete a driver with an active trip in progress.'], 422);
        }

        $usersToDeactivate = collect();

        DB::transaction(function () use ($validated, $schoolId, &$usersToDeactivate) {
            $users = User::where('school_id', $schoolId)->whereIn('id', $validated['userIds'])->get();
            $usersToDeactivate = $users;

            foreach ($users as $user) {
                if ($user->role === 'driver') {
                    Bus::query()->where('school_id', $schoolId)->where('driver_id', $user->id)->update(['driver_id' => null]);
                } elseif ($user->role === 'parent') {
                    Student::query()->where('school_id', $schoolId)->where('parent_id', $user->id)->update(['parent_id' => null]);
                }
            }

            User::where('school_id', $schoolId)->whereIn('id', $validated['userIds'])->delete();
        });

        $usersToDeactivate->each(fn (User $user) => $this->syncFirebaseMembership($user, false));

        return response()->json(['message' => 'Users deleted.']);
    }

    public function bulkDestroyBuses(Request $request): JsonResponse
    {
        $schoolId = $this->tenantSchoolId($request);

        $validated = $request->validate([
            'busIds' => ['required', 'array'],
            'busIds.*' => ['integer', $this->tenantExists('buses', $schoolId)],
        ]);

        if ($this->hasActiveTrips($schoolId, $validated['busIds'])) {
            return response()->json([
                'message' => 'Cannot delete buses with active trips.',
            ], 422);
        }

        $parentIds = Student::where('school_id', $schoolId)
            ->whereIn('bus_id', $validated['busIds'])->pluck('parent_id')->all();
        $driverIds = Bus::where('school_id', $schoolId)
            ->whereIn('id', $validated['busIds'])->pluck('driver_id')->filter()->all();
        DB::transaction(function () use ($validated, $schoolId) {
            Student::query()->where('school_id', $schoolId)->whereIn('bus_id', $validated['busIds'])->update(['bus_id' => null]);
            Bus::where('school_id', $schoolId)->whereIn('id', $validated['busIds'])->update(['driver_id' => null]);
            Bus::where('school_id', $schoolId)->whereIn('id', $validated['busIds'])->delete();
        });

        $this->syncParentMemberships($schoolId, $parentIds);
        User::where('school_id', $schoolId)->whereIn('id', $driverIds)->get()
            ->each(fn (User $driver) => $this->syncFirebaseMembership($driver));

        return response()->json(['message' => 'Buses deleted.']);
    }

    private function validateStudent(Request $request, ?Student $student = null): array
    {
        $schoolId = $this->tenantSchoolId($request);

        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'grade' => ['nullable', 'string', 'max:255'],
            'address' => ['nullable', 'string'],
            'regCode' => [
                'nullable',
                'string',
                'max:100',
                Rule::unique('students', 'reg_code')->ignore($student?->id),
            ],
            'parentId' => [
                'nullable',
                'integer',
                Rule::exists('users', 'id')->where(fn ($query) => $query
                    ->where('role', 'parent')
                    ->where('school_id', $schoolId)
                    ->where('status', 'active')),
            ],
            'busId' => ['nullable', 'integer', $this->tenantExists('buses', $schoolId)],
            'pickupLat' => ['nullable', 'numeric', 'between:-90,90'],
            'pickupLng' => ['nullable', 'numeric', 'between:-180,180'],
            'locationConformee' => ['nullable', 'boolean'],
        ]);
    }

    private function driverHasActiveTrip(int $schoolId, array|int $driverIds): bool
    {
        $ids = is_array($driverIds) ? $driverIds : [$driverIds];

        return Trip::query()
            ->where('school_id', $schoolId)
            ->whereIn('driver_id', $ids)
            ->where('status', 'in_progress')
            ->exists();
    }

    private function tenantSchoolId(Request $request): int
    {
        return (int) $request->user()->school_id;
    }

    private function tenantExists(string $table, int $schoolId, string $column = 'id'): Exists
    {
        return Rule::exists($table, $column)->where(fn ($query) => $query->where('school_id', $schoolId));
    }

    private function hasActiveTrips(int $schoolId, array $busIds): bool
    {
        return Trip::query()
            ->where('school_id', $schoolId)
            ->whereIn('bus_id', $busIds)
            ->where('status', 'in_progress')
            ->exists();
    }

    private function busHasCapacityForStudent(int $schoolId, ?int $busId, ?Student $student = null): bool
    {
        if (! $busId) {
            return true;
        }

        $bus = Bus::query()
            ->where('school_id', $schoolId)
            ->where('id', $busId)
            ->withCount([
                'students as assigned_students_count' => function ($query) use ($student): void {
                    if ($student) {
                        $query->whereKeyNot($student->id);
                    }
                },
            ])
            ->firstOrFail();

        return $bus->assigned_students_count < $bus->capacity;
    }

    private function syncDriverBus(User $driver, ?int $busId, int $schoolId): void
    {
        Bus::query()->where('school_id', $schoolId)->where('driver_id', $driver->id)->update(['driver_id' => null]);

        if ($busId) {
            Bus::query()->where('school_id', $schoolId)->where('id', $busId)->update(['driver_id' => $driver->id]);
            Bus::query()->where('school_id', $schoolId)->where('driver_id', $driver->id)->where('id', '!=', $busId)->update(['driver_id' => null]);
        }
    }

    private function assignDriverToBus(Bus $bus, ?int $driverId, int $schoolId): void
    {
        if ($driverId) {
            Bus::query()->where('school_id', $schoolId)->where('driver_id', $driverId)->where('id', '!=', $bus->id)->update(['driver_id' => null]);
        }

        $bus->update(['driver_id' => $driverId]);
    }

    private function syncParentMemberships(int $schoolId, array $parentIds): void
    {
        User::where('school_id', $schoolId)->where('role', 'parent')
            ->whereIn('id', array_unique(array_filter($parentIds)))->get()
            ->each(fn (User $parent) => $this->syncFirebaseMembership($parent));
    }

    private function syncFirebaseMembership(User $user, ?bool $active = null): void
    {
        app(FirebaseMembershipSynchronizer::class)->enqueue($user, $user->school_id, $active);
    }

    private function serializeUser(User $user): array
    {
        $user->loadMissing(['drivenBus', 'children']);

        return [
            'id' => (string) $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'role' => $user->role,
            'status' => $user->status,
            'cin' => $user->cin,
            'licenseExpiresAt' => $user->license_expires_at?->toDateString(),
            'busId' => $user->drivenBus?->id ? (string) $user->drivenBus->id : '',
        ];
    }

    private function serializeDriver(User $user): array
    {
        $user->loadMissing('drivenBus');

        [$firstName, $lastName] = array_pad(explode(' ', $user->name, 2), 2, '');

        return [
            'name' => $user->name,
            'firstName' => $firstName,
            'lastName' => $lastName,
            'email' => $user->email,
            'phone' => $user->phone ?? '',
            'cin' => $user->cin ?? '',
            'licenseExpiresAt' => $user->license_expires_at?->toDateString(),
            'busId' => $user->drivenBus?->id ? (string) $user->drivenBus->id : '',
            'licensePlate' => $user->drivenBus?->plate_number ?? '',
            'status' => $user->status,
        ];
    }

    private function serializeParent(User $user): array
    {
        $user->loadMissing('children');

        return [
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone ?? '',
            'childIds' => $user->children->map(fn (Student $student) => (string) $student->id)->values()->all(),
            'status' => $user->status,
        ];
    }

    private function serializeStudent(Student $student): array
    {
        $student->loadMissing(['parent', 'bus']);

        return [
            'name' => $student->full_name,
            'grade' => $student->grade,
            'address' => $this->normalizeStudentAddress($student->address),
            'regCode' => $student->reg_code,
            'parentId' => $student->parent_id ? (string) $student->parent_id : '',
            'parentName' => $student->parent?->name ?? '',
            'parentEmail' => $student->parent?->email ?? '',
            'parentPhone' => $student->parent?->phone ?? '',
            'busId' => $student->bus_id ? (string) $student->bus_id : '',
            'status' => $student->status,
            'locationConformee' => (bool) $student->location_conformee,
            'homeLocation' => ($student->latitude !== null && $student->longitude !== null)
                ? ['lat' => (float) $student->latitude, 'lng' => (float) $student->longitude]
                : null,
        ];
    }

    private function normalizeStudentAddress(?string $address): ?string
    {
        if ($address === null) {
            return null;
        }

        return strcasecmp($address, 'unknown') === 0 ? null : $address;
    }

    private function serializeBus(Bus $bus): array
    {
        $bus->loadMissing(['driver', 'activeTrip']);
        $isActive = in_array($bus->trip_status, Trip::ACTIVE_STATUSES, true);
        $isStale = $isActive && (
            ! $bus->last_location_received_at
            || $bus->last_location_received_at->lt(now()->subSeconds(60))
        );

        $openHandover = $bus->activeTrip
            ? TripHandover::query()
                ->where('school_id', $bus->school_id)
                ->where('trip_id', $bus->activeTrip->id)
                ->whereIn('status', TripHandover::OPEN_STATUSES)
                ->with('toDriver:id,name')
                ->latest('id')
                ->first()
            : null;

        return [
            'name' => $bus->bus_name,
            'routeName' => $bus->route_name,
            'driverName' => $bus->driver?->name ?? '',
            'driverEmail' => $bus->driver?->email ?? '',
            'plateNumber' => $bus->plate_number,
            'capacity' => $bus->capacity,
            'schoolName' => $bus->school_name,
            'tripStatus' => $bus->trip_status,
            'activeTripId' => $bus->activeTrip?->id ? (string) $bus->activeTrip->id : null,
            'activeHandover' => $openHandover ? [
                'id' => (string) $openHandover->id,
                'status' => $openHandover->status,
                'toDriverName' => $openHandover->toDriver?->name ?? '',
                'reason' => $openHandover->reason,
                'expectedMountedCount' => (int) $openHandover->expected_mounted_count,
                'unaccountedStudentIds' => array_map('strval', $openHandover->unaccounted_student_ids ?? []),
            ] : null,
            'incidentReason' => $bus->activeTrip?->incident_reason,
            'incidentSeverity' => $bus->activeTrip?->incident_severity,
            'incidentReportedAt' => $bus->activeTrip?->incident_reported_at?->toISOString(),
            'insuranceExpiresAt' => $bus->insurance_expires_at?->toDateString(),
            'inspectionExpiresAt' => $bus->inspection_expires_at?->toDateString(),
            'driverLicenseExpiresAt' => $bus->driver?->license_expires_at?->toDateString(),
            'lastLocationCapturedAt' => $bus->last_location_captured_at?->toISOString(),
            'lastLocationReceivedAt' => $bus->last_location_received_at?->toISOString(),
            'isLocationStale' => $isStale,
            'location' => ($bus->latitude_actuelle !== null && $bus->longitude_actuelle !== null)
                ? ['lat' => (float) $bus->latitude_actuelle, 'lng' => (float) $bus->longitude_actuelle]
                : null,
        ];
    }

    private function serializeNotifications(int $schoolId, int $userId): array
    {
        return Notification::query()
            ->where('school_id', $schoolId)
            ->where('recipient_user_id', $userId)
            ->latest()
            ->take(20)
            ->get()
            ->map(fn (Notification $notification) => [
                'id' => (string) $notification->id,
                'title' => $notification->title,
                'message' => $notification->message,
                'type' => $notification->type,
                'studentName' => $notification->payload['studentName'] ?? null,
                'busName' => $notification->payload['busName'] ?? null,
                'read' => $notification->read_at !== null,
                'createdAt' => optional($notification->date_envoi ?? $notification->created_at)->toIso8601String(),
            ])
            ->all();
    }

    public function schoolSettings(Request $request): JsonResponse
    {
        $school = School::query()->findOrFail($this->tenantSchoolId($request));

        return response()->json([
            'settings' => $this->serializeSchoolSettings($school),
        ]);
    }

    public function updateSchoolSettings(Request $request, AuditLogger $auditLogger): JsonResponse
    {
        $school = School::query()->findOrFail($this->tenantSchoolId($request));

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'logoPath' => ['nullable', 'string', 'max:255'],
            'primaryColor' => ['nullable', 'string', 'max:20'],
            'address' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:40'],
            'email' => ['nullable', 'email', 'max:255'],
            'schoolHours' => ['nullable', 'string', 'max:120'],
            'holidays' => ['nullable', 'string', 'max:1000'],
        ]);

        $fields = ['name', 'logo_path', 'primary_color', 'address', 'phone', 'email', 'school_hours', 'holidays'];
        $before = $school->only($fields);

        $school->update([
            'name' => $validated['name'],
            'logo_path' => $validated['logoPath'] ?? $school->logo_path,
            'primary_color' => $validated['primaryColor'] ?? $school->primary_color,
            'address' => $validated['address'] ?? null,
            'phone' => $validated['phone'] ?? null,
            'email' => isset($validated['email']) ? strtolower($validated['email']) : null,
            'school_hours' => $validated['schoolHours'] ?? null,
            'holidays' => $validated['holidays'] ?? null,
        ]);

        $fresh = $school->fresh();
        $auditLogger->log([
            'action' => 'school_settings_updated',
            'severity' => 'info',
            'description' => 'School administrator updated school profile settings.',
            'auditable' => $fresh,
            'school_id' => $fresh->id,
            'old_values' => $before,
            'new_values' => $fresh->only($fields),
        ]);

        return response()->json([
            'message' => 'School settings updated.',
            'settings' => $this->serializeSchoolSettings($fresh),
        ]);
    }

    public function exportStudents(Request $request, AuditLogger $auditLogger): Response
    {
        $schoolId = $this->tenantSchoolId($request);
        $students = Student::query()
            ->where('school_id', $schoolId)
            ->with(['parent', 'bus'])
            ->orderBy('full_name')
            ->get();

        $auditLogger->log([
            'action' => 'students_exported',
            'severity' => 'warning',
            'description' => 'School administrator exported student records as CSV.',
            'school_id' => $schoolId,
            'new_values' => ['exported_count' => $students->count()],
        ]);

        $escapeCsv = static function (?string $value): string {
            $str = (string) ($value ?? '');
            if ($str !== '' && in_array($str[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
                $str = "'".$str;
            }

            return '"'.str_replace('"', '""', $str).'"';
        };

        $lines = [implode(',', ['id', 'full_name', 'grade', 'address', 'reg_code', 'status', 'bus_name', 'parent_name', 'parent_email', 'parent_phone'])];
        foreach ($students as $student) {
            $lines[] = implode(',', [
                $escapeCsv((string) $student->id),
                $escapeCsv($student->full_name),
                $escapeCsv($student->grade),
                $escapeCsv($student->address),
                $escapeCsv($student->reg_code),
                $escapeCsv($student->status),
                $escapeCsv($student->bus?->bus_name),
                $escapeCsv($student->parent?->name),
                $escapeCsv($student->parent?->email),
                $escapeCsv($student->parent?->phone),
            ]);
        }

        $filename = "students-school-{$schoolId}-".now()->format('Ymd-His').'.csv';

        return response(implode("\r\n", $lines), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ]);
    }

    public function reports(Request $request): JsonResponse
    {
        $schoolId = $this->tenantSchoolId($request);

        $studentsByStatus = Student::query()
            ->where('school_id', $schoolId)
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->all();

        $buses = Bus::query()
            ->where('school_id', $schoolId)
            ->withCount('students')
            ->orderBy('bus_name')
            ->get();

        $recentTrips = Trip::query()
            ->where('school_id', $schoolId)
            ->with(['bus', 'driver'])
            ->latest('id')
            ->take(20)
            ->get();

        $tripIds = $recentTrips->pluck('id')->all();
        $presenceSummary = empty($tripIds)
            ? collect()
            : Presence::query()
                ->where('school_id', $schoolId)
                ->whereIn('trip_id', $tripIds)
                ->selectRaw('trip_id, status, COUNT(*) as total')
                ->groupBy('trip_id', 'status')
                ->get()
                ->groupBy('trip_id');

        $totalTrips = Trip::query()->where('school_id', $schoolId)->count();
        $completedTrips = Trip::query()->where('school_id', $schoolId)->where('status', 'completed')->count();
        $activeTripsCount = Trip::query()->where('school_id', $schoolId)->where('status', 'in_progress')->count();

        $recentNotifications = Notification::query()
            ->where('school_id', $schoolId)
            ->latest()
            ->take(20)
            ->get()
            ->map(fn (Notification $n) => [
                'id' => (string) $n->id,
                'title' => $n->title,
                'message' => $n->message,
                'type' => $n->type,
                'studentName' => $n->payload['studentName'] ?? null,
                'busName' => $n->payload['busName'] ?? null,
                'createdAt' => optional($n->date_envoi ?? $n->created_at)->toIso8601String(),
            ])
            ->all();

        return response()->json([
            'summary' => [
                'totalStudents' => array_sum(array_map('intval', $studentsByStatus)),
                'totalBuses' => $buses->count(),
                'totalDrivers' => User::query()->where('school_id', $schoolId)->where('role', 'driver')->count(),
                'totalParents' => User::query()->where('school_id', $schoolId)->where('role', 'parent')->count(),
                'totalTrips' => $totalTrips,
                'completedTrips' => $completedTrips,
                'activeTrips' => $activeTripsCount,
                'studentStatuses' => [
                    'waiting' => (int) ($studentsByStatus['waiting'] ?? 0),
                    'ready' => (int) ($studentsByStatus['ready'] ?? 0),
                    'mounted' => (int) ($studentsByStatus['mounted'] ?? 0),
                    'in_bus' => (int) ($studentsByStatus['in_bus'] ?? 0),
                    'absent' => (int) ($studentsByStatus['absent'] ?? 0),
                    'dropped' => (int) ($studentsByStatus['dropped'] ?? 0),
                ],
            ],
            'busUtilization' => $buses->map(fn (Bus $bus) => [
                'id' => (string) $bus->id,
                'name' => $bus->bus_name,
                'routeName' => $bus->route_name,
                'capacity' => (int) $bus->capacity,
                'assignedStudents' => (int) $bus->students_count,
            ])->all(),
            'recentTrips' => $recentTrips->map(function (Trip $trip) use ($presenceSummary): array {
                $counts = ($presenceSummary->get($trip->id) ?? collect())->pluck('total', 'status');
                $durationMin = ($trip->started_at && $trip->completed_at)
                    ? max(1, (int) round($trip->started_at->diffInMinutes($trip->completed_at)))
                    : null;

                return [
                    'id' => (string) $trip->id,
                    'busName' => $trip->bus?->bus_name ?? '-',
                    'driverName' => $trip->driver?->name ?? '-',
                    'type' => $trip->type,
                    'status' => $trip->status,
                    'tripDate' => optional($trip->trip_date)->toDateString(),
                    'startedAt' => optional($trip->started_at)->toIso8601String(),
                    'completedAt' => optional($trip->completed_at)->toIso8601String(),
                    'durationMinutes' => $durationMin,
                    'mountedCount' => (int) ($counts['mounted'] ?? 0) + (int) ($counts['in_bus'] ?? 0),
                    'droppedCount' => (int) ($counts['dropped'] ?? 0),
                    'absentCount' => (int) ($counts['absent'] ?? 0),
                ];
            })->all(),
            'recentNotifications' => $recentNotifications,
        ]);
    }

    public function auditLogs(Request $request): JsonResponse
    {
        $schoolId = $this->tenantSchoolId($request);
        $perPage = min(50, max(1, (int) $request->integer('per_page', 20)));

        $query = AuditLog::query()
            ->where('school_id', $schoolId)
            ->with('user:id,name,email,role')
            ->latest('id');

        if ($request->filled('severity')) {
            $query->where('severity', (string) $request->string('severity'));
        }

        if ($request->filled('action')) {
            $query->where('action', (string) $request->string('action'));
        }

        $logs = $query->paginate($perPage);

        return response()->json([
            'logs' => collect($logs->items())->map(fn (AuditLog $log) => [
                'id' => (string) $log->id,
                'action' => $log->action,
                'severity' => $log->severity,
                'description' => $log->description,
                'actorName' => $log->user?->name ?? 'System',
                'actorRole' => $log->user?->role ?? 'system',
                'createdAt' => optional($log->created_at)->toIso8601String(),
            ])->all(),
            'meta' => [
                'currentPage' => $logs->currentPage(),
                'lastPage' => $logs->lastPage(),
                'total' => $logs->total(),
            ],
        ]);
    }

    private function serializeSchoolSettings(School $school): array
    {
        return [
            'id' => (string) $school->id,
            'name' => $school->name,
            'subdomain' => $school->subdomain,
            'logoPath' => $school->logo_path,
            'primaryColor' => $school->primary_color,
            'address' => $school->address,
            'phone' => $school->phone,
            'email' => $school->email,
            'schoolHours' => $school->school_hours,
            'holidays' => $school->holidays,
            'maxBuses' => (int) $school->max_buses,
            'subscriptionStatus' => $school->subscription_status ?? 'inactive',
        ];
    }
}
