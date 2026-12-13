<?php

namespace BinktermPHP\Reactions;

/**
 * Thrown by ReactionManager when a reaction request is refused.
 */
class ReactionException extends \RuntimeException
{
    /** @var string Translation key under errors.reactions.* */
    private string $errorCode;

    /**
     * @param string $errorCode Translation key (errors.reactions.*)
     * @param string $message   Human-readable fallback message
     * @param int    $status    HTTP status code to return
     */
    public function __construct(string $errorCode, string $message, int $status = 400)
    {
        parent::__construct($message, $status);
        $this->errorCode = $errorCode;
    }

    /**
     * @return string Translation key for the error
     */
    public function getErrorCode(): string
    {
        return $this->errorCode;
    }

    /**
     * @return int HTTP status code
     */
    public function getStatus(): int
    {
        return $this->getCode();
    }
}
