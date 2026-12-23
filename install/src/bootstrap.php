<?php

// Resolve env() exactly as the application does, without booting the CMS or DB.
if (is_readable(EVO_CORE_PATH . 'custom/.env')) {
    if (!is_file(EVO_CORE_PATH . 'vendor/autoload.php')) {
        http_response_code(503);
        exit('Missing core/vendor. Use the complete web distribution.');
    }
    require_once EVO_CORE_PATH . 'vendor/autoload.php';
    \Dotenv\Dotenv::createImmutable(EVO_CORE_PATH . 'custom')->load();
}
