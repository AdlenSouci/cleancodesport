<?php
namespace App\Infrastructure\Http;

final class Schemas
{
    public static function creerCours(): object
    {
        return (object) [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['intitule', 'places', 'debut'],
            'properties' => (object) [
                'intitule' => (object) ['type' => 'string', 'minLength' => 1, 'maxLength' => 200],
                'places' => (object) ['type' => 'integer'],
                'debut' => (object) ['type' => 'string', 'format' => 'date-time'],
            ],
        ];
    }

    public static function inscrireParticipant(): object
    {
        return (object) [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['participantId'],
            'properties' => (object) [
                'participantId' => self::uuid(),
            ],
        ];
    }

    /** Query GET /cours (aucun champ obligatoire ; champs inconnus refusés). */
    public static function pagination(): object
    {
        return (object) [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => (object) [
                'limit' => (object) ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
                'offset' => (object) ['type' => 'integer', 'minimum' => 0],
            ],
        ];
    }

    public static function identifiantCours(): object
    {
        return (object) [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['coursId'],
            'properties' => (object) [
                'coursId' => (object) ['type' => 'string', 'minLength' => 1],
            ],
        ];
    }

    public static function identifiantsInscription(): object
    {
        return (object) [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['coursId', 'participantId'],
            'properties' => (object) [
                'coursId' => (object) ['type' => 'string', 'minLength' => 1],
                'participantId' => self::uuid(),
            ],
        ];
    }

    private static function uuid(): object
    {
        return (object) [
            'type' => 'string',
            'format' => 'uuid',
        ];
    }
}