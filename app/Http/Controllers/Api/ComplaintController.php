<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Complaint;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class ComplaintController extends Controller
{
    public function index(): JsonResponse
    {
        Gate::authorize('viewAny', Complaint::class);

        $rows = Complaint::query()
            ->orderByDesc('created_at')
            ->get(['id', 'reference', 'status', 'urgency', 'assigned_to', 'title']);

        return response()->json(['data' => $rows]);
    }

    public function show(string $id): JsonResponse
    {
        $complaint = Complaint::query()->find($id);
        if ($complaint === null) {
            abort(404);
        }

        if (Gate::denies('view', $complaint)) {
            abort(404);
        }

        return response()->json(['data' => $complaint]);
    }

    public function transition(Request $request, string $id): JsonResponse
    {
        $complaint = Complaint::query()->find($id);
        if ($complaint === null) {
            abort(404);
        }

        if (Gate::denies('view', $complaint)) {
            abort(404);
        }

        $to = (string) $request->input('to', '');
        if ($to === 'resolved') {
            Gate::authorize('markResolved', $complaint);
        } else {
            Gate::authorize('transition', $complaint);
        }

        $allowed = DB::selectOne(
            'SELECT 1 AS ok FROM app.workflow_transitions WHERE kind = ? AND from_status = ? AND to_status = ? AND ?::text = ANY (allowed_roles)',
            ['complaint', (string) $complaint->status, $to, (string) $request->user()->role]
        );

        if ($allowed === null) {
            return response()->json(['code' => 'WORKFLOW_TRANSITION_FORBIDDEN'], 403);
        }

        $complaint->status = $to;
        $complaint->save();

        return response()->json(['data' => $complaint->fresh()]);
    }
}
