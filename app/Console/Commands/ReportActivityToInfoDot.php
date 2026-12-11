<?php

namespace App\Console\Commands;

use App\Models\AnalyticsAlert;
use App\Models\Recommendation;
use App\Models\Team;
use Carbon\CarbonImmutable;
use Dot\Connect\Hub\Hub;
use Dot\Connect\Support\Connect;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

/**
 * Digital office, O5: tells InfoDot, for each company linked to it, which of its Dot.Analytics alerts are still open and which
 * recommendations wait for a decision, and the figures for its Dot.Analytics card. Alerts and recommendations carry the team.
 *
 *   an open critical alert is high priority; a warning or an information alert is normal,
 *   a recommendation still pending is one item each, highest priority first.
 *
 * Everything goes to the company's owners and admins. Only titles, severity and dates are sent: never an alert's description or
 * context, nor a recommendation's rationale or figures. This command computes nothing: every count is a count of real rows.
 * Each report is the company's whole current set ("complete"), so anything acknowledged, resolved or acted on drops out on the next
 * run. Nothing runs while Dot Connect is off.
 */
class ReportActivityToInfoDot extends Command
{
    protected $signature = 'analytics:report-activity';

    protected $description = 'Send each linked company\'s open alerts and pending recommendations to its InfoDot office.';

    /** InfoDot takes at most this many items in one report. */
    private const LIMIT = 100;

    /** Alert severities, most serious first, with how each reads on the office. */
    private const SEVERITIES = ['critical' => 'Critical', 'warning' => 'Warning', 'info' => 'Information'];

    public function handle(Hub $hub): int
    {
        if (! Connect::enabled()) {
            $this->info('Dot Connect is off; nothing sent.');

            return self::SUCCESS;
        }

        $sent = 0;
        $failed = 0;

        Team::query()->whereNotNull('infodot_team_uuid')->where('personal_team', false)->orderBy('id')
            ->each(function (Team $team) use ($hub, &$sent, &$failed) {
                try {
                    $response = $hub->request()->post('/activity', [
                        'company' => $team->infodot_team_uuid,
                        'items' => $this->items($team),
                        'complete' => true,
                        'summary' => $this->summary($team),
                    ]);
                } catch (\Throwable $e) {
                    report($e);
                    $failed++;

                    return;
                }

                // 404: the company no longer holds Dot.Analytics on InfoDot, or does not exist there. Nothing to tell it.
                $response->successful() || $response->status() === 404 ? $sent++ : $failed++;
            });

        $this->info("Reported for {$sent} companies, {$failed} not reached.");

        return self::SUCCESS;
    }

    /**
     * The company's figures for its Dot.Analytics card. A figure with nothing in it is still sent, so the card can say none.
     *
     * @return list<array{label: string, count: int, tone: string, url: string}>
     */
    private function summary(Team $team): array
    {
        $critical = $this->openAlerts($team)->where('severity', 'critical')->count();
        $warnings = $this->openAlerts($team)->where('severity', 'warning')->count();
        $other = $this->openAlerts($team)->whereNotIn('severity', ['critical', 'warning'])->count();
        $recommendations = $this->pendingRecommendations($team)->count();
        $url = route('dashboard');

        return [
            ['label' => 'Critical alerts', 'count' => $critical, 'tone' => $critical > 0 ? 'attention' : 'normal', 'url' => $url],
            ['label' => 'Warnings', 'count' => $warnings, 'tone' => $warnings > 0 ? 'warning' : 'normal', 'url' => $url],
            ['label' => 'Other open alerts', 'count' => $other, 'tone' => 'normal', 'url' => $url],
            ['label' => 'Recommendations to consider', 'count' => $recommendations, 'tone' => 'normal', 'url' => $url],
        ];
    }

    /** @return list<array<string, string>> */
    private function items(Team $team): array
    {
        $url = route('dashboard');

        $alerts = $this->openAlerts($team)
            ->orderByRaw("CASE severity WHEN 'critical' THEN 1 WHEN 'warning' THEN 2 ELSE 3 END")->orderBy('triggered_at')->orderBy('id')
            ->limit(self::LIMIT)->get()
            ->map(function (AnalyticsAlert $alert) use ($url) {
                $raised = CarbonImmutable::instance($alert->triggered_at ?? $alert->created_at ?? now());
                $severity = self::SEVERITIES[$alert->severity] ?? 'Information';

                return $this->item('alert-'.$alert->id, $severity.' alert: '.$alert->title, 'Raised on '.$raised->format('j M'),
                    $alert->severity === 'info' ? 'information' : 'review', $alert->severity === 'critical' ? 'high' : 'normal', $url, $raised);
            });

        $recommendations = $this->pendingRecommendations($team)
            ->orderByRaw("CASE priority WHEN 'critical' THEN 1 WHEN 'high' THEN 2 WHEN 'medium' THEN 3 ELSE 4 END")->orderBy('created_at')->orderBy('id')
            ->limit(self::LIMIT)->get()
            ->map(function (Recommendation $recommendation) use ($url) {
                $made = CarbonImmutable::instance($recommendation->created_at ?? now());

                return $this->item('recommendation-'.$recommendation->id, 'Recommendation: '.$recommendation->title,
                    ucfirst((string) ($recommendation->priority ?: 'medium')).' priority, made on '.$made->format('j M'), 'review',
                    in_array($recommendation->priority, ['critical', 'high'], true) ? 'high' : 'normal', $url, $made);
            });

        return array_values($alerts->concat($recommendations)->take(self::LIMIT)->all());
    }

    /**
     * Open alerts of the company. The team scope follows a signed-in person, so the team is named.
     *
     * @return Builder<AnalyticsAlert>
     */
    private function openAlerts(Team $team): Builder
    {
        return AnalyticsAlert::query()->withoutGlobalScopes()->where('team_id', $team->id)->where('status', 'open');
    }

    /** @return Builder<Recommendation> */
    private function pendingRecommendations(Team $team): Builder
    {
        return Recommendation::query()->withoutGlobalScopes()->where('team_id', $team->id)->where('status', 'pending');
    }

    /** @return array<string, string> */
    private function item(string $id, string $title, string $what, string $kind, string $priority, string $url, CarbonImmutable $at): array
    {
        return [
            'id' => $id,
            'title' => mb_substr($title, 0, 160),
            'what' => $what,
            'kind' => $kind,
            'url' => $url,
            'at' => $at->toIso8601String(),
            'priority' => $priority,
            'audience' => 'approvers',
        ];
    }
}
