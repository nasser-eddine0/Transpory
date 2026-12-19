<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Http\Requests\SuperAdmin\ListDemoRequests;
use App\Http\Requests\SuperAdmin\UpdateDemoRequestStatus;
use App\Models\DemoRequest;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class ManagedDemoRequestController extends Controller
{
    public function index(ListDemoRequests $request): JsonResponse
    {
        $filters = $request->validated();
        $query = DemoRequest::query()
            ->when($filters['search'] ?? null, function ($query, string $search): void {
                $query->where(function ($query) use ($search): void {
                    $query->where('school_name', 'like', '%'.$search.'%')
                        ->orWhere('city', 'like', '%'.$search.'%')
                        ->orWhere('email', 'like', '%'.$search.'%');
                });
            })
            ->when($filters['status'] ?? null, fn ($query, string $status) => $query->where('status', $status))
            ->when($filters['city'] ?? null, fn ($query, string $city) => $query->where('city', $city))
            ->when($filters['date_from'] ?? null, fn ($query, string $date) => $query->where('created_at', '>=', Carbon::parse($date)->startOfDay()))
            ->when($filters['date_to'] ?? null, fn ($query, string $date) => $query->where('created_at', '<=', Carbon::parse($date)->endOfDay()))
            ->orderByDesc('created_at')->orderByDesc('id');

        return response()->json($query->paginate($filters['per_page'] ?? 20));
    }

    public function show(DemoRequest $demoRequest): JsonResponse
    {
        return response()->json(['data' => $demoRequest]);
    }

    public function updateStatus(UpdateDemoRequestStatus $request, DemoRequest $demoRequest, AuditLogger $auditLogger): JsonResponse
    {
        $newStatus = $request->validated('status');
        $oldStatus = $demoRequest->status;

        if ($newStatus !== $oldStatus) {
            DB::transaction(function () use ($demoRequest, $newStatus, $oldStatus, $auditLogger): void {
                $demoRequest->update(['status' => $newStatus]);
                $auditLogger->log([
                    'action' => 'demo_request_status_updated',
                    'severity' => 'info',
                    'description' => 'Demo request status updated.',
                    'auditable' => $demoRequest,
                    'old_values' => ['status' => $oldStatus],
                    'new_values' => ['status' => $newStatus],
                ]);
            });
        }

        return response()->json(['data' => $demoRequest->fresh()]);
    }
}
