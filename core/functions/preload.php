<?php

if (!function_exists('evolutionCMS')) {
    /**
     * @return DocumentParser
     */
    function evo()
    {
        if (!defined('MODX_CLASS')) {
            if (!class_exists('\DocumentParser')) {
                throw new RuntimeException('MODX_CLASS not defined and EvolutionCMS\Core class not exists');
            }
            define('MODX_CLASS', '\DocumentParser');
        }

        static $modx = null;
        if ($modx === null) {
            if (isset($GLOBALS['modx']) && is_object($GLOBALS['modx'])) {
                $modx = $GLOBALS['modx'];
            } else {
                try {
                    $obj = new ReflectionClass(MODX_CLASS);
                    $modx = $obj->newInstanceWithoutConstructor()->getInstance();
                    $GLOBALS['modx'] = $modx;
                } catch (ReflectionException $exception) {
                    echo $exception->getMessage();
                    exit($exception->getCode());
                }
            }
        }

        if (IN_MANAGER_MODE == true && IN_INSTALL_MODE == false  && MODX_API_MODE != true) {
            // attempt to foil some simple types of CSRF attacks
            if ((int)$modx->getConfig('validate_referer') !== 0) {
                if (isset($_SERVER['HTTP_REFERER'])) {

                    $referer = $_SERVER['HTTP_REFERER'];

                    if (!empty($referer)) {
                        if (!preg_match('/^' . preg_quote(MODX_SITE_URL, '/') . '/i', $referer)) {
                            $modx->webAlertAndQuit(
                                "A possible CSRF attempt was detected from referer: {$referer}.",
                                "/" . MGR_DIR . "/index.php"
                            );
                        }
                    } else {
                        $modx->webAlertAndQuit(
                            "A possible CSRF attempt was detected. No referer was provided by the client.",
                            "/" . MGR_DIR . "/index.php"
                        );
                    }
                } else {

                    if (mb_strtoupper($_SERVER['REQUEST_METHOD']) !== 'GET') {
                        $modx->webAlertAndQuit(
                            "A possible CSRF attempt was detected. No referer was provided by the server.",
                            "/" . MGR_DIR . "/index.php"
                        );
                    }

                }
            }
        }

        return $modx;
    }
}

if (!function_exists('evolutionCMS')) {
    /**
     * @return DocumentParser
     */
    function evolutionCMS()
    {
        return evo();
    }
}

if (!function_exists('db')) {
    /**
     * @return DocumentParser
     */
    function db()
    {
        return evolutionCMS()->getDatabase();
    }
}

if (!function_exists('genEvoSessionName')) {
    /**
     * @return string
     */
    function genEvoSessionName()
    {
        $_ = crc32(__FILE__);
        $_ = sprintf('%u', $_);

        return 'evo' . base_convert($_, 10, 36);
    }
}

if (!function_exists('startCMSSession')) {
    /**
     * @return void
     */
    function startCMSSession()
    {
        if (is_cli()) {
            return;
        }
        if (defined('NO_SESSION') && !(defined('IN_MANAGER_MODE') && IN_MANAGER_MODE)) {
            return;
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');

        session_name(SESSION_COOKIE_NAME);
        session_cache_limiter('');

        $https = $_SERVER['HTTPS'] ?? '';
        $forwardedProto = strtolower(trim(explode(',', $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')[0]));
        $serverPort = (int)($_SERVER['HTTP_X_FORWARDED_PORT'] ?? $_SERVER['SERVER_PORT'] ?? 0);
        $secure = ($https !== '' && strtolower((string)$https) !== 'off')
            || $forwardedProto === 'https'
            || $serverPort === (int)HTTPS_PORT;

        session_set_cookie_params([
            'lifetime' => 0,
            'path' => SESSION_COOKIE_PATH !== '' ? SESSION_COOKIE_PATH : MODX_BASE_URL,
            'domain' => SESSION_COOKIE_DOMAIN,
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);

        if (SESSION_STORAGE === 'redis') {
            if (!class_exists('Redis')) {
                error_log('Redis session storage is configured, but the Redis extension is not available');
            } else {
                $redis = new Redis();
                try {
                    if (!$redis->connect(
                        REDIS_HOST,
                        REDIS_PORT,
                        env('REDIS_TIMEOUT', 60),
                        null,
                        0,
                        0,
                        ['auth' => [env('REDIS_USER', null), env('REDIS_PASS', null)]]
                    )) {
                        error_log('Unable to connect to Redis for session storage');
                    } elseif (!$redis->select(env('REDIS_SESSION_DATABASE', 0))) {
                        error_log('Unable to select Redis database for session storage');
                    } else {
                        $handler = new \suffi\RedisSessionHandler\RedisSessionHandler($redis);
                        session_set_save_handler($handler);
                    }
                } catch (RedisException $exception) {
                    error_log('Unable to initialize Redis session handler: ' . $exception->getMessage());
                } catch (\Exception $exception) {
                    error_log('Unable to initialize Redis session handler: ' . $exception->getMessage());
                }
            }
        }

        if (!session_start()) {
            throw new RuntimeException('Unable to start session');
        }

        if (!isset($_SESSION['modx.session.created.time'])) {
            $_SESSION['modx.session.created.time'] = $_SERVER['REQUEST_TIME'] ?? time();
        }
    }
}

if (!function_exists('modx_sanitize_gpc')) {
    /**
     * @param array|string $values
     * @param int $depth
     * @return array|string
     */
    function modx_sanitize_gpc(&$values, $depth = 0)
    {
        if (200 < $depth) {
            exit('GPC Array nested too deep!');
        }

        if (!is_array($values)) {
            return getSanitizedValue($values);
        }

        $depth++;
        foreach ($values as $key => $value) {
            if (is_array($value)) {
                modx_sanitize_gpc($value, $depth);
            } else {
                $values[$key] = getSanitizedValue($value);
            }
        }

        return $values;
    }
}

if (!function_exists('getSanitizedValue')) {
    /**
     * @param string $value
     * @return string
     */
    function getSanitizedValue($value = '')
    {
        if (empty($value)) {
            return $value;
        }

        $brackets = explode(' ', '[[ ]] [! !] [* *] [( )] {{ }} [+ +] [~ ~] [^ ^]');
        foreach ($brackets as $bracket) {
            if (strpos($value, $bracket) === false) {
                continue;
            }
            $sanitizedBracket = str_replace(
                '#',
                MODX_SANITIZE_SEED,
                sprintf('#%s#%s#', substr($bracket, 0, 1), substr($bracket, 1, 1))
            );
            $value = str_replace($bracket, $sanitizedBracket, $value);
        }
        $value = str_ireplace('<script', 'sanitized_by_modx<s cript', $value);
        $value = preg_replace('/&#(\d+);/', 'sanitized_by_modx& #$1', $value);

        return $value;
    }
}
if (!function_exists('removeSanitizeSeed')) {
    /**
     * @param string $string
     * @return string
     */
    function removeSanitizeSeed($string = '')
    {
        if (!$string || strpos($string, MODX_SANITIZE_SEED) === false) {
            return $string;
        }

        return str_replace(MODX_SANITIZE_SEED, '', $string);
    }
}
