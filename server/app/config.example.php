<?php
// Copy to config.php on the server (never commit config.php).
return [
    'app_url' => 'https://facubooth.zerosolutions.cl',
    'db' => ['host' => 'localhost', 'name' => 'CPANELUSER_facubooth', 'user' => 'CPANELUSER_fb', 'pass' => 'CHANGE_ME'],
    'app_secret' => 'CHANGE_ME_LONG_RANDOM',
    'setup_token' => 'CHANGE_ME',
    'mail' => ['transport' => 'mail', 'from' => 'Facubooth <noreply@zerosolutions.cl>', 'reply_to' => 'hola@zerosolutions.cl'],
];
