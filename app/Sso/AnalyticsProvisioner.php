<?php

namespace App\Sso;

use App\Actions\Ecosystem\FollowInfoDotContext;
use App\Actions\Ecosystem\ProvisionUserFromInfoDot;
use App\Http\Middleware\EnsureCompanyEntitled;
use App\Http\Middleware\ReverifyWithInfoDot;
use App\Mail\SsoClaimCodeMail;
use App\Models\User;
use Dot\Connect\Exceptions\ConnectUnavailable;
use Dot\SsoClient\Contracts\UserProvisioner;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * What the shared sign-in package needs to know about Analytics' users table. Matching rules and the claim flow live in the
 * package; this class only reads and writes users. It never touches a password, a team membership, two-factor settings
 * or tokens.
 */
class AnalyticsProvisioner implements UserProvisioner
{
    public function findByUuid(string $uuid): ?Authenticatable
    {
        return User::query()->where('infodot_user_uuid', $uuid)->first();
    }

    public function findByEmail(string $email): ?Authenticatable
    {
        return User::query()->whereRaw('lower(email) = ?', [mb_strtolower(trim($email))])->first();
    }

    public function uuidOf(Authenticatable $user): ?string
    {
        return $user instanceof User ? $user->infodot_user_uuid : null;
    }

    public function hasVerifiedEmail(Authenticatable $user): bool
    {
        return $user instanceof User && $user->email_verified_at !== null;
    }

    public function link(Authenticatable $user, string $uuid): void
    {
        $user->forceFill(['infodot_user_uuid' => $uuid])->save();
    }

    public function confirmEmail(Authenticatable $user): void
    {
        if ($user instanceof User && $user->email_verified_at === null) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }
    }

    public function create(array $claims): ?Authenticatable
    {
        return app(ProvisionUserFromInfoDot::class)->create($claims['email'], $claims['name'], $claims['sub']);
    }

    public function afterSignIn(Authenticatable $user, array $claims): void
    {
        // The /auth/ecosystem receiver forgets the last person's personal-workspace answer on every sign-in; so does this.
        session()->forget(EnsureCompanyEntitled::PERSONAL);

        // The 12-hour InfoDot re-check (ReverifyWithInfoDot, when sso_only) counts from this sign-in: without the stamp a
        // fresh OIDC session would be signed out at once and sent round again.
        session()->put(ReverifyWithInfoDot::VERIFIED_AT, now()->getTimestamp());

        // R-81: with Connect on, the person's companies are read from InfoDot now, and they open in the business they are
        // working in. If InfoDot cannot be asked they land as before, and the next page asks again.
        if ($user instanceof User) {
            try {
                app(FollowInfoDotContext::class)($user, atSignIn: true);
                $user->unsetRelation('currentTeam');
            } catch (ConnectUnavailable $e) {
                Log::warning('Dot Connect: the business context could not be read at sign-in.', ['reason' => $e->reason]);
            }
        }

        // A person arriving without a valid current team lands on their personal team (as the receiver does). Company
        // teams are not in the OIDC token (phase 3/4); the legacy handoff still carries them.
        if ($user instanceof User && (! $user->currentTeam || ! $user->belongsToTeam($user->currentTeam))) {
            $team = $user->personalTeam() ?? $user->allTeams()->first();

            if ($team) {
                $user->switchTeam($team);
            }
        }
    }

    public function sendClaimCode(Authenticatable $user, string $code, int $minutes): void
    {
        if (! $user instanceof User) {
            return;
        }

        Mail::to($user->email)->send(new SsoClaimCodeMail($user->name, $code, $minutes));
    }
}
