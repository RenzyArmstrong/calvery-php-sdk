<?php

declare(strict_types=1);

namespace Calvery\Exception;

class Exception extends \RuntimeException {}

class ConfigError   extends Exception {}
class AuthError     extends Exception {}
class NotFound      extends Exception {}
class NetworkError  extends Exception {}
class ServerError   extends Exception {
    public int $statusCode;
    public function __construct(string $message, int $statusCode)
    {
        parent::__construct($message);
        $this->statusCode = $statusCode;
    }
}
class DecodeError   extends Exception {}
