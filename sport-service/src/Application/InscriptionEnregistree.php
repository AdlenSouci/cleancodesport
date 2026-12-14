<?php
namespace App\Application;

final readonly class InscriptionEnregistree implements \JsonSerializable
{
    public function __construct(
        public string $eventId,
        public \DateTimeImmutable $occurredAt,
        public string $coursId,
        public string $coursIntitule,
        public string $participantId,
        public string $statut,
    ) {
    }

    /** @return array<string, string> */
    public function jsonSerialize(): array
    {
        return [
            'eventId' => $this->eventId,
            'occurredAt' => $this->occurredAt->format(\DateTimeInterface::ATOM),
            'coursId' => $this->coursId,
            'coursIntitule' => $this->coursIntitule,
            'participantId' => $this->participantId,
            'statut' => $this->statut,
        ];
    }
}
