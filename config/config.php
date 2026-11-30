<?php
// Default settings. Put machine-specific values and secrets (DB password,
// Gmail app password) in config/config.local.php, which is
// git-ignored and overrides anything here.
return [
    'db' => [
        'host' => '127.0.0.1',
        'port' => 3306,
        'name' => 'welldent',
        'user' => 'root',
        'pass' => '',
    ],

    'clinic' => [
        'name'     => 'Dental Wellness',
        'tagline'  => 'Naic Family Dental Clinic',
        'city'     => 'Cavite',
        'phone'    => '',
        'chairs'   => 1,
        'opens'    => '09:00',
        'closes'   => '17:00',
        'last_start' => '16:00', // latest time an appointment can be booked to start
    ],

    'timezone' => 'Asia/Manila',

    'security' => [
        'idle_minutes' => 0,     // sign out after this long without activity (0 = never)
        'force_https'  => false, // true once HTTPS is set up: plain http:// requests get redirected
        'debug'        => false, // true shows PHP errors on screen; keep false on the clinic machine
    ],

    'reminders' => [
        'send_time' => '08:00', // reminders go out at this time, one day before
        // {procedure} is also available, but leaving it out keeps health details off lock screens and shared phones.
        'template'  => 'Hi {first_name}, this is {clinic} reminding you of your appointment on {date} at {time}. Please call us if you need to reschedule.',
    ],

    'email' => [
        // 'log' writes messages to storage/outbox.log instead of sending them; 'smtp' sends them.
        'driver'     => 'log',
        'host'       => 'smtp.gmail.com',
        'port'       => 587,
        'encryption' => 'tls', // 'tls' (STARTTLS, port 587), 'ssl' (port 465) or '' (none)
        'username'   => '',    // the full Gmail address
        'password'   => '',    // a Gmail App Password, not the account password
        'from'       => '',    // defaults to username
        'from_name'  => 'Dental Wellness',
    ],
];