<?php

declare(strict_types=1);

namespace SiloKit\Mcp;

/**
 * The application refused the call for a reason of its own (D73 MC2: tools are the application's handlers), such as
 * a spending limit or an unknown vendor. It becomes a tool result with `isError`, this code and message, as a SiloKit
 * error does, so the agent can tell the person why. Anything else thrown stays "Something went wrong", never a trace.
 */
final class ToolRefused extends \RuntimeException
{
    private const CODE = '/^[A-Z][A-Z0-9_]{1,63}$/D';

    /** @param string $refusal the application's own code, UPPER_SNAKE_CASE (LIMIT_REACHED) */
    public function __construct(public readonly string $refusal, string $message, ?\Throwable $previous = null)
    {
        if (preg_match(self::CODE, $refusal) !== 1) {
            throw new \InvalidArgumentException("A refusal code is UPPER_SNAKE_CASE: '{$refusal}'.");
        }
        parent::__construct($message, 0, $previous);
    }
}
