<?php
namespace App\Infrastructure\Http;

use Closure;
use InvalidArgumentException;

final class LimiteurDebitEnMemoire implements LimiteurDebit
{
    /** @var array<string, array{debut: int, nombre: int}> */
    private array $compteurs = [];
    private int $verifications = 0;
    private readonly Closure $horloge;

    public function __construct(?Closure $horloge = null)
    {
        $this->horloge = $horloge ?? static fn (): int => (int) floor(microtime(true) * 1000);
    }

    public function verifier(string $cle, int $limite, int $fenetreSecondes): DecisionLimiteur
    {
        self::validerParametres($limite, $fenetreSecondes);
        $maintenant = ($this->horloge)();
        $fenetreMillisecondes = $fenetreSecondes * 1000;

        if (++$this->verifications % 256 === 0) {
            foreach ($this->compteurs as $cleExpiree => $compteurExpire) {
                if ($maintenant - $compteurExpire['debut'] >= $fenetreMillisecondes) {
                    unset($this->compteurs[$cleExpiree]);
                }
            }
        }

        $compteur = $this->compteurs[$cle] ?? null;
        if ($compteur === null || $maintenant - $compteur['debut'] >= $fenetreMillisecondes) {
            $compteur = ['debut' => $maintenant, 'nombre' => 0];
        }

        $compteur['nombre']++;
        $this->compteurs[$cle] = $compteur;

        return new DecisionLimiteur(
            $compteur['nombre'] <= $limite,
            $limite,
            max(0, $limite - $compteur['nombre']),
            max(1, (int) ceil(($compteur['debut'] + $fenetreMillisecondes - $maintenant) / 1000)),
        );
    }

    private static function validerParametres(int $limite, int $fenetreSecondes): void
    {
        if ($limite < 1 || $fenetreSecondes < 1) {
            throw new InvalidArgumentException('La limite et la fenêtre doivent être positives.');
        }
    }
}
