<?php

namespace Tests\Feature;

use App\Models\AnalyticsAlert;
use App\Models\Recommendation;
use App\Models\Team;
use App\Models\User;
use App\Support\EssentialCron;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Digital office O5: each company linked to InfoDot gets one complete report of its open Dot.Analytics alerts (critical first) and
 * pending recommendations, for its owners and admins, with card figures that are counts of real rows. No description, context or
 * rationale is sent.
 */
class ReportActivityToInfoDotTest extends TestCase
{
    use RefreshDatabase;

    private const HUB = 'https://hub.test';

    private const COMPANY = '66666666-1111-4111-8111-111111111111';

    /** @var list<array<string, mixed>> */
    private array $reports = [];

    private bool $hubDown = false;

    protected function setUp(): void
    {
        parent::setUp();
        config(['dotconnect.enabled' => true, 'dotconnect.platform' => 'analytics', 'dotconnect.hub' => self::HUB, 'dotconnect.secret' => Str::random(40)]);

        Http::fake([self::HUB.'/api/connect/v1/activity' => function (Request $request) {
            if ($this->hubDown) {
                return Http::response(null, 500);
            }
            $this->reports[] = $request->data();

            return Http::response(['saved' => count($request['items'])]);
        }]);
    }

    private function company(?string $uuid, string $name): Team
    {
        return Team::forceCreate(['user_id' => User::factory()->withPersonalTeam()->create()->id, 'name' => $name, 'personal_team' => false, 'infodot_team_uuid' => $uuid]);
    }

    /** @param array<string, mixed> $attributes */
    private function alert(Team $team, array $attributes): AnalyticsAlert
    {
        return AnalyticsAlert::factory()->create(['team_id' => $team->id, 'description' => 'The secret margin', 'context' => ['secret' => 1]] + $attributes);
    }

    public function test_open_alerts_critical_first_and_pending_recommendations_go_to_the_company(): void
    {
        Carbon::setTestNow('2026-12-08 10:00');
        $acme = $this->company(self::COMPANY, 'Acme');
        $warning = $this->alert($acme, ['title' => 'Stock is running low', 'severity' => 'warning', 'triggered_at' => now()->subDays(2)]);
        $critical = $this->alert($acme, ['title' => 'Sales fell sharply', 'severity' => 'critical', 'triggered_at' => now()->subDay()]);
        $info = $this->alert($acme, ['title' => 'New data arrived', 'severity' => 'info', 'triggered_at' => now()->subHours(3)]);
        $this->alert($acme, ['title' => 'Old', 'severity' => 'critical', 'status' => 'resolved']);
        $this->alert($acme, ['title' => 'Seen', 'severity' => 'warning', 'status' => 'acknowledged']);
        $advice = Recommendation::factory()->create(['team_id' => $acme->id, 'title' => 'Follow up on late invoices', 'priority' => 'high', 'rationale' => 'The secret reason']);
        Recommendation::factory()->create(['team_id' => $acme->id, 'status' => 'dismissed']);

        $this->alert($this->company(null, 'Not linked'), ['title' => 'Theirs', 'severity' => 'critical']);

        $this->artisan('analytics:report-activity')->assertSuccessful();

        $this->assertCount(1, $this->reports, 'Only the linked company is reported');
        $report = $this->reports[0];
        $this->assertSame([self::COMPANY, true], [$report['company'], $report['complete']]);
        $this->assertSame(['alert-'.$critical->id, 'alert-'.$warning->id, 'alert-'.$info->id, 'recommendation-'.$advice->id], array_column($report['items'], 'id'));

        [$first, $second, $third, $fourth] = $report['items'];
        $this->assertSame(['Critical alert: Sales fell sharply', 'Raised on 7 Dec', 'review', 'high', 'approvers'],
            [$first['title'], $first['what'], $first['kind'], $first['priority'], $first['audience']]);
        $this->assertSame(['Warning alert: Stock is running low', 'normal'], [$second['title'], $second['priority']]);
        $this->assertSame(['information', 'normal'], [$third['kind'], $third['priority']]);
        $this->assertSame(['Recommendation: Follow up on late invoices', 'High priority, made on 8 Dec', 'high'], [$fourth['title'], $fourth['what'], $fourth['priority']]);
        $this->assertSame(route('dashboard'), $first['url']);
        $this->assertStringNotContainsString('secret', json_encode($report), 'No description, context or rationale is sent');

        $this->assertSame(['Critical alerts' => 1, 'Warnings' => 1, 'Other open alerts' => 1, 'Recommendations to consider' => 1],
            collect($report['summary'])->pluck('count', 'label')->all());
    }

    public function test_nothing_is_sent_while_connect_is_off_and_an_unreachable_hub_does_not_fail_the_run(): void
    {
        $this->company(self::COMPANY, 'Acme');

        config(['dotconnect.enabled' => false]);
        $this->artisan('analytics:report-activity')->assertSuccessful();
        $this->assertSame([], $this->reports);

        config(['dotconnect.enabled' => true]);
        $this->hubDown = true;
        $this->artisan('analytics:report-activity')->expectsOutputToContain('1 not reached')->assertSuccessful();
    }

    public function test_the_report_runs_hourly_and_keeps_running_under_essential_only_cron(): void
    {
        config(['dot_cron.essential_only' => true]);
        $schedule = app(Schedule::class);
        EssentialCron::apply($schedule);

        $event = collect($schedule->events())->first(fn ($e) => str_contains((string) $e->command, 'analytics:report-activity'));
        $this->assertNotNull($event, 'analytics:report-activity is scheduled');
        $this->assertSame('39 * * * *', $event->expression);
        $this->assertTrue($event->filtersPass($this->app), 'It keeps running under essential-only');
    }
}
