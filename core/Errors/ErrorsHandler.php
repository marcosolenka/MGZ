<?php

namespace Core\Errors;

use Core\Exceptions\HTTPException;

class ErrorsHandler
{
    public static function init(): void
    {
        new self();
    }

    private function __construct()
    {
        ob_start(); // Started capturing the buffer instead of sending it directly to the requester.
        set_exception_handler($this->exceptionHandler());
        set_error_handler($this->errorHandler());
    }

    private static function isApiRequest(): bool
    {
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '');
        return str_starts_with($uri, '/api');
    }

    private static function isProduction(): bool
    {
        $env = (string) ($_ENV['APP_ENV'] ?? getenv('APP_ENV') ?: 'development');
        return strtolower($env) === 'production';
    }

    private static function exceptionHandler(): callable
    {
        return function ($e) {
            if (ob_get_level() > 0) {
                ob_end_clean(); // Discard the buffered output
            }

            $status = $e instanceof HTTPException ? $e->getStatusCode() : 500;
            http_response_code($status);

            error_log(sprintf(
                '[MGZ EXCEPTION %d] %s: %s in %s:%d',
                $status,
                get_class($e),
                $e->getMessage(),
                $e->getFile(),
                $e->getLine()
            ));

            if (self::isApiRequest()) {
                header('Content-Type: application/json; charset=utf-8');
                $payload = ['error' => self::isProduction() ? 'Erro interno no servidor.' : $e->getMessage()];
                if (!self::isProduction()) {
                    $payload['exception'] = get_class($e);
                    $payload['file'] = $e->getFile();
                    $payload['line'] = $e->getLine();
                }
                echo json_encode($payload, JSON_UNESCAPED_UNICODE);
                return;
            }

            if (self::isProduction()) {
                echo '<h1>Erro interno no servidor</h1>';
                return;
            }

            echo <<<HTML
                <h1>{$e->getMessage()}</h1>
                <pre>
                Uncaught exception class: {get_class($e)}
                </pre>
                Message: <strong>{$e->getMessage()}</strong><br>
                File: {$e->getFile()}<br>
                Line: {$e->getLine()}<br>
                <br>
                Stack Trace: <br>
                <pre>
                    {$e->getTraceAsString()}
                </pre>
                HTML;
        };
    }

    private static function errorHandler(): callable
    {
        return function ($errorNumber, $errorStr, $file, $line) {
            if ((error_reporting() & $errorNumber) === 0) {
                return false;
            }

            if (ob_get_level() > 0) {
                ob_end_clean(); // Discard the buffered output
            }

            http_response_code(500);

            error_log(sprintf(
                '[MGZ PHP ERROR %d] %s in %s:%d',
                $errorNumber,
                $errorStr,
                $file,
                $line
            ));

            if (self::isApiRequest()) {
                header('Content-Type: application/json; charset=utf-8');
                $payload = ['error' => self::isProduction() ? 'Erro interno no servidor.' : $errorStr];
                if (!self::isProduction()) {
                    $payload['file'] = $file;
                    $payload['line'] = $line;
                }
                echo json_encode($payload, JSON_UNESCAPED_UNICODE);
                exit(1);
            }

            if (self::isProduction()) {
                echo '<h1>Erro interno no servidor</h1>';
                exit(1);
            }

            switch ($errorNumber) {
                case E_USER_ERROR:
                    echo <<<HTML
                        <b>ERROR</b> [$errorNumber] $errorStr<br>
                        Fatal error on line $line in file $file<br>
                        PHP {PHP_VERSION} ({PHP_OS})<br>
                        Aborting...<br>
                        HTML;
                    exit(1);
                case E_USER_WARNING:
                    echo "<b>WARNING</b> [$errorStr] $errorStr<br>";
                    break;
                case E_USER_NOTICE:
                    echo "<b>NOTICE</b> [$errorNumber] $errorStr<br>";
                    break;
            }

            echo <<<HTML
                <h1>$errorStr</h1>
                File: $file <br>
                Line: $line <br>
                <br>
                Stack Trace: <br>
                HTML;

            echo '<pre>';
            debug_print_backtrace();
            echo '</pre>';

            exit();
        };
    }
}
