<?php

namespace Pterodactyl\BlueprintFramework\Extensions\smartcrashloganalyzer;

use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Http\Controllers\Controller;

class CrashAnalyzerController extends Controller
{
    /**
     * Verifies that the authenticated user owns or is a subuser of the target server.
     */
    private function authorizeServerAccess(Request $request, string $uuid): object
    {
        $user = $request->user();
        if (!$user) {
            abort(401, 'Unauthenticated.');
        }

        $server = DB::table('servers')->where('uuid', $uuid)->first();
        if (!$server) {
            abort(404, 'Server not found.');
        }

        if ($user->root_admin || (int) $server->owner_id === (int) $user->id) {
            return $server;
        }

        $isSubuser = DB::table('subusers')
            ->where('server_id', $server->id)
            ->where('user_id', $user->id)
            ->exists();

        if (!$isSubuser) {
            abort(403, 'You do not have permission to access this server.');
        }

        return $server;
    }

    /**
     * Retrieves recent crash reports for a specific server.
     */
    public function reports(Request $request, string $uuid): JsonResponse
    {
        $server = $this->authorizeServerAccess($request, $uuid);

        $reports = DB::table('crash_analyzer_reports')
            ->where('server_id', $server->id)
            ->orderBy('created_at', 'desc')
            ->limit(15)
            ->get()
            ->map(function ($row) {
                $row->suggestions = json_decode($row->suggestions ?? '[]', true) ?: [];
                return $row;
            });

        return response()->json([
            'data' => $reports,
        ]);
    }

    /**
     * Scans submitted log content and stores a diagnosis report if a crash pattern matches.
     */
    public function analyze(Request $request, string $uuid): JsonResponse
    {
        $server = $this->authorizeServerAccess($request, $uuid);

        $validated = $request->validate([
            'log_content' => ['required', 'string', 'max:250000'],
            'source' => ['nullable', 'string', 'max:50'],
        ]);

        $result = LogAnalyzerService::analyze($validated['log_content']);

        if (!$result['detected']) {
            return response()->json([
                'detected' => false,
                'message' => 'No crash indicators or fatal errors were detected in the scanned logs.',
            ]);
        }

        $now = Carbon::now();

        // Deduplication: if the same rule was already logged within the last 2 minutes and is unresolved, update it
        $recentDuplicate = DB::table('crash_analyzer_reports')
            ->where('server_id', $server->id)
            ->where('rule_key', $result['rule_key'])
            ->where('is_resolved', false)
            ->where('created_at', '>=', $now->copy()->subMinutes(2))
            ->first();

        if ($recentDuplicate) {
            DB::table('crash_analyzer_reports')
                ->where('id', $recentDuplicate->id)
                ->update([
                    'matched_log' => $result['matched_log'],
                    'updated_at' => $now,
                ]);
            $reportId = $recentDuplicate->id;
        } else {
            $reportId = DB::table('crash_analyzer_reports')->insertGetId([
                'server_id' => $server->id,
                'triggered_by' => $request->user()->id,
                'rule_key' => $result['rule_key'],
                'severity' => $result['severity'],
                'title' => $result['title'],
                'summary' => $result['summary'],
                'matched_log' => $result['matched_log'],
                'suggestions' => json_encode($result['suggestions']),
                'is_resolved' => false,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $report = DB::table('crash_analyzer_reports')->where('id', $reportId)->first();
        $report->suggestions = json_decode($report->suggestions ?? '[]', true) ?: [];

        return response()->json([
            'detected' => true,
            'data' => $report,
        ]);
    }

    /**
     * Marks an active crash report as resolved.
     */
    public function resolve(Request $request, string $uuid, int $id): JsonResponse
    {
        $server = $this->authorizeServerAccess($request, $uuid);

        $updated = DB::table('crash_analyzer_reports')
            ->where('id', $id)
            ->where('server_id', $server->id)
            ->update([
                'is_resolved' => true,
                'updated_at' => Carbon::now(),
            ]);

        if (!$updated) {
            return response()->json(['error' => 'Report not found.'], 404);
        }

        return response()->json(['success' => true]);
    }

    /**
     * Clears all crash report history for a specific server.
     */
    public function clearHistory(Request $request, string $uuid): JsonResponse
    {
        $server = $this->authorizeServerAccess($request, $uuid);

        DB::table('crash_analyzer_reports')
            ->where('server_id', $server->id)
            ->delete();

        return response()->json(['success' => true]);
    }

    /**
     * Global panel crash statistics for the Admin Extension page.
     */
    public function adminStats(Request $request): JsonResponse
    {
        if (!$request->user() || !$request->user()->root_admin) {
            abort(403, 'Forbidden.');
        }

        $total = DB::table('crash_analyzer_reports')->count();
        $unresolved = DB::table('crash_analyzer_reports')->where('is_resolved', false)->count();
        $topCauses = DB::table('crash_analyzer_reports')
            ->select('title', DB::raw('COUNT(*) as total'))
            ->groupBy('title')
            ->orderByDesc('total')
            ->limit(5)
            ->get();

        return response()->json([
            'data' => [
                'total_reports' => $total,
                'unresolved_reports' => $unresolved,
                'top_causes' => $topCauses,
            ],
        ]);
    }
}