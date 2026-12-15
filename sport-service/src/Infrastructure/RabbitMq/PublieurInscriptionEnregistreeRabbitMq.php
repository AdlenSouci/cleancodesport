<?php
namespace App\Infrastructure\RabbitMq;

use App\Application\InscriptionEnregistree;
use App\Application\PublierInscriptionEnregistree;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Message\AMQPMessage;
use PhpAmqpLib\Wire\AMQPTable;

final class PublieurInscriptionEnregistreeRabbitMq implements PublierInscriptionEnregistree
{
    private const EXCHANGE = 'sport.evenements';
    private const CLE_ROUTAGE = 'sport.inscription.enregistree';

    private bool $confirmee = false;
    private bool $refusee = false;
    private bool $sansRoutage = false;

    public function __construct(private AMQPChannel $canal)
    {
        $this->canal->exchange_declare(self::EXCHANGE, 'topic', false, true, false);
        $this->canal->confirm_select();
        $this->canal->set_ack_handler(function (AMQPMessage $message): void {
            $this->confirmee = true;
        });
        $this->canal->set_nack_handler(function (AMQPMessage $message): void {
            $this->refusee = true;
        });
        $this->canal->set_return_listener(function (
            int $code,
            string $texte,
            string $exchange,
            string $cleRoutage,
            AMQPMessage $message,
        ): void {
            $this->sansRoutage = true;
        });
    }

    public function publier(InscriptionEnregistree $evenement): void
    {
        $this->confirmee = false;
        $this->refusee = false;
        $this->sansRoutage = false;

        $message = new AMQPMessage(
            json_encode($evenement, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            [
                'content_type' => 'application/json',
                'delivery_mode' => AMQPMessage::DELIVERY_MODE_PERSISTENT,
                'message_id' => $evenement->eventId,
                'application_headers' => new AMQPTable(['x-attempt' => 1]),
            ],
        );

        $this->canal->basic_publish($message, self::EXCHANGE, self::CLE_ROUTAGE, true);
        $this->canal->wait_for_pending_acks_returns(5.0);

        if ($this->refusee) {
            throw new \RuntimeException('RabbitMQ a refusé la publication de l’événement.');
        }
        if ($this->sansRoutage) {
            throw new \RuntimeException('RabbitMQ n’a routé l’événement vers aucune file.');
        }
        if (!$this->confirmee) {
            throw new \RuntimeException('Aucune confirmation RabbitMQ reçue pour l’événement.');
        }
    }
}
