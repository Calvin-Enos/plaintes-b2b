<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

class TrackingController extends Controller
{
    public function session(): JsonResponse
    {
        return $this->pending();
    }

    public function show(): JsonResponse
    {
        return $this->pending();
    }

    public function receipt(): JsonResponse
    {
        return $this->pending();
    }

    public function message(): JsonResponse
    {
        return $this->pending();
    }

    public function confirm(): JsonResponse
    {
        return $this->pending();
    }

    public function contest(): JsonResponse
    {
        return $this->pending();
    }

    public function rating(): JsonResponse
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
