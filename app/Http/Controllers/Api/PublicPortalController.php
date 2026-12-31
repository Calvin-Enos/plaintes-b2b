<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

class PublicPortalController extends Controller
{
    public function show(): JsonResponse
    {
        return $this->pending();
    }

    public function store(): JsonResponse
    {
        return $this->pending();
    }

    private function pending(): JsonResponse
    {
        return response()->json([
            'code' => 'NOT_IMPLEMENTED',
            'wave' => 'W3',
        ], 501);
    }
}
