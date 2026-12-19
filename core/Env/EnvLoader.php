<?php

namespace Core\Env;

use Core\Constants\Constants;

class EnvLoader
{
    public static function init(): void
    {
        $envPath = Constants::rootPath()->join('.env');
        if (!is_file($envPath)) {
            return;
        }

        $envs = parse_ini_file($envPath);
        if (!is_array($envs)) {
            return;
        }

        foreach ($envs as $key => $value) {
            $_ENV[$key] = getenv($key) !== false ? getenv($key) : $value;
        }
    }
}
