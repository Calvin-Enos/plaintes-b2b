<?php

namespace App\Http\Controllers\Public;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

/**
 * Suivi plaignant : branché en W3 (PR-06). Contestation ON, PIN OFF restent les défauts V1.
 */
class TrackingController extends Controller
{
    public function session(): JsonResponse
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

    private function pending(): JsonResponse
    {
        return response()->json([
            'code' => 'NOT_IMPLEMENTED',
            'wave' => 'W3',
            'message' => 'Le suivi plaignant sera branché en W3.',
        ], 501);
    }
}
