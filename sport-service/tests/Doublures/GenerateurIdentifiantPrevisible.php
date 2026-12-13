<?php
namespace Tests\Doublures;
use App\Application\GenerateurIdentifiant;

final class GenerateurIdentifiantPrevisible implements GenerateurIdentifiant
{
	private int $compteur = 0;
	public function nouveau() : string
	{
		$this->compteur++;
		return "cours-" . $this->compteur;
	}
}

