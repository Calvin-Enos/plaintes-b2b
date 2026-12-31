<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AuditChainService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class AuditController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('view-audit');

        return $this->pending();
    }

    public function verify(Request $request, AuditChainService $audit): JsonResponse
    {
        Gate::authorize('view-audit');

        return response()->json($audit->verify());
    }

    private function pending(): JsonResponse
    {
        return response()->json([
            'code' => 'NOT_IMPLEMENTED',
            'wave' => 'W3',
        ], 501);
    }
}
