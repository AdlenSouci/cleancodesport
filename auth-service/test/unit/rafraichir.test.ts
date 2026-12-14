import { beforeEach, describe, expect, it } from "vitest";
import { Inscrire, Rafraichir, SeConnecter, SeDeconnecter } from "../../src/application/cas-usage";
import { RefreshTokenInvalide, RefreshTokenReutilise } from "../../src/domain/modele";
import {
  RefreshTokenRepositoryMemoire,
  UtilisateurRepositoryMemoire,
} from "../../src/infrastructure/memoire/repositories-memoire";
import { RolesParConfiguration } from "../../src/infrastructure/systeme/systeme";

class HorlogeReglable {
  constructor(private actuelle: Date) {}
  maintenant() { return this.actuelle; }
  avancerDe(ms: number) { this.actuelle = new Date(this.actuelle.getTime() + ms); }
}

const JOUR_MS = 24 * 60 * 60 * 1000;
const hacheur = {
  hacher: async (m: string) => `hash(${m})`,
  verifier: async (h: string, m: string) => h === `hash(${m})`,
};
const emetteur = { emettre: async (u: { id: string; role: string }) => `jwt-${u.id}-${u.role}` };
const IDENTIFIANTS = { email: "ada@exemple.fr", motDePasse: "correct horse battery" };

describe("Rafraîchissement et déconnexion", () => {
  let horloge: HorlogeReglable;
  let refreshTokens: RefreshTokenRepositoryMemoire;
  let seConnecter: SeConnecter;
  let rafraichir: Rafraichir;
  let seDeconnecter: SeDeconnecter;
  let idAda: string;

  beforeEach(async () => {
    horloge = new HorlogeReglable(new Date("2026-12-14T10:00:00Z"));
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

    const utilisateurs = new UtilisateurRepositoryMemoire();
    refreshTokens = new RefreshTokenRepositoryMemoire();
    idAda = (await new Inscrire(utilisateurs, hacheur, ids, new RolesParConfiguration()).executer(IDENTIFIANTS)).id;

    seConnecter = new SeConnecter(utilisateurs, hacheur, emetteur, fabrique, refreshTokens, ids, horloge);
    rafraichir = new Rafraichir(utilisateurs, emetteur, fabrique, refreshTokens, ids, horloge);
    seDeconnecter = new SeDeconnecter(fabrique, refreshTokens, horloge);
  });

  describe("Rafraichir", () => {
    it("échange un refresh token valide contre un nouveau jeton d'accès et un nouveau refresh token", async () => {
      const { refreshToken } = await seConnecter.executer(IDENTIFIANTS); // rt-1

      const resultat = await rafraichir.executer(refreshToken);

      expect(resultat.accessToken).toBe(`jwt-${idAda}-membre`);
      expect(resultat.refreshToken).toBe("rt-2");
    });

    it("rotation : l'ancien token est marqué utilisé, le nouveau reste dans la même famille", async () => {
      const { refreshToken } = await seConnecter.executer(IDENTIFIANTS);

      await rafraichir.executer(refreshToken);

      const ancien = await refreshTokens.parEmpreinte("h(rt-1)");
      const nouveau = await refreshTokens.parEmpreinte("h(rt-2)");
      expect(ancien!.utiliseLe).toEqual(horloge.maintenant());
      expect(nouveau!.utiliseLe).toBeNull();
      expect(nouveau!.famille).toBe(ancien!.famille);
      expect(nouveau!.utilisateurId).toBe(idAda);
    });

    it("le nouveau refresh token peut à son tour être rafraîchi", async () => {
      const { refreshToken } = await seConnecter.executer(IDENTIFIANTS);
      const deuxieme = await rafraichir.executer(refreshToken);

      const troisieme = await rafraichir.executer(deuxieme.refreshToken);

      expect(troisieme.refreshToken).toBe("rt-3");
    });

    it("refuse un refresh token inconnu", async () => {
      await expect(rafraichir.executer("jamais-emis")).rejects.toThrow(RefreshTokenInvalide);
    });

    it("refuse un refresh token expiré", async () => {
      const { refreshToken } = await seConnecter.executer(IDENTIFIANTS);
      horloge.avancerDe(8 * JOUR_MS); // durée de vie : 7 jours

      await expect(rafraichir.executer(refreshToken)).rejects.toThrow(RefreshTokenInvalide);
    });

    it("accepte un refresh token juste avant son expiration", async () => {
      const { refreshToken } = await seConnecter.executer(IDENTIFIANTS);
      horloge.avancerDe(7 * JOUR_MS - 1000);

      await expect(rafraichir.executer(refreshToken)).resolves.toBeDefined();
    });

    it("réutilisation détectée : un token déjà utilisé qui revient est refusé ET révoque toute la famille", async () => {
      const { refreshToken: rt1 } = await seConnecter.executer(IDENTIFIANTS);
      const { refreshToken: rt2 } = await rafraichir.executer(rt1); // rotation légitime

      // rt1 revient (volé ? rejoué ?) → refusé
      await expect(rafraichir.executer(rt1)).rejects.toThrow(RefreshTokenReutilise);

      // ... et le token légitime de la même famille ne fonctionne plus non plus
      await expect(rafraichir.executer(rt2)).rejects.toThrow(RefreshTokenInvalide);
      expect((await refreshTokens.parEmpreinte("h(rt-2)"))!.revoqueLe).not.toBeNull();
    });

    it("la révocation d'une famille ne touche pas les autres sessions de l'utilisateur", async () => {
      const { refreshToken: sessionA } = await seConnecter.executer(IDENTIFIANTS); // famille A
      const { refreshToken: sessionB } = await seConnecter.executer(IDENTIFIANTS); // famille B
      await rafraichir.executer(sessionA);
      await expect(rafraichir.executer(sessionA)).rejects.toThrow(RefreshTokenReutilise); // révoque A

      await expect(rafraichir.executer(sessionB)).resolves.toBeDefined();
    });

    it("deux rafraîchissements simultanés avec le même token : un seul réussit", async () => {
      const { refreshToken } = await seConnecter.executer(IDENTIFIANTS);

      const resultats = await Promise.allSettled([rafraichir.executer(refreshToken), rafraichir.executer(refreshToken)]);

      expect(resultats.filter((r) => r.status === "fulfilled")).toHaveLength(1);
      expect(resultats.filter((r) => r.status === "rejected")).toHaveLength(1);
    });
  });

  describe("SeDeconnecter", () => {
    it("révoque la famille du refresh token présenté", async () => {
      const { refreshToken: rt1 } = await seConnecter.executer(IDENTIFIANTS);
      const { refreshToken: rt2 } = await rafraichir.executer(rt1);

      await seDeconnecter.executer(rt2);

      await expect(rafraichir.executer(rt2)).rejects.toThrow(RefreshTokenInvalide);
      expect((await refreshTokens.parEmpreinte("h(rt-1)"))!.revoqueLe).toEqual(horloge.maintenant());
    });

    it("ne révèle rien sur un token inconnu : la déconnexion réussit sans effet", async () => {
      await expect(seDeconnecter.executer("jamais-emis")).resolves.toBeUndefined();
    });
  });
});
