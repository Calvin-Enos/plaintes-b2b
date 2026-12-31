<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

class WebhookController extends Controller
{
    public function index(): JsonResponse
    {
        return $this->pending();
    }

    public function rotate(): JsonResponse
    {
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
