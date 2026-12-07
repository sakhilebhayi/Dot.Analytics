<?php

namespace App\Services\Connect;

use App\Models\AnalyticsSnapshot;
use App\Models\DataSource;
use App\Models\Team;
use App\Services\Metrics\MetricCatalogue;
use Dot\Connect\Exceptions\ConnectUnavailable;
use Dot\Connect\Hub\Registry;
use Dot\Connect\Support\Connect;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Where a company's figures come from, as InfoDot's registry gives it (R-81): the platforms Dot.Analytics is allowed
 * to read a summary from, together with the platforms that already send this company figures. Nobody types an
 * address or handles a secret; a source is listed because InfoDot connects it, and it is absent when the platform
 * holds nothing for the company.
 *
 * Two different things are reported for each source and kept apart: whether its daily figures arrive here (from the
 * snapshots this app holds) and whether the platform answers when asked (a summary read, made on request and
 * remembered for a quarter of an hour). Figures still arrive by the daily snapshot; the summary read stores nothing.
 */
class SourceDirectory
{
    /** A daily snapshot older than this is late. */
    public const LATE_AFTER_HOURS = 36;

    private const CHECK_TTL_MINUTES = 15;

    public function __construct(private readonly Registry $registry, private readonly MetricCatalogue $catalogue) {}

    /** Off unless Dot Connect is on and the workspace is a company InfoDot knows. */
    public function available(?Team $team): bool
    {
        return Connect::enabled() && $team !== null && filled($team->infodot_team_uuid);
    }

    /**
     * @return array{sources: list<array{key: string, name: string, sends_figures: bool, figures: 'reporting'|'late'|'waiting'|'stopped'|'none', last_received_at: ?Carbon, figures_for: ?Carbon, reach: ?string, last_change_at: ?Carbon}>, checked_at: ?Carbon}
     */
    public function sources(Team $team): array
    {
        $rows = DataSource::withoutGlobalScopes()->where('team_id', $team->id)->get()->keyBy('platform');
        $granted = $this->granted();
        $check = $this->lastCheck($team);
        $latest = AnalyticsSnapshot::withoutGlobalScopes()->where('team_id', $team->id)
            ->selectRaw('data_source_id, max(taken_at) as taken_at')->groupBy('data_source_id')->pluck('taken_at', 'data_source_id');

        $sources = [];

        foreach (array_unique([...array_keys($granted), ...$rows->keys()->all()]) as $key) {
            $row = $rows->get($key);
            $reach = $check['answers'][$key] ?? null;
            $known = $this->catalogue->platform($key);

            // A platform that holds nothing for this company, and has never sent it a figure, is not one of its sources.
            if ($row === null && ($reach['state'] ?? null) === 'nothing_held') {
                continue;
            }

            // A row for a platform that can no longer report (a retired name) is history, not a source.
            if (! isset($granted[$key]) && $known === null) {
                continue;
            }

            $received = $row?->last_synced_at === null ? null : Carbon::instance($row->last_synced_at);
            $sources[] = [
                'key' => (string) $key,
                'name' => (string) ($known['label'] ?? $granted[$key] ?? $row->display_name ?? $key),
                'sends_figures' => $known !== null,
                'figures' => match (true) {
                    $known === null => 'none',
                    $row?->status === 'disconnected' => 'stopped',
                    $received === null => 'waiting',
                    $received->lt(now()->subHours(self::LATE_AFTER_HOURS)) => 'late',
                    default => 'reporting',
                },
                'last_received_at' => $received,
                'figures_for' => $row !== null && isset($latest[$row->id]) ? Carbon::parse($latest[$row->id]) : null,
                'reach' => isset($granted[$key]) ? ($reach['state'] ?? null) : null,
                'last_change_at' => isset($reach['last_change_at']) ? Carbon::parse($reach['last_change_at']) : null,
            ];
        }

        usort($sources, fn (array $a, array $b) => strcasecmp($a['name'], $b['name']));

        return ['sources' => $sources, 'checked_at' => isset($check['checked_at']) ? Carbon::parse($check['checked_at']) : null];
    }

    public function checked(Team $team): bool
    {
        return $this->lastCheck($team) !== [];
    }

    /** Ask every platform InfoDot connects whether it answers for this company. Remembered; nothing is stored from the answers but their state. */
    public function check(Team $team): void
    {
        $answers = [];

        foreach (array_keys($this->granted()) as $key) {
            $answers[$key] = $this->ask($key, (string) $team->infodot_team_uuid);
        }

        Cache::put($this->cacheKey($team), ['answers' => $answers, 'checked_at' => now()->toIso8601String()], now()->addMinutes(self::CHECK_TTL_MINUTES));
    }

    /**
     * The platforms InfoDot lets Dot.Analytics read a summary from: key => name.
     *
     * @return array<string, string>
     */
    private function granted(): array
    {
        $me = Connect::platform();
        $granted = [];

        foreach ($this->registry->all() as $platform) {
            $key = (string) ($platform['key'] ?? '');

            if ($key !== '' && $key !== $me && preg_match('/^[a-z0-9_-]{1,40}$/', $key) === 1 && in_array('summary.read', $this->registry->scopesFor($me, $key), true)) {
                $granted[$key] = (string) ($platform['name'] ?? $key);
            }
        }

        return $granted;
    }

    /** @return array{state: 'answering'|'nothing_held'|'not_offered'|'not_answering'|'sharing_stopped', last_change_at?: string} */
    private function ask(string $platform, string $company): array
    {
        try {
            // The pass names the company, so InfoDot can refuse it when the company has stopped this platform sharing with us.
            $answer = Connect::call($platform, ['summary.read'], null, $company)->get('/summary', ['company' => $company]);
        } catch (ConnectUnavailable|ConnectionException $e) {
            if ($e instanceof ConnectUnavailable && $e->reason === 'invalid_grant') {
                return ['state' => 'sharing_stopped'];
            }

            Log::notice('A source did not answer a summary read.', ['platform' => $platform, 'reason' => $e instanceof ConnectUnavailable ? $e->reason : 'unreachable']);

            return ['state' => 'not_answering'];
        }

        if ($answer->successful()) {
            $changed = $answer->json('summary.last_change_at');

            return ['state' => 'answering'] + (is_string($changed) && strtotime($changed) !== false ? ['last_change_at' => $changed] : []);
        }

        return ['state' => match ($answer->status()) {
            404 => 'nothing_held',
            501 => 'not_offered',
            default => 'not_answering',
        }];
    }

    /** @return array{answers?: array<string, array{state: string, last_change_at?: string}>, checked_at?: string} */
    private function lastCheck(Team $team): array
    {
        $check = Cache::get($this->cacheKey($team));

        return is_array($check) && isset($check['answers'], $check['checked_at']) ? $check : [];
    }

    private function cacheKey(Team $team): string
    {
        return 'connect-sources:'.$team->id;
    }
}
