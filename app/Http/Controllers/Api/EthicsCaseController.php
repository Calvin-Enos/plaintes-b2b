<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\EthicsCase;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

class EthicsCaseController extends Controller
{
    public function index(): JsonResponse
    {
        Gate::authorize('viewAny', EthicsCase::class);

        $rows = EthicsCase::query()
            ->orderByDesc('created_at')
            ->get(['id', 'reference', 'status', 'severity', 'submission_mode']);

        return response()->json(['data' => $rows]);
    }

    public function show(string $id): JsonResponse
    {
        Gate::authorize('viewAny', EthicsCase::class);

        $case = EthicsCase::query()->find($id);
        if ($case === null) {
            abort(404);
        }

        Gate::authorize('view', $case);

        return response()->json([
            'data' => [
                'id' => $case->id,
                'reference' => $case->reference,
                'status' => $case->status,
                'severity' => $case->severity,
                'submission_mode' => $case->submission_mode,
            ],
        ]);
    }
}
