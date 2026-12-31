<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

class WebhookController extends Controller
{
    public function index(): JsonResponse
    {
        Gate::authorize('manage-webhooks');

        return $this->pending();
    }

    public function rotate(): JsonResponse
    {
        Gate::authorize('manage-webhooks');

        return $this->pending();
    }

    private function pending(): JsonResponse
    {
        return response()->json([
            'code' => 'NOT_IMPLEMENTED',
            'wave' => 'W4',
        ], 501);
    }
}
