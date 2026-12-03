<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

final class HostedCredits
{
    public static function balance(): int
    {
        $purchased = DB::table('hosted_credit_orders as orders')
            ->leftJoin('hosted_payment_holds as holds', 'holds.stripe_payment_intent', '=', 'orders.stripe_payment_intent')
            ->where('orders.livemode', (bool) config('hosted.stripe_live'))
            ->whereNotNull('orders.paid_at')->whereNull('holds.stripe_payment_intent')->sum('orders.credits');

        return (int) $purchased - DB::table('hosted_credit_usage')->where('livemode', (bool) config('hosted.stripe_live'))->count();
    }

    public static function covers(string $migration): bool
    {
        return ! HostedWorkspace::enabled() || self::charged($migration) || self::balance() > 0;
    }

    public static function charged(string $migration): bool
    {
        return DB::table('hosted_credit_usage')->where('livemode', (bool) config('hosted.stripe_live'))
            ->where('migration_id', $migration)->exists();
    }

    /** Call in the same SQLite transaction as a successful copy claim. */
    public static function recordClaim(string $migration): void
    {
        if (HostedWorkspace::enabled()) {
            DB::table('hosted_credit_usage')->insertOrIgnore([
                'migration_id' => $migration, 'livemode' => (bool) config('hosted.stripe_live'), 'created_at' => now(),
            ]);
        }
    }
}
