<?php
namespace Tests\Unit\Infrastructure\RabbitMq;

use App\Application\CoursAnnule;
use App\Infrastructure\RabbitMq\PublieurCoursAnnuleRabbitMq;
use PHPUnit\Framework\TestCase;
use PhpAmqpLib\Channel\AMQPChannel;
use PhpAmqpLib\Message\AMQPMessage;

final class PublieurCoursAnnuleRabbitMqTest extends TestCase
{
    public function test_publie_un_message_persistant_sur_sa_cle_et_attend_la_confirmation(): void
    {
        $messagePublie = null;
        $gestionnaires = [];
        $canal = $this->createMock(AMQPChannel::class);
        $canal->expects(self::once())
            ->method('exchange_declare')
            ->with('sport.evenements', 'topic', false, true, false);
        $canal->expects(self::once())->method('confirm_select');
        $canal->expects(self::once())
            ->method('set_ack_handler')
            ->willReturnCallback(static function (callable $gestionnaire) use (&$gestionnaires): void {
                $gestionnaires['ack'] = $gestionnaire;
            });
        $canal->expects(self::once())->method('set_nack_handler');
        $canal->expects(self::once())->method('set_return_listener');
        $canal->expects(self::once())
            ->method('basic_publish')
            ->with(
                self::callback(static function (AMQPMessage $message) use (&$messagePublie): bool {
                    $messagePublie = $message;
                    return true;
                }),
                'sport.evenements',
                'sport.cours.annule',
                true,
            );
        $canal->expects(self::once())
            ->method('wait_for_pending_acks_returns')
            ->with(5.0)
            ->willReturnCallback(static function () use (&$gestionnaires): void {
                $gestionnaires['ack'](new AMQPMessage());
            });

        $evenement = new CoursAnnule(
            'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
            new \DateTimeImmutable('2026-12-14T17:00:00+00:00'),
            'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb',
            'Yoga',
            ['cccccccc-cccc-4ccc-8ccc-cccccccccccc'],
            ['dddddddd-dddd-4ddd-8ddd-dddddddddddd'],
        );

        (new PublieurCoursAnnuleRabbitMq($canal))->publier($evenement);

        self::assertInstanceOf(AMQPMessage::class, $messagePublie);
        self::assertSame(
            [
                'eventId' => $evenement->eventId,
                'occurredAt' => $evenement->occurredAt->format(\DateTimeInterface::ATOM),
                'coursId' => $evenement->coursId,
                'coursIntitule' => $evenement->coursIntitule,
                'inscritsIds' => $evenement->inscritsIds,
                'listeAttenteIds' => $evenement->listeAttenteIds,
            ],
            json_decode($messagePublie->getBody(), true, 512, JSON_THROW_ON_ERROR),
        );
        $proprietes = $messagePublie->get_properties();
        self::assertSame('application/json', $proprietes['content_type']);
        self::assertSame(AMQPMessage::DELIVERY_MODE_PERSISTENT, $proprietes['delivery_mode']);
        self::assertSame($evenement->eventId, $proprietes['message_id']);
        self::assertSame(1, $proprietes['application_headers']->getNativeData()['x-attempt']);
    }
}
