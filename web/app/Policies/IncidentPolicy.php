<?php

namespace App\Policies;

use App\Models\Incident;
use App\Models\User;

class IncidentPolicy
{
    public function reviewAny(User $user): bool
    {
        return $user->isReviewOfficer();
    }

    public function review(
        User $user,
        Incident $incident
    ): bool {
        return $incident->exists &&
            Incident::pendingReviewFor($user)
                ->whereKey($incident->getKey())
                ->exists();
    }
}