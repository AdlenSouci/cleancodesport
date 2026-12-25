<?php
namespace App\Infrastructure\Redis;

use App\Infrastructure\Http\DecisionLimiteur;
use App\Infrastructure\Http\LimiteurDebit;
use App\Infrastructure\Http\LimiteurIndisponible;
use Predis\ClientInterface;
use Predis\PredisException;
use InvalidArgumentException;

final class LimiteurDebitRedis implements LimiteurDebit
{
    private const INCREMENTER_AVEC_EXPIRATION = <<<'LUA'
local nombre = redis.call("INCR", KEYS[1])
if nombre == 1 then
  redis.call("PEXPIRE", KEYS[1], ARGV[1])
end
return { nombre, redis.call("PTTL", KEYS[1]) }
LUA;

    public function __construct(
        private ClientInterface $redis,
        private string $prefixe = 'sport:limiteur:',
    ) {
    }

    public function verifier(string $cle, int $limite, int $fenetreSecondes): DecisionLimiteur
    {
        if ($limite < 1 || $fenetreSecondes < 1) {
            throw new \InvalidArgumentException('La limite et la fenêtre doivent être positives.');
        }

        $fenetreMillisecondes = $fenetreSecondes * 1000;
        if (!is_int($fenetreMillisecondes)) {
            throw new InvalidArgumentException('La fenêtre dépasse la durée prise en charge.');
        }

        try {
            $resultat = $this->redis->eval(
                self::INCREMENTER_AVEC_EXPIRATION,
                1,
                $this->prefixe . $cle,
                $fenetreMillisecondes,
            );
        } catch (PredisException $erreur) {
            throw new LimiteurIndisponible('Redis ne peut pas vérifier le quota.', $erreur);
        }

        if (!is_array($resultat) || count($resultat) !== 2) {
            throw new LimiteurIndisponible('Redis a renvoyé une décision de quota invalide.');
        }

        $nombre = filter_var($resultat[0], FILTER_VALIDATE_INT);
        $ttlMillisecondes = filter_var($resultat[1], FILTER_VALIDATE_INT);
        if ($nombre === false || $ttlMillisecondes === false || $nombre < 1 || $ttlMillisecondes < 0) {
            throw new LimiteurIndisponible('Redis a renvoyé une décision de quota invalide.');
        }

        return new DecisionLimiteur(
            $nombre <= $limite,
            $limite,
            max(0, $limite - $nombre),
            max(1, (int) ceil($ttlMillisecondes / 1000)),
        );
    }
}
