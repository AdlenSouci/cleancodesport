<?php
namespace Tests\Unit\Infrastructure\Http;

use App\Infrastructure\Http\LimiteurDebitEnMemoire;
use PHPUnit\Framework\TestCase;

final class LimiteurDebitEnMemoireTest extends TestCase
{
    public function test_compte_par_cle_et_reinitialise_a_la_fin_de_la_fenetre(): void
    {
        $maintenant = 0;
        $limiteur = new LimiteurDebitEnMemoire(
            static function () use (&$maintenant): int {
                return $maintenant;
            },
        );

        self::assertSame([true, true, false], [
            $limiteur->verifier('ip-a', 2, 60)->autorisee,
            $limiteur->verifier('ip-a', 2, 60)->autorisee,
            $limiteur->verifier('ip-a', 2, 60)->autorisee,
        ]);
        self::assertSame(1, $limiteur->verifier('ip-b', 2, 60)->restantes);

        $maintenant = 60_000;
        $decision = $limiteur->verifier('ip-a', 2, 60);
        self::assertTrue($decision->autorisee);
        self::assertSame(1, $decision->restantes);
    }
}
