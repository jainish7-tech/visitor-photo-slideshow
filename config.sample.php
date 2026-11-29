<?php
// Copy this file to config.php and edit. config.php is never committed.
// If config.php is missing, these sample values are used (demo PIN: 1234 - change it!).
return [
    'db' => [
        'host'     => '127.0.0.1',
        'port'     => 3306,
        'name'     => 'visitor_photo_slideshow',   // created automatically on first request
        'user'     => 'root',                      // XAMPP default
        'password' => '',                          // XAMPP default
    ],

    // password_hash() of the operator PIN. Generate one with:
    //   php -r "echo password_hash('your-pin', PASSWORD_DEFAULT);"
    'operator_pin_hash' => '$2y$10$4dVsLXKLjPYVvqVIP9P/juKDbTYjm05BfLt5sDVorPfKF79.MUO8.',
    'session_hours'     => 8,

    'max_file_mb'         => 10,    // per photo (also limited by php.ini upload_max_filesize)
    'max_files'           => 10,    // photos per upload
    'max_prior_slides'    => 30,    // most recent earlier photos replayed with a new upload
    'retention_days'      => 30,    // photos and idle visitors older than this are deleted; 0 = keep forever
    'queue_stale_minutes' => 30,    // queued slideshow jobs older than this are dropped
    'slide_duration_ms'   => 5000,
    'poll_interval_ms'    => 3000,

    'debug' => false,               // true shows exception messages in API errors
];
