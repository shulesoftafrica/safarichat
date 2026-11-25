<?php

namespace App\Services;

use App\Models\Lead;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Owner-facing sales analytics. Everything the Reports page, its drilldowns and
 * exports show is computed here, for one business over a chosen date range, so
 * the numbers are consistent wherever they appear.
 *
 * Range vs snapshot:
 *   - Activity numbers (new leads, messages, conversations, appointments, wins)
 *     are counted within [from, to].
 *   - Pipeline shape (score bands, status funnel) is the CURRENT state of the
 *     pipeline — "where my leads stand now" — not range-bound.
 */
class SalesReportService
{
    // Lead statuses that are no longer live pipeline.
    private const TERMINAL = ['LOST', 'DO_NOT_CONTACT', 'CHURNED'];
    private const WON      = ['CONVERTED', 'CLOSED'];

    /** Score bands (label => [min, max]). */
    public const BANDS = [
        'hot'  => ['label' => 'Hot',  'min' => 80, 'max' => 100, 'color' => '#16a34a'],
        'warm' => ['label' => 'Warm', 'min' => 50, 'max' => 79,  'color' => '#d97706'],
        'cool' => ['label' => 'Cool', 'min' => 20, 'max' => 49,  'color' => '#2563eb'],
        'cold' => ['label' => 'Cold', 'min' => 0,  'max' => 19,  'color' => '#6b7280'],
    ];

    /** Funnel stages (display stage => real lead statuses). */
    public const FUNNEL = [
        'New'         => ['NEW', 'OUTREACHED'],
        'Engaged'     => ['REPLIED', 'ENGAGED'],
        'Qualified'   => ['QUALIFIED', 'PITCHED', 'DEMO_SCHEDULED'],
        'Negotiating' => ['PROPOSAL_SENT', 'NEGOTIATING'],
        'Won'         => ['CONVERTED', 'CLOSED'],
    ];

    /** Other buckets shown beside the funnel. */
    public const OTHER = [
        'Lost'           => ['LOST'],
        'Churned'        => ['CHURNED'],
        'Do not contact' => ['DO_NOT_CONTACT'],
        'Handed off'     => ['HANDED_OFF'],
        'Needs attention'=> ['NEEDS_ATTENTION'],
    ];

    /**
     * Everything the report page needs for a business over a date range.
     */
    public function summary(int $businessId, int $ownerId, Carbon $from, Carbon $to): array
    {
        return [
            'kpis'         => $this->kpis($businessId, $ownerId, $from, $to),
            'ai_vs_sales'  => $this->aiVsSales($businessId, $ownerId, $from, $to),
            'score_bands'  => $this->scoreBands($businessId),
            'status_funnel'=> $this->statusFunnel($businessId),
        ];
    }

    // ---------------------------------------------------------------------
    // KPIs
    // ---------------------------------------------------------------------

    private function kpis(int $businessId, int $ownerId, Carbon $from, Carbon $to): array
    {
        $newLeads = Lead::where('business_id', $businessId)
            ->whereBetween('created_at', [$from, $to])->count();

        $replies = DB::table('incoming_messages')
            ->where('user_id', $ownerId)
            ->whereBetween('created_at', [$from, $to])->count();

        $messagesSent = DB::table('outgoing_messages')
            ->where('user_id', $ownerId)
            ->whereBetween('created_at', [$from, $to])->count();

        $appointments = DB::table('appointments')
            ->join('leads', 'leads.id', '=', 'appointments.lead_id')
            ->where('leads.business_id', $businessId)
            ->where(function ($q) { $q->where('appointments.is_internal', false)->orWhereNull('appointments.is_internal'); })
            ->whereBetween('appointments.created_at', [$from, $to])->count();

        $wonRows = Lead::where('business_id', $businessId)
            ->whereIn('status', self::WON)
            ->whereBetween('updated_at', [$from, $to])
            ->get(['deal_value']);
        $wonCount   = $wonRows->count();
        $wonRevenue = (float) $wonRows->sum('deal_value');

        $openPipeline = (float) Lead::where('business_id', $businessId)
            ->whereNotIn('status', array_merge(self::TERMINAL, self::WON))
            ->sum('deal_value');

        $responseRate = $messagesSent > 0 ? round(($replies / $messagesSent) * 100, 1) : 0;

        return [
            'new_leads'      => $newLeads,
            'replies'        => $replies,
            'messages_sent'  => $messagesSent,
            'response_rate'  => $responseRate,
            'appointments'   => $appointments,
            'won_count'      => $wonCount,
            'won_revenue'    => $wonRevenue,
            'open_pipeline'  => $openPipeline,
        ];
    }

    // ---------------------------------------------------------------------
    // AI vs sales-team activity
    // ---------------------------------------------------------------------

    private function aiVsSales(int $businessId, int $ownerId, Carbon $from, Carbon $to): array
    {
        // AI side — work the automation did.
        $aiConversations = DB::table('conversations')
            ->join('leads', 'leads.id', '=', 'conversations.lead_id')
            ->where('leads.business_id', $businessId)
            ->whereNotNull('conversations.ai_response')
            ->whereBetween('conversations.created_at', [$from, $to])->count();

        $aiMessages = DB::table('outgoing_messages')
            ->where('user_id', $ownerId)
            ->where('is_ai_generated', true)
            ->whereBetween('created_at', [$from, $to])->count();

        $aiAppointments = DB::table('appointments')
            ->join('leads', 'leads.id', '=', 'appointments.lead_id')
            ->where('leads.business_id', $businessId)
            ->where(function ($q) { $q->where('appointments.is_internal', false)->orWhereNull('appointments.is_internal'); })
            ->whereBetween('appointments.created_at', [$from, $to])->count();

        // Sales side — per person, from the activity log we keep (calls/visits/…).
        $userIds = $this->businessUserIds($businessId, $ownerId);

        $activityRows = DB::table('sales_activities')
            ->where('business_id', $businessId)
            ->whereIn('user_id', $userIds)
            ->whereBetween('activity_at', [$from, $to])
            ->select('user_id', 'type', DB::raw('count(*) as c'))
            ->groupBy('user_id', 'type')->get();

        $names = DB::table('users')->whereIn('id', $userIds)->pluck('name', 'id');

        $agents = [];
        foreach ($userIds as $uid) {
            $agents[$uid] = [
                'name'     => $names[$uid] ?? ('User #' . $uid),
                'call'     => 0, 'visit' => 0, 'meeting' => 0,
                'whatsapp' => 0, 'email' => 0, 'other' => 0, 'total' => 0,
            ];
        }
        foreach ($activityRows as $r) {
            if (!isset($agents[$r->user_id])) { continue; }
            $type = in_array($r->type, ['call', 'visit', 'meeting', 'whatsapp', 'email'], true) ? $r->type : 'other';
            $agents[$r->user_id][$type] += $r->c;
            $agents[$r->user_id]['total'] += $r->c;
        }

        // Keep only people who actually did something, most active first.
        $agents = array_values(array_filter($agents, fn ($a) => $a['total'] > 0));
        usort($agents, fn ($a, $b) => $b['total'] <=> $a['total']);

        $salesTotal = array_sum(array_column($agents, 'total'));

        return [
            'ai' => [
                'conversations' => $aiConversations,
                'messages'      => $aiMessages,
                'appointments'  => $aiAppointments,
            ],
            'sales_total' => $salesTotal,
            'agents'      => $agents,
        ];
    }

    private function businessUserIds(int $businessId, int $ownerId): array
    {
        $ids = DB::table('users')->where('parent_business_id', $businessId)->pluck('id')->all();
        $ids[] = $ownerId;
        return array_values(array_unique(array_map('intval', $ids)));
    }

    // ---------------------------------------------------------------------
    // Pipeline shape (current snapshot)
    // ---------------------------------------------------------------------

    private function scoreBands(int $businessId): array
    {
        $rows = Lead::where('business_id', $businessId)
            ->whereNotIn('status', array_merge(self::TERMINAL, self::WON))
            ->selectRaw("
                CASE
                    WHEN lead_score >= 80 THEN 'hot'
                    WHEN lead_score >= 50 THEN 'warm'
                    WHEN lead_score >= 20 THEN 'cool'
                    ELSE 'cold'
                END AS band,
                COUNT(*) AS c,
                COALESCE(SUM(deal_value), 0) AS v
            ")
            ->groupBy('band')->get()->keyBy('band');

        $out = [];
        foreach (self::BANDS as $key => $meta) {
            $out[$key] = [
                'label' => $meta['label'],
                'color' => $meta['color'],
                'count' => (int) ($rows[$key]->c ?? 0),
                'value' => (float) ($rows[$key]->v ?? 0),
            ];
        }
        return $out;
    }

    private function statusFunnel(int $businessId): array
    {
        $counts = Lead::where('business_id', $businessId)
            ->selectRaw('status, COUNT(*) AS c')
            ->groupBy('status')->pluck('c', 'status');

        $funnel = [];
        $prev = null;
        foreach (self::FUNNEL as $stage => $statuses) {
            $count = 0;
            foreach ($statuses as $s) { $count += (int) ($counts[$s] ?? 0); }
            $funnel[] = [
                'stage'    => $stage,
                'count'    => $count,
                'statuses' => $statuses,
                // Conversion from the previous stage (how much carried through).
                'rate'     => ($prev !== null && $prev > 0) ? round(($count / $prev) * 100) : null,
            ];
            $prev = $count;
        }

        $other = [];
        foreach (self::OTHER as $label => $statuses) {
            $count = 0;
            foreach ($statuses as $s) { $count += (int) ($counts[$s] ?? 0); }
            if ($count > 0) { $other[] = ['label' => $label, 'count' => $count]; }
        }

        return ['stages' => $funnel, 'other' => $other];
    }

    // ---------------------------------------------------------------------
    // Drilldowns
    // ---------------------------------------------------------------------

    /**
     * Leads in a score band (current open pipeline).
     */
    public function leadsByScoreBand(int $businessId, string $band): array
    {
        $meta = self::BANDS[$band] ?? null;
        if (!$meta) { return []; }

        $leads = Lead::where('business_id', $businessId)
            ->whereNotIn('status', array_merge(self::TERMINAL, self::WON))
            ->whereBetween('lead_score', [$meta['min'], $meta['max']])
            ->with('contact')
            ->orderByDesc('lead_score')->limit(200)->get();

        return $this->presentLeads($leads);
    }

    /**
     * Leads in a funnel stage or "other" bucket.
     */
    public function leadsByStatusGroup(int $businessId, string $group): array
    {
        $statuses = self::FUNNEL[$group] ?? self::OTHER[$group] ?? null;
        if (!$statuses) { return []; }

        $leads = Lead::where('business_id', $businessId)
            ->whereIn('status', $statuses)
            ->with('contact')
            ->orderByDesc('updated_at')->limit(200)->get();

        return $this->presentLeads($leads);
    }

    private function presentLeads($leads): array
    {
        return $leads->map(function (Lead $l) {
            return [
                'contact_id' => $l->business_contact_id,
                'name'       => $l->contact->guest_name ?? $l->name ?? 'Unknown',
                'phone'      => $l->contact->guest_phone ?? $l->phone_number,
                'status'     => $l->status,
                'score'      => (int) $l->lead_score,
                'value'      => (float) $l->deal_value,
                'last_at'    => optional($l->last_interaction_at)->diffForHumans(),
            ];
        })->all();
    }

    /**
     * CSV rows for the current open pipeline (header first).
     */
    public function pipelineCsv(int $businessId): array
    {
        $rows = [['Name', 'Phone', 'Status', 'Score', 'Deal value', 'Last interaction']];

        Lead::where('business_id', $businessId)
            ->whereNotIn('status', self::TERMINAL)
            ->with('contact')
            ->orderByDesc('lead_score')
            ->chunk(500, function ($leads) use (&$rows) {
                foreach ($leads as $l) {
                    $rows[] = [
                        $l->contact->guest_name ?? $l->name ?? 'Unknown',
                        $l->contact->guest_phone ?? $l->phone_number,
                        $l->status,
                        (int) $l->lead_score,
                        (float) $l->deal_value,
                        optional($l->last_interaction_at)->toDateTimeString(),
                    ];
                }
            });

        return $rows;
    }
}
