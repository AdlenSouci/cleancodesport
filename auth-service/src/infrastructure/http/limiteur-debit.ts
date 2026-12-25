export type DecisionLimiteur = {
  autorisee: boolean;
  limite: number;
  restantes: number;
  retryApres: number;
};

export interface LimiteurDebit {
  verifier(cle: string, limite: number, fenetreSecondes: number): Promise<DecisionLimiteur>;
}

export class LimiteDeDebitAtteinte extends Error {
  constructor(readonly retryApres: number) {
    super("Limite de débit dépassée");
    this.name = "LimiteDeDebitAtteinte";
  }
}

export class LimiteurMemoire implements LimiteurDebit {
  private readonly compteurs = new Map<string, { debut: number; nombre: number }>();
  private verifications = 0;

  constructor(private readonly maintenant: () => number = Date.now) {}

  async verifier(cle: string, limite: number, fenetreSecondes: number): Promise<DecisionLimiteur> {
    const maintenant = this.maintenant();
    if (++this.verifications % 256 === 0) {
      for (const [cleExpiree, compteurExpire] of this.compteurs) {
        if (maintenant - compteurExpire.debut >= fenetreSecondes * 1000) {
          this.compteurs.delete(cleExpiree);
        }
      }
    }

    let compteur = this.compteurs.get(cle);
    if (!compteur || maintenant - compteur.debut >= fenetreSecondes * 1000) {
      compteur = { debut: maintenant, nombre: 0 };
      this.compteurs.set(cle, compteur);
    }

    compteur.nombre += 1;
    return {
      autorisee: compteur.nombre <= limite,
      limite,
      restantes: Math.max(0, limite - compteur.nombre),
      retryApres: Math.max(1, Math.ceil((compteur.debut + fenetreSecondes * 1000 - maintenant) / 1000)),
    };
  }
}
