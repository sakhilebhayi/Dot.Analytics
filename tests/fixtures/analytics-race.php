<?php

/*
 * Six processes sign in, count, collect, compute and save at the same moment. Everybody gets an answer, nothing happens twice and nothing is lost.
 * The test suite cannot show this: it has one connection. It commits rows in both databases: never for a real one.
 */

use App\Actions\Ecosystem\ProvisionUserFromInfoDot;
use App\Actions\Ecosystem\SyncTeamsFromInfoDot;
use App\Livewire\Analytics\DashboardBuilderPanel;
use App\Models\AnalyticsSnapshot;
use App\Models\DataSource;
use App\Models\Intelligence\Geography;
use App\Models\Intelligence\Indicator;
use App\Models\Intelligence\Source;
use App\Models\Intelligence\SourceRun;
use App\Models\IntelligenceEngineRun;
use App\Models\Library\Alert;
use App\Models\Library\Preference;
use App\Models\Team;
use App\Models\User;
use App\Services\CrossPlatformIntelligenceService;
use App\Services\Intelligence\Collector;
use App\Services\Intelligence\ReferenceData;
use App\Services\Intelligence\SiteMeasures;
use App\Services\Metrics\ComputeMetrics;
use App\Services\Metrics\ServerSnapshotIngest;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

require __DIR__.'/../../vendor/autoload.php';
(require __DIR__.'/../../bootstrap/app.php')->make(Kernel::class)->bootstrap();
restore_exception_handler(); // so that a fault ends the script with an error, not with success
app()->isProduction() && exit('never in production');
$public = DB::connection(config('intelligence.connection'));
$platform = 'dot-projects';
foreach (array_keys((array) config('metrics.platforms')) as $key) {
    $platform = (string) $key;
    break;
}
$metric = (string) array_key_first((array) config("metrics.platforms.{$platform}.metrics"));

if (isset($argv[1])) {
    $n = (int) $argv[2];
    $id = json_decode($argv[4], true);
    $team = Team::findOrFail($id['team']);
    $owner = User::findOrFail($team->user_id);
    Auth::setUser($owner);
    $body = fn (string $at): array => ['platform' => $platform, 'taken_at' => $at, 'period' => 'day', 'metrics' => [$metric => 12, 'currency' => 'ZAR'], 'company_uuid' => $team->infodot_team_uuid];
    $person = fn (int $who): User => User::findOrFail($who);
    $sync = fn (User $user, array $teams) => app(SyncTeamsFromInfoDot::class)($user, ['teams' => $teams, 'current_team_uuid' => $teams[0]['uuid'] ?? null]);
    $visit = Request::create('/industries/mining', server: ['REMOTE_ADDR' => $id['address'] ?? "10.0.0.{$n}", 'HTTP_USER_AGENT' => 'Race']);
    $run = match ($argv[1]) {
        'person' => fn () => app(ProvisionUserFromInfoDot::class)->create("new{$id['team']}@example.test", 'New Person', $id['uuid']),
        'company' => fn () => $sync($person($id['people'][$n]), [['uuid' => $id['uuid'], 'name' => 'New company', 'role' => 'admin', 'entitled' => true]]),
        // The owner and the only other admin are both taken off the company in InfoDot and both open a page.
        'leave' => fn () => $sync($person($n % 2 ? $id['admin'] : $team->user_id), []),
        'snapshot' => fn () => is_array($said = app(ServerSnapshotIngest::class)->ingest($platform, $body($id['at']))) ? $said : throw new RuntimeException('not taken'),
        'compute' => fn () => app(ComputeMetrics::class)->forTeam($team),
        'dashboard' => function () use ($n): void {
            $panel = new DashboardBuilderPanel;
            $panel->newDashboardTitle = "Board {$n}";
            $panel->createDashboard();
        },
        'default' => fn () => (new DashboardBuilderPanel)->setDefault($id['boards'][$n]),
        'insight' => function () use ($team, $id, $n): void {
            // What a run does with one thing it found.
            $service = app(CrossPlatformIntelligenceService::class);
            $keep = new ReflectionMethod($service, 'execute');
            $engine = (string) $id['engine'];
            $keep->invoke($service, $team, $engine, ['label' => 'Race', 'produces' => []], [$id['platform']], IntelligenceEngineRun::withoutGlobalScopes()->findOrFail($id['runs'][$n]));
        },
        'visitor', 'visitors' => fn () => app(SiteMeasures::class)->record($visit),
        'click' => fn () => app(SiteMeasures::class)->referral('platform', "race-{$id['team']}"),
        'preference' => fn () => Preference::firstOrCreate(['user_id' => $owner->id], ['last_scan_at' => now()]),
        'alert' => fn () => Alert::query()->insertOrIgnore(['user_id' => $owner->id, 'kind' => 'movement', 'ref' => 'signal-1', 'title' => 'Gold', 'href' => 'https://example.test', 'created_at' => now()]),
        'collect' => function () use ($id): void {
            $source = Source::findOrFail($id['source']);
            $collector = new Collector($source, SourceRun::create(['source_id' => $source->id, 'started_at' => now(), 'status' => 'running']));
            foreach (range(1, 40) as $i) {
                $collector->observation(Indicator::findOrFail($id['indicator']), $id['place'], sprintf('%d-01-01', $id['from'] + $i), $i * 1.5);
            }
            $collector->flush();
            if (array_sum(array_intersect_key($collector->counts, ['created' => 1, 'unchanged' => 1])) !== 40) {
                throw new RuntimeException('counted '.json_encode($collector->counts));
            }
        },
    };
    DB::connection()->getPdo();
    $public->getPdo();
    $faults = 0;
    app('log')->listen(function () use (&$faults): void {
        $faults++; // counting visits never throws; a lost count is only written in the log
    });
    while (microtime(true) < (float) $argv[3]) {
        usleep(200);
    }
    $run();
    echo $faults > 0 && in_array($argv[1], ['visitor', 'visitors', 'click'], true) ? 'lost' : 'fine';
    exit(0);
}

/** @return array<string, int> what the six said */
function six(string $what, array $ids): array
{
    $start = sprintf('%.4F', microtime(true) + 1.2);
    $all = array_map(fn (int $n): Process => new Process([PHP_BINARY, __FILE__, $what, (string) $n, $start, json_encode($ids)],
        env: ['APP_ENV' => 'testing', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'null', 'MAIL_MAILER' => 'array', 'BROADCAST_CONNECTION' => 'null', 'ANTHROPIC_API_KEY' => 'none'], timeout: 60), range(0, 5));
    array_walk($all, fn (Process $p) => $p->start());
    array_walk($all, fn (Process $p) => $p->wait());

    return array_count_values(array_map(fn (Process $p): string => $p->isSuccessful() ? $p->getOutput() : 'ERROR '.trim(preg_replace('/\s+/', ' ', mb_substr($p->getErrorOutput().$p->getOutput(), 0, 300))), $all));
}

$bad = 0;
$say = function (string $what, int $round, bool $ok, array $said, string $found) use (&$bad): void {
    $ok = $ok && $said === ['fine' => 6];
    $bad += $ok ? 0 : 1;
    echo $ok ? 'ok   ' : 'FAIL ', "round {$round}, {$what}: {$found}; ", json_encode($said), "\n";
};
$uuid = fn (): string => (string) str()->uuid();
app(ReferenceData::class)->install();
$day = now()->toDateString();

for ($round = 1; $round <= 3; $round++) {
    $owner = User::factory()->create(['email' => 'race-'.$uuid().'@example.test']);
    $team = Team::forceCreate(['user_id' => $owner->id, 'name' => 'Race', 'personal_team' => false, 'infodot_team_uuid' => $uuid()]);
    $owner->forceFill(['current_team_id' => $team->id])->save();
    $ids = ['team' => $team->id];

    $said = six('person', $ids + ['uuid' => $uuid()]);
    $found = DB::table('users')->where('email', "new{$team->id}@example.test")->count();
    $say('one new person signs in on six screens', $round, $found === 1, $said, "{$found} account");

    $people = array_map(fn () => User::factory()->create(['email' => 'race-'.$uuid().'@example.test'])->id, range(0, 5));
    $said = six('company', $ids + ['people' => $people, 'uuid' => $new = $uuid()]);
    $made = DB::table('teams')->where('infodot_team_uuid', $new)->get();
    $found = $made->count() === 1 ? 1 + DB::table('team_user')->where('team_id', $made[0]->id)->count() : 0;
    $say('six people of a new company sign in', $round, $found === 6, $said, $made->count()." company, {$found} people");

    $said = six('snapshot', $ids + ['at' => now()->subHour()->startOfSecond()->toIso8601String()]);
    $found = [DataSource::withoutGlobalScopes()->where('team_id', $team->id)->count(), AnalyticsSnapshot::withoutGlobalScopes()->where('team_id', $team->id)->count()];
    $say('the first figures of a platform arrive six times', $round, $found === [1, 1], $said, "{$found[0]} source, {$found[1]} snapshot");

    $said = six('compute', $ids);
    $found = DB::table('computed_metrics')->where('team_id', $team->id)->count();
    $say('the figures are computed six times', $round, $found === 1, $said, "{$found} figure");

    $said = six('dashboard', $ids);
    $boards = DB::table('analytics_dashboards')->where('team_id', $team->id);
    $found = [$boards->count(), (clone $boards)->where('is_default', true)->count()];
    $say('six first dashboards', $round, $found === [6, 1], $said, "{$found[0]} dashboards, {$found[1]} opens first");

    $said = six('default', $ids + ['boards' => $boards->orderBy('id')->pluck('id')->all()]);
    $found = DB::table('analytics_dashboards')->where('team_id', $team->id)->where('is_default', true)->count();
    $say('six choose another first dashboard', $round, $found === 1, $said, "{$found} opens first");

    $engine = 'race';
    $found = [['title' => 'Sales fell', 'narrative' => 'Sales fell by 12.', 'platforms_involved' => [$platform], 'insight_type' => 'risk', 'severity' => 'warning', 'confidence' => 0.7]];
    $runs = array_map(fn () => IntelligenceEngineRun::create(['team_id' => $team->id, 'engine' => $engine, 'run_key' => $uuid(), 'status' => 'running', 'started_at' => now(), 'ai_candidates' => $found])->id, range(0, 5));
    $said = six('insight', $ids + ['engine' => $engine, 'platform' => $platform, 'runs' => $runs]);
    $found = DB::table('cross_platform_insights')->where('team_id', $team->id)->count();
    $say('six runs find the same thing', $round, $found === 1, $said, "{$found} insight");

    $said = six('preference', $ids);
    $found = DB::table('library_preferences')->where('user_id', $owner->id)->count();
    $say('the first choice of one person, six times', $round, $found === 1, $said, "{$found} choice");

    $said = six('alert', $ids);
    $found = DB::table('library_alerts')->where('user_id', $owner->id)->count();
    $say('one alert written six times', $round, $found === 1, $said, "{$found} alert");

    // The public library: counts are added up for the day, so each round looks at the difference.
    $count = fn (string $area, string $column): int => (int) $public->table('visits')->where('day', $day)->where('area', $area)->sum($column);
    $before = [$count('industries', 'views'), $count('_all', 'visitors')];
    $said = six('visitor', $ids + ['address' => "10.9.{$round}.".random_int(1, 250)]);
    $found = [$count('industries', 'views') - $before[0], $count('_all', 'visitors') - $before[1]];
    $say('one visitor opens six pages', $round, $found === [6, 1], $said, "{$found[0]} views, {$found[1]} visitor");

    $before = $count('industries', 'views');
    $said = six('visitors', $ids);
    $found = $count('industries', 'views') - $before;
    $say('six visitors at once', $round, $found === 6, $said, "{$found} views");

    $said = six('click', $ids);
    $found = (int) $public->table('referrals')->where('target', "race-{$team->id}")->sum('clicks');
    $say('six clicks on one link', $round, $found === 6, $said, "{$found} clicks");

    $source = Source::orderBy('id')->firstOrFail();
    $indicator = Indicator::where('source_id', $source->id)->first() ?? Indicator::firstOrFail();
    $from = 100 + (int) $public->table('observations')->where('indicator_id', $indicator->id)->count();
    $said = six('collect', $ids + ['source' => $source->id, 'indicator' => $indicator->id, 'place' => Geography::firstOrFail()->code, 'from' => 1800 + $from]);
    $found = $public->table('observations')->where('indicator_id', $indicator->id)->count() - $from + 100;
    $say('one source collected six times', $round, $found === 40, $said, "{$found} of 40 figures");

    $admin = User::factory()->create(['email' => 'race-'.$uuid().'@example.test']);
    $team->users()->attach($admin, ['role' => 'admin']);
    $said = six('leave', $ids + ['admin' => $admin->id]);
    $left = $team->fresh();
    $held = $left->suspended_at === null;
    $say('the owner and the only admin leave together', $round, ! $held && $left->users()->count() === 0, $said, $held ? 'the company still belongs to someone who left' : 'the company is kept, with nobody in it');
}
exit($bad === 0 ? 0 : 1);
