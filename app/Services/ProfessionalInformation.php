<?php

namespace App\Services;

use App\Models\User;
use App\Notifications\ProfessionalInformationReviewed;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class ProfessionalInformation
{
    public function submit(User $actor, ?string $title, ?string $credentials): void
    {
        DB::transaction(function () use ($actor, $title, $credentials): void {
            $user = User::whereKey($actor->getKey())->lockForUpdate()->firstOrFail();
            Gate::forUser($user)->authorize('professional-information-manage');
            $user->professional_title = $title ?: null;
            $user->professional_credentials = $credentials ?: null;
            if (! $user->isDirty(['professional_title', 'professional_credentials'])) {
                return;
            }
            $user->professional_status = filled($title) || filled($credentials) ? 'pending' : 'unverified';
            $user->professional_revision++;
            $user->professional_reviewed_by = null;
            $user->professional_reviewed_at = null;
            $user->save();
        }, 3);
    }

    public function review(User $actor, int $userId, int $revision, string $decision): void
    {
        DB::transaction(function () use ($actor, $userId, $revision, $decision): void {
            Gate::forUser($actor->fresh())->authorize('manage-accounts');
            abort_unless(in_array($decision, ['approved', 'rejected'], true), 422);
            $user = User::whereKey($userId)->lockForUpdate()->firstOrFail();
            abort_unless($user->role === 'Doctor', 403);
            if ($user->professional_status !== 'pending' || $user->professional_revision !== $revision) {
                throw ValidationException::withMessages(['professionalReview' => 'This submission has changed or was already reviewed. Refresh and review the current information.']);
            }
            $user->professional_status = $decision;
            $user->professional_reviewed_by = $actor->getKey();
            $user->professional_reviewed_at = now();
            $user->save();
            $user->notify(new ProfessionalInformationReviewed($decision, $user->professional_title, $user->professional_credentials));
        }, 3);
    }
}
