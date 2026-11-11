<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Boom Name
    |--------------------------------------------------------------------------
    |
    | Set by `boom create` in a boom's .env. When it is set and the app runs in
    | the local environment, the app trusts OrbStack's HTTPS proxy so URLs are
    | generated with https://. Leave it unset everywhere else.
    |
    */

    'name' => env('BOOM_NAME'),

];
