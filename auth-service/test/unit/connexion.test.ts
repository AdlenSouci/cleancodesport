import { beforeEach, describe, expect, it } from "vitest";
import { Inscrire, SeConnecter } from "../../src/application/cas-usage";
import { IdentifiantsInvalides } from "../../src/domain/modele";
import {
  RefreshTokenRepositoryMemoire,
  UtilisateurRepositoryMemoire,
} from "../../src/infrastructure/memoire/repositories-memoire";
import { RolesParConfiguration } from "../../src/infrastructure/systeme/systeme";

// --- Doublures : aucune vraie crypto, aucune horloge système ---
const MAINTENANT = new Date("2026-12-14T10:00:00Z");
const horloge = { maintenant: () => MAINTENANT };
const hacheur = {
  hacher: async (m: string) => `hash(${m})`,
  verifier: async (h: string, m: string) => h === `hash(${m})`,
};
const emetteur = { emettre: async (u: { id: string; role: string }) => `jwt-${u.id}-${u.role}` };

const MOT_DE_PASSE = "correct horse battery";

describe("SeConnecter", () => {
  let utilisateurs: UtilisateurRepositoryMemoire;
  let refreshTokens: RefreshTokenRepositoryMemoire;
  let seConnecter: SeConnecter;
  let idAda: string;

  beforeEach(async () => {
    let n = 0;
    const ids = { nouveau: () => `id-${++n}` };
    let r = 0;
    const fabrique = {
      fabriquer: () => {
        const valeur = `rt-${++r}`;
        return { valeur, empreinte: `h(${valeur})` };
      },
      empreinteDe: (valeur: string) => `h(${valeur})`,
    };

    utilisateurs = new UtilisateurRepositoryMemoire();
    refreshTokens = new RefreshTokenRepositoryMemoire();
    const ada = await new Inscrire(utilisateurs, hacheur, ids, new RolesParConfiguration())
      .executer({ email: "ada@exemple.fr", motDePasse: MOT_DE_PASSE });
    idAda = ada.id;

    seConnecter = new SeConnecter(utilisateurs, hacheur, emetteur, fabrique, refreshTokens, ids, horloge);
  });

  it("renvoie un jeton d'accès et un refresh token pour des identifiants valides", async () => {
    const resultat = await seConnecter.executer({ email: "ada@exemple.fr", motDePasse: MOT_DE_PASSE });

    expect(resultat.accessToken).toBe(`jwt-${idAda}-membre`);
    expect(resultat.refreshToken).toBe("rt-1");
  });

  it("n'enregistre que l'empreinte du refresh token, jamais sa valeur", async () => {
    await seConnecter.executer({ email: "ada@exemple.fr", motDePasse: MOT_DE_PASSE });

    const stocke = await refreshTokens.parEmpreinte("h(rt-1)");
    expect(stocke).not.toBeNull();
    expect(stocke!.empreinte).toBe("h(rt-1)");
    expect(stocke!.utilisateurId).toBe(idAda);
    expect(stocke!.utiliseLe).toBeNull();
    expect(stocke!.revoqueLe).toBeNull();
    expect(stocke!.expireLe.getTime()).toBeGreaterThan(MAINTENANT.getTime());
    expect(await refreshTokens.parEmpreinte("rt-1")).toBeNull();
  });

  it("ouvre une nouvelle famille à chaque connexion", async () => {
    await seConnecter.executer({ email: "ada@exemple.fr", motDePasse: MOT_DE_PASSE });
    await seConnecter.executer({ email: "ada@exemple.fr", motDePasse: MOT_DE_PASSE });

    const premier = await refreshTokens.parEmpreinte("h(rt-1)");
    const second = await refreshTokens.parEmpreinte("h(rt-2)");
    expect(premier!.famille).not.toBe(second!.famille);
  });

  it("accepte l'e-mail quelle que soit sa casse (même normalisation qu'à l'inscription)", async () => {
    const resultat = await seConnecter.executer({ email: "ADA@Exemple.fr", motDePasse: MOT_DE_PASSE });

    expect(resultat.accessToken).toBe(`jwt-${idAda}-membre`);
  });

  it("refuse un mauvais mot de passe avec IdentifiantsInvalides", async () => {
    await expect(
      seConnecter.executer({ email: "ada@exemple.fr", motDePasse: "mauvais mot de passe" }),
    ).rejects.toThrow(IdentifiantsInvalides);
  });

  it("refuse un e-mail inconnu avec la MÊME erreur IdentifiantsInvalides (pas d'énumération des comptes)", async () => {
    await expect(
      seConnecter.executer({ email: "inconnu@exemple.fr", motDePasse: MOT_DE_PASSE }),
    ).rejects.toThrow(IdentifiantsInvalides);
  });

  it("n'enregistre aucun refresh token quand la connexion échoue", async () => {
    await expect(
      seConnecter.executer({ email: "ada@exemple.fr", motDePasse: "mauvais mot de passe" }),
    ).rejects.toThrow();

    expect(await refreshTokens.parEmpreinte("h(rt-1)")).toBeNull();
  });
});
