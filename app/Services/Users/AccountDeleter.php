<?php

namespace App\Services\Users;

use App\Models\User\User;
use Illuminate\Support\Facades\DB;

/**
 * A student deletes their own account (website Settings → Delete account, the mobile apps' Delete account —
 * App Store 5.1.1(v), Google Play): their exam attempts with every answer go too, then the user row.
 * attempts.user_id and the attempt child tables are RESTRICT foreign keys, so they are removed first.
 * Staff and center accounts are not deleted this way (canDelete).
 */
class AccountDeleter
{
    public function canDelete(User $user): bool
    {
        return ! $user->isStaff() && ! $user->isSuperAdmin();
    }

    public function delete(User $user): void
    {
        DB::transaction(function () use ($user) {
            $attemptIds = DB::table('attempts')->where('user_id', $user->id)->pluck('id');

            foreach ($attemptIds->chunk(200) as $ids) {
                $partIds = DB::table('attempt_parts')->whereIn('attempt_id', $ids)->pluck('id');
                foreach ($partIds->chunk(500) as $parts) {
                    $answerIds = DB::table('attempt_answers')->whereIn('attempt_part_id', $parts)->pluck('id');
                    foreach ($answerIds->chunk(1000) as $answers) {
                        DB::table('attempt_answer_options')->whereIn('attempt_answer_id', $answers)->delete();
                    }
                    DB::table('attempt_answers')->whereIn('attempt_part_id', $parts)->delete();
                }
                DB::table('attempt_parts')->whereIn('attempt_id', $ids)->delete();
                DB::table('attempt_types')->whereIn('attempt_id', $ids)->delete();
                DB::table('attempt_violations')->whereIn('attempt_id', $ids)->delete();
                DB::table('attempts')->whereIn('id', $ids)->delete();
            }

            $user->tokens()->delete();
            $user->roles()->detach();
            $user->delete();
        });
    }
}
