<?php
declare(strict_types=1);
namespace kirde\KobametalBot\Helpers;

/** The provider answered, but its extraction could not be decoded. */
final class MemoryExtractionException extends \RuntimeException
{
    public function __construct(string $message, public readonly array $usage=[])
    {
        parent::__construct($message);
    }
}
