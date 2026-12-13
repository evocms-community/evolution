<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Current User Context TTL
    |--------------------------------------------------------------------------
    |
    | Number of seconds the user snapshot stored in the session is considered
    | fresh. Set to 0 to refresh on every load, or to -1 to keep the snapshot
    | until the user logs out.
    |
    */
    'ttl' => (int) env('CURRENT_USER_TTL', 300),
];
