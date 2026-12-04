<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Ends every signed-in session of a user: all Sanctum API tokens (the SPA and
 * apps use Bearer tokens) and any database web sessions. Used after a password
 * is reset, so a token issued with the old password stops working.
 */
final class SignOutEverywhere
{
    /** @return array{tokens: int, sessions: int} rows removed */
    public static function user(User $user): array
    {
        $tokens = $user->tokens()->delete();

        $sessions = 0;
        if (config('session.driver') === 'database') {
            $sessions = DB::table((string) config('session.table', 'sessions'))
                ->where('user_id', $user->getKey())
                ->delete();
        }

        return ['tokens' => (int) $tokens, 'sessions' => (int) $sessions];
    }
}
