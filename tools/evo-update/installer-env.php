<?php

// The stock installer wraps its literal settings in env(). A custom environment
// requires a separate deployment profile so that both CLI and HTTP select the same DB.
function env($key, $default = null)
{
    if (getenv($key) !== false || isset($_ENV[$key]) || isset($_SERVER[$key])) {
        throw new RuntimeException("External database setting requires a custom deployment: $key");
    }
    return $default;
}
