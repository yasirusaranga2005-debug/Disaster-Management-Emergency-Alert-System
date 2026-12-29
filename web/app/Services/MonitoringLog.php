<?php

namespace App\Services;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

final class MonitoringLog
{
    public const ACCOUNT = [
        'profile_details'=>'Profile updated', 'profile_photo'=>'Profile photo changed',
        'profile_password'=>'Password changed', 'profile_email'=>'Sign-in email changed',
        'profile_devices'=>'Other sessions signed out',
        'login' => 'Signed in', 'logout' => 'Signed out', 'failed' => 'Sign-in failed',
        'registered' => 'Civilian registered', 'verified_email' => 'Email verified',
        'password' => 'Password reset', 'staff_created' => 'Staff account created',
        'enabled' => 'Staff enabled', 'disabled' => 'Staff disabled', 'role' => 'Staff role changed',
        'analytics' => 'Analytics CSV exported',
    ];
    public const ERRORS = [
        'database' => 'Database error', 'connection' => 'Connection error',
        'server' => 'Server error', 'application' => 'Application error',
        'demo' => 'Training event',
    ];

    // Only fixed event keys and stable account IDs. No request bodies, credentials or IP addresses.
    public static function account(string $action, ?int $actor, ?int $subject = null): void
    {
        if (!isset(self::ACCOUNT[$action])) {
            throw new \InvalidArgumentException('Unknown audit action.');
        }
        self::write('audit_logs', ['actor_id'=>$actor, 'action'=>$action, 'subject_id'=>$subject]);
    }

    public static function exception(Throwable $e): void
    {
        if ($e instanceof HttpExceptionInterface && $e->getStatusCode() < 500) return;
        $category = match (true) {
            $e instanceof QueryException, $e instanceof \PDOException => 'database',
            $e instanceof \Illuminate\Http\Client\ConnectionException => 'connection',
            $e instanceof HttpExceptionInterface => 'server',
            default => 'application',
        };
        $area = 'Application';
        if (app()->bound('request')) {
            $request = request();
            $area = match (true) {
                $request->routeIs('routing.monitor*') => 'Monitoring',
                $request->routeIs('routing.analytics*') => 'Analytics',
                $request->routeIs('routing.messages*') => 'Messages',
                $request->routeIs('alerts.*') => 'Local alerts',
                $request->routeIs('routing.*') => 'Operations',
                $request->routeIs('officer.reviews.*', 'reports.*', 'my-reports.*') => 'Reports',
                $request->routeIs('login*','logout','register*','staff.*','password.*') => 'Accounts',
                default => 'Application',
            };
        }
        self::write('system_error_logs', compact('category','area'));
    }

    public static function demo(): void
    {
        if (!app()->environment('local','testing')) throw new \LogicException('Local demo only.');
        self::write('system_error_logs', ['category'=>'demo','area'=>'Training']);
    }

    private static function write(string $table, array $row): void
    {
        try {
            DB::table($table)->insert($row + ['recorded_at'=>now('UTC')->format('Y-m-d H:i:s.u')]);
        } catch (Throwable $e) {
            // Avoid recursion and avoid breaking sign-in or masking the original error.
            error_log('DMEAS monitoring write failed for '.$table.'. Check connection, schema and grants.');
            if (($row['category'] ?? null) === 'demo') throw $e;
        }
    }
}
