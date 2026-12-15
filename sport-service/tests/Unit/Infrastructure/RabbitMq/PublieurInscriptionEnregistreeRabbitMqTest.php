<?php
namespace Tests\Unit\Infrastructure\RabbitMq;

use App\Application\InscriptionEnregistree;
use App\Infrastructure\RabbitMq\PublieurInscriptionEnregistreeRabbitMq;
use PHPUnit\Framework\TestCase;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Message\AMQPMessage;

final class PublieurInscriptionEnregistreeRabbitMqTest extends TestCase
{
    public function test_publie_un_message_persistant_et_attend_la_confirmation(): void
    {
        $messagePublie = null;
        $canal = $this->canalAvecResultat('ack', $messagePublie);
        $evenement = $this->evenement();

        (new PublieurInscriptionEnregistreeRabbitMq($canal))->publier($evenement);

        self::assertInstanceOf(AMQPMessage::class, $messagePublie);
        self::assertSame(
            [
                'eventId' => $evenement->eventId,
                'occurredAt' => $evenement->occurredAt->format(\DateTimeInterface::ATOM),
                'coursId' => $evenement->coursId,
                'coursIntitule' => $evenement->coursIntitule,
                'participantId' => $evenement->participantId,
                'statut' => $evenement->statut,
            ],
            json_decode($messagePublie->getBody(), true, 512, JSON_THROW_ON_ERROR),
        );

        $proprietes = $messagePublie->get_properties();
        self::assertSame('application/json', $proprietes['content_type']);
        self::assertSame(AMQPMessage::DELIVERY_MODE_PERSISTENT, $proprietes['delivery_mode']);
        self::assertSame($evenement->eventId, $proprietes['message_id']);
        self::assertSame(1, $proprietes['application_headers']->getNativeData()['x-attempt']);
    }

    public function test_une_confirmation_negative_est_signalee(): void
    {
        $messagePublie = null;
        $canal = $this->canalAvecResultat('nack', $messagePublie);
        $publieur = new PublieurInscriptionEnregistreeRabbitMq($canal);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('RabbitMQ a refusé');

        $publieur->publier($this->evenement());
    }

    public function test_un_message_non_route_est_signale(): void
    {
        $messagePublie = null;
        $canal = $this->canalAvecResultat('return', $messagePublie);
        $publieur = new PublieurInscriptionEnregistreeRabbitMq($canal);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('aucune file');

        $publieur->publier($this->evenement());
    }

    private function canalAvecResultat(string $resultat, ?AMQPMessage &$messagePublie): AMQPChannel
    {
        $canal = $this->createMock(AMQPChannel::class);
        $gestionnaires = [];

        $canal->expects(self::once())
            ->method('exchange_declare')
            ->with('sport.evenements', 'topic', false, true, false);
        $canal->expects(self::once())->method('confirm_select');
        $canal->expects(self::once())
            ->method('set_ack_handler')
            ->willReturnCallback(static function (callable $gestionnaire) use (&$gestionnaires): void {
                $gestionnaires['ack'] = $gestionnaire;
            });
        $canal->expects(self::once())
            ->method('set_nack_handler')
            ->willReturnCallback(static function (callable $gestionnaire) use (&$gestionnaires): void {
                $gestionnaires['nack'] = $gestionnaire;
            });
        $canal->expects(self::once())
            ->method('set_return_listener')
            ->willReturnCallback(static function (callable $gestionnaire) use (&$gestionnaires): void {
                $gestionnaires['return'] = $gestionnaire;
            });
        $canal->expects(self::once())
            ->method('basic_publish')
            ->with(
                self::callback(static function (AMQPMessage $message) use (&$messagePublie): bool {
                    $messagePublie = $message;
                    return true;
                }),
                'sport.evenements',
                'sport.inscription.enregistree',
                true,
            );
        $canal->expects(self::once())
            ->method('wait_for_pending_acks_returns')
            ->with(5.0)
            ->willReturnCallback(static function () use (&$gestionnaires, $resultat): void {
                $message = new AMQPMessage();
                if ($resultat === 'nack') {
                    $gestionnaires['nack']($message);
                    return;
                }
                if ($resultat === 'return') {
                    $gestionnaires['return'](312, 'NO_ROUTE', 'sport.evenements', 'sport.inscription.enregistree', $message);
                }
                $gestionnaires['ack']($message);
            });

        return $canal;
    }

    private function evenement(): InscriptionEnregistree
    {
        return new InscriptionEnregistree(
            'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
            new \DateTimeImmutable('2026-12-14T17:00:00+00:00'),
            'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb',
            'Yoga',
            'cccccccc-cccc-4ccc-8ccc-cccccccccccc',
            'inscrit',
        );
    }
}
