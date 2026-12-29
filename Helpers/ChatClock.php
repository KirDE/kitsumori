<?php

declare(strict_types=1);

namespace kirde\KobametalBot\Helpers;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use kirde\KobametalBot\Bot;

/** One question and all its tool calls share the same instant, even across midnight. */
final readonly class ChatClock
{
    private DateTimeImmutable $now;
    private ?DateTimeZone $storage;

    public function __construct(string $zone, int $timestamp, ?string $storageZone = null)
    {
        $this->now = (new DateTimeImmutable('@' . $timestamp))->setTimezone(new DateTimeZone($zone));
        $this->storage = $storageZone === null ? null : new DateTimeZone($storageZone);
    }

    public static function forMessage(Bot $bot, array $message): self
    {
        $timestamp = (int)($message['date'] ?? time());
        return $bot->chatSettingsRepository()?->clock((int)$message['chat']['id'], $timestamp)
            ?? new self(date_default_timezone_get(), $timestamp);
    }

    public function context(?int $replyTimestamp = null): string
    {
        $zone = $this->now->getTimezone()->getName();
        $text = 'Current question time: ' . $this->now->format('Y-m-d H:i:s P') . " ($zone).\n"
            . 'Use the chat calendar for relative dates. Yesterday = ' . $this->now->modify('-1 day')->format('Y-m-d')
            . ', today = ' . $this->now->format('Y-m-d') . ', tomorrow = ' . $this->now->modify('+1 day')->format('Y-m-d')
            . ". Each day ends at the next local midnight.\n";
        if ($replyTimestamp !== null) {
            $text .= 'Directly replied-to Telegram message time: '
                . $this->now->setTimestamp($replyTimestamp)->format('Y-m-d H:i:s P') . ".\n";
        }
        return $text . $this->archiveNote() . "\n\n";
    }

    public function archiveNote(): string
    {
        $zone = $this->now->getTimezone()->getName();
        $filter = $this->storage === null
            ? 'The historical storage timezone is unknown. Date filters compare wall-clock values only.'
            : "Local $zone filters are converted to the configured database clock ({$this->storage->getName()}).";
        return $filter . ' Unzoned archive dates and periods are raw stored values. Legacy rows may use a different clock. '
            . 'Do not claim a local date or exact daily count when the source zone is uncertain.';
    }

    /** DATETIME has no zone. Only explicit offsets or Telegram epoch seconds prove an instant. */
    public function archiveTime(string $value): string
    {
        if (preg_match('/^\d{4}-\d\d-\d\d[T ]\d\d:\d\d:\d\d(?:Z|[+-]\d\d:\d\d)$/D', $value)) {
            $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:sP', str_replace('T', ' ', $value));
            if ($date && DateTimeImmutable::getLastErrors() === false) {
                return $date->setTimezone($this->now->getTimezone())->format('Y-m-d H:i:s P');
            }
        }
        return $value;
    }

    /** Convert each endpoint separately. A local day can span 23 or 25 hours. */
    public function storageBoundary(string $value): string
    {
        $value = match ($value) {
            'yesterday' => $this->now->modify('-1 day')->format('Y-m-d'),
            'today' => $this->now->format('Y-m-d'),
            'tomorrow' => $this->now->modify('+1 day')->format('Y-m-d'),
            default => $value,
        };
        $dateOnly = preg_match('/^\d{4}-\d\d-\d\d$/D', $value);
        $format = $dateOnly ? 'Y-m-d' : 'Y-m-d H:i:s';
        $date = DateTimeImmutable::createFromFormat('!' . $format, $value, $this->now->getTimezone());
        if (!$date || $date->format($format) !== $value) {
            throw new InvalidArgumentException('Invalid chat-local date');
        }
        return ($this->storage ? $date->setTimezone($this->storage) : $date)->format('Y-m-d H:i:s');
    }
}
