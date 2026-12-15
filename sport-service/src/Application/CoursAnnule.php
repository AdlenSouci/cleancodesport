<?php
namespace App\Application;

final readonly class CoursAnnule implements \JsonSerializable
{
    /**
     * @param list<string> $inscritsIds
     * @param list<string> $listeAttenteIds
     */
    public function __construct(
        public string $eventId,
        public \DateTimeImmutable $occurredAt,
        public string $coursId,
        public string $coursIntitule,
        public array $inscritsIds,
        public array $listeAttenteIds,
    ) {
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return [
            'eventId' => $this->eventId,
            'occurredAt' => $this->occurredAt->format(\DateTimeInterface::ATOM),
            'coursId' => $this->coursId,
            'coursIntitule' => $this->coursIntitule,
            'inscritsIds' => $this->inscritsIds,
            'listeAttenteIds' => $this->listeAttenteIds,
        ];
    }
}
