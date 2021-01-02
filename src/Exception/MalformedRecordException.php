<?php

declare(strict_types=1);

namespace Vendor\StreamEtl\Exception;

use Throwable;

class MalformedRecordException extends EtlException
{
    /** @var mixed */
    private $rawRecord;

    private int $lineNumber;

    /**
     * @param mixed $rawRecord
     */
    public function __construct(
        string $message,
        $rawRecord = null,
        int $lineNumber = 0,
        int $code = 0,
        ?Throwable $previous = null
    ) {
        parent::__construct($message, $code, $previous);
        $this->rawRecord = $rawRecord;
        $this->lineNumber = $lineNumber;
    }

    /**
     * @return mixed
     */
    public function getRawRecord()
    {
        return $this->rawRecord;
    }

    public function getLineNumber(): int
    {
        return $this->lineNumber;
    }
}
