<?php

namespace App\Livewire\Analytics;

use App\Actions\Analytics\DisconnectPlatformAction;
use App\Models\DataSource;
use App\Models\Team;
use App\Services\Connect\SourceDirectory;
use App\Services\Metrics\MetricCatalogue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Lazy;
use Livewire\Component;

/**
 * Sources, with Dot Connect on (R-81): the list comes from InfoDot's registry and from the figures already held, so
 * there is nothing to connect by hand: no address, no secret. An owner or admin can still stop a platform's figures
 * and start them again; that choice is this company's and stays here.
 *
 * Loaded after the page, because the first look asks each platform whether it answers.
 */
#[Lazy]
class SourcesPanel extends Component
{
    /** Said beside the button when a check was asked for too soon. */
    public ?string $note = null;

    /** @return array{sources: list<array<string, mixed>>, checked_at: ?Carbon} */
    #[Computed]
    public function directory(): array
    {
        $team = $this->team();
        $directory = app(SourceDirectory::class);

        if (! $directory->checked($team)) {
            $directory->check($team);
        }

        return $directory->sources($team);
    }

    public function checkNow(): void
    {
        $team = $this->team();

        // One look every half minute is plenty; a held-down button must not become a flood of calls to other platforms.
        $ran = RateLimiter::attempt('sources-check:'.$team->id, 1, function () use ($team) {
            app(SourceDirectory::class)->check($team);

            return true;
        }, 30);
        $this->note = $ran === true ? null : 'Checked a moment ago. Try again in half a minute.';

        unset($this->directory);
    }

    public function stop(string $platform): void
    {
        Gate::authorize('manage-platforms');
        $team = $this->team();

        if (! app(MetricCatalogue::class)->hasPlatform($platform)) {
            return;
        }

        // The choice needs a row to live in: without one the next signed snapshot would quietly start the figures again.
        DataSource::withoutGlobalScopes()->firstOrCreate(
            ['team_id' => $team->id, 'platform' => $platform],
            ['display_name' => (string) app(MetricCatalogue::class)->platform($platform)['label'], 'status' => 'pending', 'config' => ['source_type' => 'registry']],
        );
        app(DisconnectPlatformAction::class)->handle($team, $platform);

        unset($this->directory);
    }

    public function resume(string $platform): void
    {
        Gate::authorize('create', DataSource::class);

        $source = DataSource::where('team_id', $this->team()->id)->where('platform', $platform)->where('status', 'disconnected')->first();
        $source?->forceFill(['status' => 'connected', 'connected_at' => $source->connected_at ?? now()])->save();

        unset($this->directory);
    }

    public function placeholder(): View
    {
        return view('livewire.analytics.sources-panel', ['loading' => true]);
    }

    public function render(): View
    {
        return view('livewire.analytics.sources-panel', ['loading' => false]);
    }

    private function team(): Team
    {
        $team = Auth::user()?->currentTeam;
        abort_unless(app(SourceDirectory::class)->available($team), 404);

        return $team;
    }
}
