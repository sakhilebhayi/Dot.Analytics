<?php

namespace Tests\Feature\Metrics;

use App\Livewire\Analytics\DashboardBuilderPanel;
use App\Models\AnalyticsDashboard;
use App\Models\DashboardWidget;
use App\Models\Team;
use App\Models\User;
use App\Services\Metrics\MetricCatalogue;
use App\Support\DashboardPresets;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Support\BuildsTeams;
use Tests\TestCase;

class DashboardPresetsTest extends TestCase
{
    use BuildsTeams, RefreshDatabase;

    private User $owner;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = $this->ownerWithTeam();
        $this->team = $this->owner->currentTeam;
    }

    public function test_every_preset_uses_only_metrics_the_platforms_report(): void
    {
        $catalogue = app(MetricCatalogue::class);
        $this->assertGreaterThanOrEqual(6, count(DashboardPresets::all()));

        foreach (DashboardPresets::all() as $key => $preset) {
            $this->assertNotEmpty($preset['widgets'], $key);
            $metrics = array_column($preset['widgets'], 'metric');
            $this->assertSame($metrics, array_values(array_unique($metrics)), $key.': a metric twice');

            foreach ($preset['widgets'] as $widget) {
                $this->assertContains($widget['type'], array_keys(DashboardBuilderPanel::WIDGET_TYPES), $key);
                [$platform, $metric] = explode('.', $widget['metric'], 2);
                $this->assertArrayHasKey($metric, $catalogue->metrics($platform), $key.': '.$widget['metric'].' is not a reported metric');
            }

            $this->assertDoesNotMatchRegularExpression('/\bfree\b/i', $preset['name'].' '.$preset['for']);
        }
    }

    public function test_a_preset_adds_only_the_widgets_of_connected_platforms(): void
    {
        $this->connect($this->team, 'finance');

        $panel = Livewire::actingAs($this->owner)->test(DashboardBuilderPanel::class)
            ->assertSee('Start from a preset')
            ->assertSee('3 of 6')
            ->call('createFromPreset', 'owner')
            ->assertHasNoErrors();

        $dashboard = AnalyticsDashboard::where('team_id', $this->team->id)->sole();
        $this->assertSame('Owner overview', $dashboard->title);
        $this->assertTrue($dashboard->is_default);
        $this->assertSame($dashboard->id, $panel->get('activeDashboardId'));

        $widgets = DashboardWidget::where('analytics_dashboard_id', $dashboard->id)->orderBy('row')->orderBy('col')->get();
        $this->assertSame(['finance.income_mtd_cents', 'finance.expense_mtd_cents', 'finance.receivables_cents'], $widgets->map(fn ($w) => $w->config['metric_key'])->all());
        $this->assertSame(['trend', 'kpi', 'kpi'], $widgets->pluck('widget_type')->all());
        $this->assertSame([0, 4, 8], $widgets->pluck('col')->all());
    }

    public function test_a_preset_with_nothing_connected_creates_nothing_and_says_what_to_connect(): void
    {
        Livewire::actingAs($this->owner)->test(DashboardBuilderPanel::class)
            ->assertSee('Connect Dot.Tutor first')
            ->call('createFromPreset', 'training')
            ->assertHasErrors('preset');

        $this->assertSame(0, AnalyticsDashboard::where('team_id', $this->team->id)->count());
    }

    public function test_a_second_copy_gets_its_own_name_and_is_not_the_default(): void
    {
        $this->connect($this->team, 'hr');
        $panel = Livewire::actingAs($this->owner)->test(DashboardBuilderPanel::class);
        $panel->call('createFromPreset', 'people');
        $panel->call('createFromPreset', 'people');

        $this->assertSame(['People', 'People 2'], AnalyticsDashboard::where('team_id', $this->team->id)->orderBy('id')->pluck('title')->all());
        $this->assertFalse(AnalyticsDashboard::where('title', 'People 2')->sole()->is_default);
    }

    public function test_a_viewer_cannot_create_from_a_preset_and_does_not_see_the_presets(): void
    {
        $this->connect($this->team, 'finance');
        $viewer = $this->memberOf($this->owner, 'viewer');

        Livewire::actingAs($viewer)->test(DashboardBuilderPanel::class)->assertDontSee('Start from a preset')->call('createFromPreset', 'finance')->assertForbidden();
        $this->assertSame(0, AnalyticsDashboard::withoutGlobalScopes()->where('team_id', $this->team->id)->count());
    }

    public function test_an_unknown_preset_does_nothing(): void
    {
        $this->connect($this->team, 'finance');
        Livewire::actingAs($this->owner)->test(DashboardBuilderPanel::class)->call('createFromPreset', 'castle');

        $this->assertSame(0, AnalyticsDashboard::where('team_id', $this->team->id)->count());
    }

    public function test_a_preset_stays_inside_its_own_team(): void
    {
        $other = $this->ownerWithTeam();
        $this->connect($this->team, 'finance');
        Livewire::actingAs($this->owner)->test(DashboardBuilderPanel::class)->call('createFromPreset', 'finance');

        $this->assertSame(0, AnalyticsDashboard::withoutGlobalScopes()->where('team_id', $other->currentTeam->id)->count());
        $this->assertSame(1, AnalyticsDashboard::withoutGlobalScopes()->where('team_id', $this->team->id)->count());
    }

    /**
     * T7 (Analytics walk): once a team had a dashboard, the presets were only inside "+ New dashboard", so a second
     * walk did not find them. A "Presets" button beside it now opens the list on its own; using one closes it.
     */
    public function test_after_the_first_dashboard_the_presets_have_their_own_button(): void
    {
        $this->connect($this->team, 'hr');
        $intro = 'Ready-made dashboards for a role or a kind of business.';

        $panel = Livewire::actingAs($this->owner)->test(DashboardBuilderPanel::class)
            ->assertSee($intro)->assertDontSee('aria-controls="dashboard-presets-panel"', false);
        $panel->call('createFromPreset', 'people');

        $panel->assertDontSee($intro)->assertSee('aria-controls="dashboard-presets-panel"', false)->assertSeeHtml('aria-expanded="false"')
            ->call('togglePresets')
            ->assertSee($intro)->assertSeeHtml('aria-expanded="true"')->assertDontSee('Dashboard name')
            ->call('createFromPreset', 'people')
            ->assertDontSee($intro)->assertSet('showPresets', false);

        $this->assertSame(['People', 'People 2'], AnalyticsDashboard::where('team_id', $this->team->id)->orderBy('id')->pluck('title')->all());

        $panel->call('togglePresets')->assertSet('showPresets', true)->set('showNewDashboard', true)->assertSet('showPresets', false);

        $viewer = $this->memberOf($this->owner, 'viewer');
        Livewire::actingAs($viewer)->test(DashboardBuilderPanel::class)->assertDontSee('aria-controls="dashboard-presets-panel"', false)->call('togglePresets')->assertForbidden();
    }
}
