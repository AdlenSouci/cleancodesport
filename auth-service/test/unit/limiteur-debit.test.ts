import { describe, expect, it } from "vitest";
import { LimiteurMemoire } from "../../src/infrastructure/http/limiteur-debit";

describe("LimiteurMemoire", () => {
  it("bloque au-delà de la limite puis réinitialise le compteur à la fin de la fenêtre", async () => {
    let maintenant = 0;
    const limiteur = new LimiteurMemoire(() => maintenant);

    const resultats = await Promise.all([
      limiteur.verifier("connexion:ip-a", 2, 60),
      limiteur.verifier("connexion:ip-a", 2, 60),
      limiteur.verifier("connexion:ip-a", 2, 60),
    ]);

    expect(resultats.map((resultat) => resultat.autorisee)).toEqual([true, true, false]);
    expect(resultats[2]).toMatchObject({ limite: 2, restantes: 0, retryApres: 60 });
    expect(await limiteur.verifier("connexion:ip-b", 2, 60)).toMatchObject({
      autorisee: true,
      restantes: 1,
    });

    maintenant = 60_000;
    expect(await limiteur.verifier("connexion:ip-a", 2, 60)).toMatchObject({
      autorisee: true,
      restantes: 1,
    });
  });
});
