<?php

namespace App\Support;

/**
 * Tells a "the database cannot be reached right now" error (too many connections on the shared
 * hosting, MySQL restarting) apart from a real bug, so visitors get a calm "try again" page.
 */
class DatabaseDown
{
    private const SIGNS = [
        'Too many connections',
        'Operation not permitted',
        'No such file or directory',
        'Connection refused',
        'server has gone away',
        'Lost connection',
        'max_user_connections',
        'Connection timed out',
        'Resource temporarily unavailable',
    ];

    public static function is(\Throwable $e): bool
    {
        for ($x = $e; $x; $x = $x->getPrevious()) {
            if (!$x instanceof \PDOException && !$x instanceof \Illuminate\Database\QueryException) {
                continue;
            }
            $message = $x->getMessage();
            foreach (self::SIGNS as $sign) {
                if (stripos($message, $sign) !== false) {
                    return true;
                }
            }
            if (preg_match('/SQLSTATE\[(HY000|08\d{3})\] \[(1040|1203|2002|2006|2013)\]/', $message)) {
                return true;
            }
        }

        return false;
    }
}
