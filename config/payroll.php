<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Background Payroll Runs
    |--------------------------------------------------------------------------
    |
    | A payroll run paying more employees than this is computed by a queued
    | job instead of inside the request, so a large company does not hit a
    | request timeout. Smaller runs stay synchronous and show their figures
    | immediately. A queue worker must be running for the larger ones.
    |
    | A run still marked as calculating after the stale window is treated as
    | abandoned (a worker that died mid-run) and may be started again.
    |
    */

    'queue_threshold' => (int) env('PAYROLL_QUEUE_THRESHOLD', 150),

    'stale_after_minutes' => (int) env('PAYROLL_RUN_STALE_MINUTES', 30),

];
