<?php
// config/env.php
// Lightweight KEY=VALUE environment file loader for ProVendor.
// Reads /etc/provendor/env (or PROVENDOR_ENV_FILE) once per path, then falls
// back to process environment variables and finally the caller's default.

if (!function_exists('pv_env')) {
    /**
     * Read a configuration value from the ProVendor env file, process env, or default.
     */
    function pv_env(string $key, mixed $default = null): mixed
    {
        static $cache = [];

        $envFile = getenv('PROVENDOR_ENV_FILE');
        if ($envFile === false || $envFile === '') {
            $envFile = '/etc/provendor/env';
        }

        if (!array_key_exists($envFile, $cache)) {
            $parsed = [];
            if (is_file($envFile) && is_readable($envFile)) {
                $lines = file($envFile, FILE_IGNORE_NEW_LINES);
                if ($lines !== false) {
                    foreach ($lines as $line) {
                        $trimmed = trim($line);
                        if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                            continue;
                        }
                        if (str_starts_with($trimmed, 'export ')) {
                            $trimmed = ltrim(substr($trimmed, 7));
                        }
                        $eqPos = strpos($trimmed, '=');
                        if ($eqPos === false) {
                            continue;
                        }
                        $name = trim(substr($trimmed, 0, $eqPos));
                        if ($name === '') {
                            continue;
                        }
                        $val = trim(substr($trimmed, $eqPos + 1));
                        $len = strlen($val);
                        if ($len >= 2) {
                            $first = $val[0];
                            $last  = $val[$len - 1];
                            if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
                                $val = substr($val, 1, -1);
                                if ($first === '"') {
                                    $val = str_replace(['\\"', '\\\\'], ['"', '\\'], $val);
                                }
                            }
                        }
                        $parsed[$name] = $val;
                    }
                }
            }
            $cache[$envFile] = $parsed;
        }

        if (array_key_exists($key, $cache[$envFile])) {
            return $cache[$envFile][$key];
        }

        $proc = getenv($key);
        if ($proc !== false) {
            return $proc;
        }

        return $default;
    }
}
