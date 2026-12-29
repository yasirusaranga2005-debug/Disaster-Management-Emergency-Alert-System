<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

final class ReportLabel
{
    // Match only numbered test markers. Never expose the private report title.
    // This hint has no effect on verification, alert targeting or dispatch.
    public static function category(): \Illuminate\Contracts\Database\Query\Expression
    {
        $mysql = DB::connection()->getDriverName() === 'mysql';
        $conditions = [];
        foreach (['TEST','DEMO','DRILL'] as $prefix) {
            foreach (['',' ','-','_'] as $sep) {
                $lead = $prefix.$sep;
                $n = strlen($lead);
                $conditions[] = "(SUBSTR(UPPER(TRIM(i.title)),1,$n) = '$lead' AND SUBSTR(TRIM(i.title),".($n+1).",1) BETWEEN '0' AND '9')";
            }
        }
        $match = implode(' OR ', $conditions);
        $label = $mysql ? "CONCAT('Test · ', c.name)" : "'Test · ' || c.name";
        return DB::raw("CASE WHEN $match THEN $label ELSE c.name END AS category");
    }
}
