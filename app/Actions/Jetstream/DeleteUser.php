<?php

namespace App\Actions\Jetstream;

use App\Actions\Teams\ReleaseCompanyTeam;
use App\Models\Team;
use App\Models\User;
use App\Support\TakeTurns;
use Illuminate\Support\Facades\DB;
use Laravel\Jetstream\Contracts\DeletesTeams;
use Laravel\Jetstream\Contracts\DeletesUsers;

class DeleteUser implements DeletesUsers
{
    /**
     * Create a new action instance.
     */
    public function __construct(protected DeletesTeams $deletesTeams, protected ReleaseCompanyTeam $releaseCompanyTeam) {}

    /**
     * Delete the given user.
     *
     * Their personal team goes with them. A company team they own does NOT: the company's analytics belong to the
     * company, so an admin takes it over or, with nobody to take over, it is suspended with its data kept (EA-1, D-01).
     */
    public function delete(User $user): void
    {
        TakeTurns::on($user, function () use ($user) {
            // One of the people leaving a company at a time, or it could be handed to someone who is just leaving too.
            DB::table('teams')->whereIn('id', $user->unsetRelation('teams')->unsetRelation('ownedTeams')->allTeams()->pluck('id')->all())->orderBy('id')->lockForUpdate()->pluck('id');

            $this->deleteTeams($user);
            $user->deleteProfilePhoto();
            $user->tokens->each->delete();
            $user->notifications()->delete();
            if (config('session.driver') === 'database') {
                DB::connection(config('session.connection'))->table(config('session.table', 'sessions'))->where('user_id', $user->id)->delete();
            }
            $user->delete();
        }, $user);
    }

    /**
     * Delete the teams and team associations attached to the user.
     */
    protected function deleteTeams(User $user): void
    {
        $user->teams()->detach();

        foreach (Team::where('user_id', $user->id)->get() as $team) {
            if (ReleaseCompanyTeam::isCompanyTeam($team)) {
                $this->releaseCompanyTeam->release($team, $user);

                continue;
            }

            $this->deletesTeams->delete($team);
        }
    }
}
