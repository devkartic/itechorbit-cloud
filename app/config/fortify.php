<?php

use Laravel\Fortify\Features;

return [
    'guard' => 'web',
    'passwords' => 'users',
    'username' => 'email',
    'email' => 'email',
    'lowercase_usernames' => true,
    'home' => '/dashboard',
    'prefix' => '',
    'domain' => config('cloud.dashboard_host'),
    'middleware' => ['web', 'throttle:authentication'],
    'limiters' => ['login' => 'login'],
    'views' => true,
    'features' => [Features::registration(), Features::resetPasswords(), Features::emailVerification(), Features::twoFactorAuthentication(['confirm' => true, 'confirmPassword' => true])],
];
