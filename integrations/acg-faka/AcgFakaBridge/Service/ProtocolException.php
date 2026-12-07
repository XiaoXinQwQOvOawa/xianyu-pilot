<?php
declare(strict_types=1);

namespace App\Plugin\AcgFakaBridge\Service;

use RuntimeException;

/**
 * 可安全返回给调用方的业务异常。
 */
final class ProtocolException extends RuntimeException
{
    public int $bizCode;
    public string $errorKey;
    public array $extra;
    public int $httpStatus;

    public function __construct(string $message, int $bizCode, string $errorKey, array $extra = [], int $httpStatus = 200)
    {
        parent::__construct($message);
        $this->bizCode = $bizCode;
        $this->errorKey = $errorKey;
        $this->extra = $extra;
        $this->httpStatus = $httpStatus;
    }
}