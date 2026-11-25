<?php

namespace App\Http\Controllers;

use App\Services\BillingService;
use App\Services\SalesReportService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

/**
 * Owner "Sales Intelligence" report — actionable analytics over a chosen date
 * range (Today / This week / This month / Custom), with drilldowns and export.
 * (Phase 1: #1–#4. At-risk engine and the AI analyst come in Phases 2–3.)
 */
class ReportController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth');
    }

    public function index(Request $request, SalesReportService $service)
    {
        // Same premium gate as the old report page.
        if (!$this->reportsAllowed()) {
            return view('message.report-upgrade-required', [
                'feature'       => 'Sales Reports & Analytics',
                'current_plan'  => $this->planName(),
                'required_plan' => 'premium',
            ]);
        }

        $business = Auth::user()->business;
        abort_if(!$business, 403, 'No business for this account.');

        [$from, $to, $rangeKey, $rangeLabel] = $this->resolveRange($request);

        $summary = $service->summary($business->id, $business->user_id ?? Auth::id(), $from, $to);

        return view('reports.index', [
            'summary'     => $summary,
            'rangeKey'    => $rangeKey,
            'rangeLabel'  => $rangeLabel,
            'from'        => $from->toDateString(),
            'to'          => $to->toDateString(),
            'bands'       => SalesReportService::BANDS,
        ]);
    }

    /**
     * Drilldown list for a score band or a funnel/other status group (AJAX).
     */
    public function drilldown(Request $request, SalesReportService $service)
    {
        if (!$this->reportsAllowed()) {
            return response()->json(['success' => false, 'message' => 'Not available on your plan.'], 403);
        }

        $business = Auth::user()->business;
        abort_if(!$business, 403);

        $type = $request->query('type');  // 'band' | 'status'
        $key  = $request->query('key');

        $leads = $type === 'band'
            ? $service->leadsByScoreBand($business->id, (string) $key)
            : $service->leadsByStatusGroup($business->id, (string) $key);

        return response()->json([
            'success' => true,
            'title'   => ($type === 'band' ? 'Score: ' : '') . $key,
            'leads'   => $leads,
        ]);
    }

    /**
     * Export the current open pipeline as CSV.
     */
    public function export(SalesReportService $service)
    {
        if (!$this->reportsAllowed()) {
            abort(403);
        }

        $business = Auth::user()->business;
        abort_if(!$business, 403);

        $rows = $service->pipelineCsv($business->id);
        $filename = 'pipeline-' . now()->format('Y-m-d') . '.csv';

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            foreach ($rows as $row) {
                fputcsv($out, $row);
            }
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv']);
    }

    // ---------------------------------------------------------------------

    /**
     * Resolve the requested date range.
     * @return array{0:Carbon,1:Carbon,2:string,3:string}
     */
    private function resolveRange(Request $request): array
    {
        $key = $request->query('range', 'week');
        $now = Carbon::now();

        switch ($key) {
            case 'today':
                return [$now->copy()->startOfDay(), $now->copy()->endOfDay(), 'today', 'Today'];
            case 'month':
                return [$now->copy()->startOfMonth(), $now->copy()->endOfDay(), 'month', 'This month'];
            case 'custom':
                try {
                    $from = Carbon::parse($request->query('from'))->startOfDay();
                    $to   = Carbon::parse($request->query('to'))->endOfDay();
                    if ($to->lessThan($from)) { [$from, $to] = [$to->copy()->startOfDay(), $from->copy()->endOfDay()]; }
                    return [$from, $to, 'custom', $from->format('M j') . ' – ' . $to->format('M j, Y')];
                } catch (\Throwable $e) {
                    // fall through to week on a bad date
                }
                // no break
            case 'week':
            default:
                return [$now->copy()->startOfWeek(), $now->copy()->endOfDay(), 'week', 'This week'];
        }
    }

    private function reportsAllowed(): bool
    {
        try {
            $customerId = Auth::user()->customer_id ?? Auth::id();
            $status = BillingService::getCachedStatus($customerId);
            return (bool) ($status['permissions']['sales_reports'] ?? false);
        } catch (\Throwable $e) {
            // Never hard-fail the page on a billing lookup error — show the report.
            return true;
        }
    }

    private function planName(): string
    {
        try {
            $customerId = Auth::user()->customer_id ?? Auth::id();
            $status = BillingService::getCachedStatus($customerId);
            return $status['subscription']['plan'] ?? 'trial';
        } catch (\Throwable $e) {
            return 'trial';
        }
    }
}
