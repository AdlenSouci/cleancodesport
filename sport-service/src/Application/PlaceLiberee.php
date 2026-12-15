<?php
namespace App\Application;

final readonly class PlaceLiberee implements \JsonSerializable
{
    public function __construct(
        public string $eventId,
        public \DateTimeImmutable $occurredAt,
        public string $coursId,
        public string $coursIntitule,
        public string $participantLibereId,
        public ?string $premierEnAttenteId,
    ) {
    }

    /** @return array<string, string|null> */
    public function jsonSerialize(): array
    {
        return [
            'eventId' => $this->eventId,
            'occurredAt' => $this->occurredAt->format(\DateTimeInterface::ATOM),
            'coursId' => $this->coursId,
            'coursIntitule' => $this->coursIntitule,
            'participantLibereId' => $this->participantLibereId,
            'premierEnAttenteId' => $this->premierEnAttenteId,
        ];
    }
}
