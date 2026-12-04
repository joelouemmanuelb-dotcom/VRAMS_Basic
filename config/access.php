<?php

return [
    /*
    |--------------------------------------------------------------------------
    | VRAMS Basic access codes
    |--------------------------------------------------------------------------
    |
    | Store bcrypt hashes in the environment. Never put the plain security
    | codes in source control or frontend files.
    |
    */
    'admin_code_hash' => env('ADMIN_ACCESS_CODE_HASH'),
    'staff_code_hash' => env('STAFF_ACCESS_CODE_HASH'),
];
