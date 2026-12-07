<?php

namespace Tests\Feature;

use App\Livewire\Analytics\SourcesPanel;
use App\Models\DataSource;
use App\Models\User;
use App\Services\Connect\SourceDirectory;
use Dot\Connect\Tests\Support\FakeHub;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\Support\BuildsTeams;
use Tests\TestCase;

/**
 * R-81 Phase 2d: with Dot Connect on, a company's sources come from InfoDot's registry and from the figures already
 * held. Nobody types an address or is shown a secret. Each source says whether its figures arrive and whether the
 * platform answers. With Connect off (the default) the Sources page is exactly as it was.
 */
class ConnectSourcesTest extends TestCase
{
    use BuildsTeams, RefreshDatabase;

    private const ACME = '11111111-1111-4111-8111-111111111111';

    private FakeHub $hub;

    private User $owner;

    /** @var array<string, array{0: mixed, 1: int}> what each platform answers to a summary read, by platform key */
    private array $answers = [];

    /** @var list<Request> */
    private array $asked = [];

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        config([
            'ecosystem.sso_only' => false,
            'ecosystem.infodot.entitlement_check' => false,
            'dotconnect.enabled' => true,
            'dotconnect.platform' => 'analytics',
            'dotconnect.hub' => FakeHub::URL,
            'dotconnect.secret' => 'analytics-test-secret',
        ]);

        $this->hub = (new FakeHub)->install();
        $this->hub->platforms = [
            ['key' => 'analytics', 'name' => 'Dot.Analytics', 'url' => 'https://analytics.hub.test', 'calls' => ['sheet' => ['summary.read'], 'finance' => ['summary.read'], 'files' => ['summary.read']]],
            ['key' => 'sheet', 'name' => 'Dot.Sheet', 'url' => 'https://sheet.hub.test', 'calls' => ['files' => ['documents.read']]],
            ['key' => 'finance', 'name' => 'Dot.Finance', 'url' => 'https://finance.hub.test', 'calls' => []],
            ['key' => 'files', 'name' => 'Dot.Files', 'url' => 'https://files.hub.test', 'calls' => []],
            ['key' => 'hr', 'name' => 'Dot.HR', 'url' => 'https://hr.hub.test', 'calls' => []],
        ];
        $this->hub->elsewhere = function (Request $request) {
            $this->asked[] = $request;
            $platform = explode('.', (string) parse_url($request->url(), PHP_URL_HOST))[0];
            [$body, $status] = $this->answers[$platform] ?? [['company_uuid' => self::ACME, 'summary' => ['last_change_at' => now()->subHours(2)->toIso8601String()]], 200];

            return Http::response($body, $status);
        };

        $this->owner = $this->ownerWithTeam();
        $this->linkCompany($this->owner->currentTeam, self::ACME);
    }

    private function panel(?User $user = null)
    {
        return Livewire::withoutLazyLoading()->actingAs($user ?? $this->owner)->test(SourcesPanel::class);
    }

    // ---- off by default --------------------------------------------------------------------------

    public function test_with_connect_off_the_sources_page_is_as_it_was_and_no_platform_is_asked(): void
    {
        config(['dotconnect.enabled' => false]);

        $this->actingAs($this->owner)->get('/workspace/sources')->assertOk()
            ->assertSeeLivewire('analytics.ecosystem-map-panel')->assertDontSeeLivewire('analytics.sources-panel');
        $this->assertFalse(app(SourceDirectory::class)->available($this->owner->currentTeam));
        $this->assertSame([], $this->asked);
    }

    public function test_a_workspace_infodot_does_not_know_keeps_the_old_page(): void
    {
        $local = $this->ownerWithTeam();

        $this->actingAs($local)->get('/workspace/sources')->assertOk()->assertSeeLivewire('analytics.ecosystem-map-panel');
        $this->assertSame([], $this->asked);
    }

    // ---- the list ---------------------------------------------------------------------------------

    public function test_sources_come_from_the_registry_with_no_address_or_secret_to_handle(): void
    {
        $this->actingAs($this->owner)->get('/workspace/sources')->assertOk()
            ->assertSeeLivewire('analytics.sources-panel')->assertDontSeeLivewire('analytics.ecosystem-map-panel');

        $this->panel()
            ->assertSee('Dot.Sheet')->assertSee('Dot.Finance')->assertSee('Dot.Files')
            ->assertDontSee('Dot.HR')            // in the registry, but InfoDot does not connect it to Dot.Analytics
            ->assertDontSee('Dot.Tasks')         // able to report, but neither connected nor sending
            ->assertSee('Waiting for its first figures')
            ->assertSee('Answers when asked')->assertSee('last change there 2 hours ago')
            ->assertSee('Sends no daily figures yet') // Dot.Files answers, but no daily figures are defined for it
            ->assertDontSee('Base URL')->assertDontSee('secret')->assertDontSee('+ Connect');

        $this->assertCount(3, $this->asked);
        foreach ($this->asked as $request) {
            $this->assertStringContainsString('/api/connect/v1/summary?company='.self::ACME, $request->url());
            $this->assertStringStartsWith('Bearer ', $request->header('Authorization')[0]);
        }
        $this->assertSame(0, DataSource::withoutGlobalScopes()->count(), 'looking creates nothing');
    }

    public function test_a_platform_that_holds_nothing_for_the_company_is_absent_not_greyed(): void
    {
        $this->answers['finance'] = [['error' => 'not_found'], 404];

        $this->panel()->assertSee('Dot.Sheet')->assertDontSee('Dot.Finance');
    }

    public function test_a_platform_already_sending_figures_is_listed_with_how_fresh_they_are(): void
    {
        $tasks = $this->connect($this->owner->currentTeam, 'tasks');
        $tasks->forceFill(['last_synced_at' => now()->subHours(3)])->save();
        $this->snapshot($tasks, ['open' => 4])->forceFill(['taken_at' => now()->subDay()->startOfDay(), 'period' => 'daily'])->save();

        $sheet = $this->connect($this->owner->currentTeam, 'sheet');
        $sheet->forceFill(['last_synced_at' => now()->subDays(3)])->save();

        // Finance holds nothing now, but it has sent figures before: it stays, with what is known about it.
        $this->answers['finance'] = [['error' => 'not_found'], 404];
        $this->connect($this->owner->currentTeam, 'finance');

        $panel = $this->panel();
        $panel->assertSee('Dot.Tasks')->assertSee('Figures arriving, last received 3 hours ago')
            ->assertSee('Newest figures are for '.now()->subDay()->format('j M Y'))
            ->assertSee('Figures late, last received 3 days ago')
            ->assertSee('Dot.Finance')->assertSee('Holds nothing for this company');

        $rows = collect(app(SourceDirectory::class)->sources($this->owner->currentTeam)['sources'])->keyBy('key');
        $this->assertSame('reporting', $rows['tasks']['figures']);
        $this->assertNull($rows['tasks']['reach'], 'a platform InfoDot does not connect is never asked');
        $this->assertSame('late', $rows['sheet']['figures']);
    }

    public function test_a_platform_that_does_not_answer_or_cannot_be_asked_yet_says_so(): void
    {
        $this->answers['sheet'] = ['', 503];
        $this->answers['finance'] = [['error' => 'not_implemented'], 501];

        $this->panel()->assertSee('Did not answer')->assertSee('Cannot be asked yet');
    }

    public function test_infodot_being_down_leaves_the_page_working_with_what_is_held(): void
    {
        $this->connect($this->owner->currentTeam, 'tasks');
        $this->hub->down = true;

        $this->actingAs($this->owner)->get('/workspace/sources')->assertOk();
        $this->panel()->assertSee('Dot.Tasks')->assertDontSee('Dot.Finance');
        $this->assertSame([], $this->asked);
    }

    public function test_with_nothing_connected_and_nothing_held_it_says_so(): void
    {
        $this->hub->platforms = [['key' => 'analytics', 'name' => 'Dot.Analytics', 'url' => 'https://analytics.hub.test', 'calls' => []]];

        $this->panel()->assertSee('No platform sends this company');
    }

    public function test_a_company_that_stopped_sharing_in_infodot_is_told_so_and_no_platform_is_asked(): void
    {
        $this->hub->stopped = [self::ACME];

        $this->panel()->assertSee('Sharing stopped by your company in InfoDot')->assertDontSee('Did not answer');
        $this->assertSame([], $this->asked);
    }

    public function test_each_pass_names_the_company_it_is_for(): void
    {
        $this->panel();

        $asks = collect($this->hub->requests)->filter(fn (Request $r) => str_ends_with($r->url(), '/token'))->map(fn (Request $r) => $r->data());
        $this->assertCount(3, $asks);
        $asks->each(fn (array $ask) => $this->assertSame(self::ACME, $ask['company'] ?? null));
    }

    // ---- checking ---------------------------------------------------------------------------------

    public function test_the_answers_are_remembered_and_check_now_asks_again_at_most_every_half_minute(): void
    {
        $this->panel();
        $this->panel();
        $this->assertCount(3, $this->asked, 'a second look uses the remembered answers');

        $panel = $this->panel()->call('checkNow');
        $this->assertCount(6, $this->asked);
        $panel->assertDontSee('Checked a moment ago');

        $panel->call('checkNow')->assertSee('Checked a moment ago');
        $this->assertCount(6, $this->asked);
    }

    // ---- stopping and starting -------------------------------------------------------------------

    public function test_an_owner_can_stop_a_platforms_figures_and_start_them_again(): void
    {
        $panel = $this->panel()->call('stop', 'sheet');

        $source = DataSource::withoutGlobalScopes()->where('team_id', $this->owner->currentTeam->id)->where('platform', 'sheet')->sole();
        $this->assertSame('disconnected', $source->status);
        $panel->assertSee('Stopped by your company')->assertSee('Receive figures again');

        $panel->call('resume', 'sheet');
        $this->assertSame('connected', $source->fresh()->status);
        $this->assertNull($source->fresh()->base_url);
        $panel->assertSee('Waiting for its first figures');
    }

    public function test_a_platform_with_no_daily_figures_cannot_be_stopped_and_an_unknown_one_is_ignored(): void
    {
        $this->panel()->call('stop', 'files')->call('stop', 'nonsense')->call('resume', 'nonsense');

        $this->assertSame(0, DataSource::withoutGlobalScopes()->count());
    }

    public function test_a_viewer_sees_the_sources_but_cannot_stop_or_start_them(): void
    {
        $viewer = $this->memberOf($this->owner, 'viewer');

        $this->panel($viewer)->assertSee('Dot.Sheet')->assertDontSee('Stop receiving')
            ->call('stop', 'sheet')->assertForbidden();
        $this->panel($viewer)->call('resume', 'sheet')->assertForbidden();
        $this->assertSame(0, DataSource::withoutGlobalScopes()->count());
    }

    // ---- the landing ------------------------------------------------------------------------------

    public function test_the_landing_no_longer_asks_anyone_to_connect_a_platform(): void
    {
        $this->actingAs($this->owner)->get('/dashboard')->assertOk()
            ->assertSee('See your sources')->assertDontSee('Connect a platform')->assertDontSee('issued a secret');
    }
}
