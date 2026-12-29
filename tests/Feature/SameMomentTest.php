<?php

namespace Tests\Feature;

use App\Actions\Ecosystem\ProvisionUserFromInfoDot;
use App\Livewire\Analytics\DashboardBuilderPanel;
use App\Models\AnalyticsDashboard;
use App\Models\AuditLog;
use App\Models\DataSource;
use App\Models\Intelligence\Item;
use App\Models\Intelligence\Source;
use App\Models\Intelligence\SourceRun;
use App\Models\Team;
use App\Models\User;
use App\Services\Intelligence\Collector;
use App\Services\Intelligence\ReferenceData;
use App\Support\TakeTurns;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use PDOException;
use Tests\TestCase;

/**
 * What the second of two people in the same moment gets, and what a stricter database would refuse. The moment itself, with six processes, is
 * tests/fixtures/analytics-race.php.
 */
class SameMomentTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_account_made_on_another_screen_a_moment_ago_is_used(): void
    {
        $uuid = '11111111-1111-4111-8111-111111111111';
        $made = app(ProvisionUserFromInfoDot::class)->create('new@example.test', 'New Person', $uuid);

        $this->assertTrue($made->is(app(ProvisionUserFromInfoDot::class)->create('new@example.test', 'New Person', $uuid)));
        // The same address with another InfoDot identity is not the same person.
        $this->assertThrows(fn () => app(ProvisionUserFromInfoDot::class)->create('new@example.test', 'Someone', '22222222-2222-4222-8222-222222222222'));
    }

    public function test_an_address_belongs_to_one_person_accents_included(): void
    {
        $jose = User::factory()->create(['email' => 'jose@example.test']);

        $this->assertTrue($jose->is(User::whoHasTheAddress(' JOSE@example.test ')));
        $this->assertNull(User::whoHasTheAddress('josé@example.test'));
    }

    public function test_exactly_one_dashboard_opens_first(): void
    {
        $owner = User::factory()->create();
        $team = Team::forceCreate(['user_id' => $owner->id, 'name' => 'Northwind', 'personal_team' => false]);
        $owner->forceFill(['current_team_id' => $team->id])->save();
        $panel = Livewire::actingAs($owner->fresh())->test(DashboardBuilderPanel::class);

        $panel->set('newDashboardTitle', 'Sales')->call('createDashboard')->assertHasNoErrors();
        $panel->set('newDashboardTitle', 'Costs')->call('createDashboard')->assertHasNoErrors();
        $this->assertSame(['Sales'], AnalyticsDashboard::where('is_default', true)->pluck('title')->all());

        $panel->call('setDefault', AnalyticsDashboard::where('title', 'Costs')->value('id'));
        $this->assertSame(['Costs'], AnalyticsDashboard::where('is_default', true)->pluck('title')->all());
    }

    public function test_a_publisher_s_long_or_undated_entry_does_not_stop_the_collection(): void
    {
        app(ReferenceData::class)->install();
        $source = Source::query()->firstOrFail();
        $collector = new Collector($source, SourceRun::create(['source_id' => $source->id, 'started_at' => now(), 'status' => 'running']));
        $yesterday = Carbon::now()->subDay();

        $this->assertNull($collector->item('news', 'No date', 'https://example.test/undated', Carbon::createFromTimestamp(0)));
        $this->assertNull($collector->item('news', 'Too long', 'https://example.test/'.str_repeat('a', 1000), $yesterday));
        $kept = $collector->item('news', 'Long number', 'https://example.test/one', $yesterday, null, str_repeat('n', 400));

        $this->assertInstanceOf(Item::class, $kept);
        $this->assertSame(hash('sha256', str_repeat('n', 400)), $kept->external_id);
    }

    public function test_a_very_long_browser_name_does_not_stop_a_change_from_being_recorded(): void
    {
        $owner = User::factory()->create();
        $team = Team::forceCreate(['user_id' => $owner->id, 'name' => 'Northwind', 'personal_team' => false]);
        request()->headers->set('User-Agent', str_repeat('é', 400));

        DataSource::factory()->create(['team_id' => $team->id])->delete();

        $this->assertSame(255, mb_strlen((string) AuditLog::withoutGlobalScopes()->latest('id')->firstOrFail()->user_agent));
    }

    /** On a database of its own: inside another transaction, as every other test here is, nothing is tried again. */
    public function test_a_change_the_database_ends_starts_again_and_is_saved(): void
    {
        config(['database.connections.turns' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        $default = DB::getDefaultConnection();
        DB::setDefaultConnection('turns');

        try {
            Schema::create('things', function ($table) {
                $table->id();
                $table->string('name');
            });
            $thing = new class extends Model
            {
                protected $table = 'things';

                protected $guarded = [];

                public $timestamps = false;
            };
            $thing->fill(['name' => 'old'])->save();
            $tries = 0;

            TakeTurns::on($thing, function () use ($thing, &$tries) {
                $thing->update(['name' => 'new']);
                if (++$tries === 1) {
                    throw new QueryException('turns', 'update things', [], new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction'));
                }
            }, $thing);

            $this->assertSame(2, $tries);
            $this->assertSame('new', DB::table('things')->value('name'));
        } finally {
            DB::setDefaultConnection($default);
            DB::purge('turns');
        }
    }
}
