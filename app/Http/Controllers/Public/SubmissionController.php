<?php

namespace App\Http\Controllers\Public;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

/**
 * Dépôt public : branché en W3 (PR-06). Conservé pour que les routes du socle compilent.
 */
class SubmissionController extends Controller
{
    public function store(): JsonResponse
    {
        return response()->json([
            'code' => 'NOT_IMPLEMENTED',
            'wave' => 'W3',
            'message' => 'Le dépôt public sera branché en W3.',
        ], 501);
    }
}
