import {
  Email,
  EmailDejaUtilise,
  EmailInvalide,
  IdentifiantsInvalides,
  RefreshTokenInvalide,
  RefreshTokenReutilise,
  type Utilisateur,
} from "../domain/modele";
import type {
  EmetteurJetonAcces,
  FabriqueJetonOpaque,
  GenerateurId,
  HacheurMotDePasse,
  Horloge,
  PolitiqueRoles,
  RefreshTokenRepository,
  UtilisateurRepository,
} from "./ports";

const DUREE_REFRESH_TOKEN_MS = 7 * 24 * 60 * 60 * 1000;

export interface Jetons {
  accessToken: string;
  refreshToken: string;
}

async function delivrerJetons(
  d: {
    emetteur: EmetteurJetonAcces;
    fabrique: FabriqueJetonOpaque;
    refreshTokens: RefreshTokenRepository;
    ids: GenerateurId;
    horloge: Horloge;
  },
  utilisateur: Pick<Utilisateur, "id" | "role">,
  famille: string,
): Promise<Jetons> {
  const accessToken = await d.emetteur.emettre({ id: utilisateur.id, role: utilisateur.role });
  const { valeur, empreinte } = d.fabrique.fabriquer();
  await d.refreshTokens.enregistrer({
    id: d.ids.nouveau(),
    famille,
    utilisateurId: utilisateur.id,
    empreinte,
    expireLe: new Date(d.horloge.maintenant().getTime() + DUREE_REFRESH_TOKEN_MS),
    utiliseLe: null,
    revoqueLe: null,
  });

  return { accessToken, refreshToken: valeur };
}

export class Inscrire {
  constructor(
    private utilisateurs: UtilisateurRepository,
    private hacheur: HacheurMotDePasse,
    private ids: GenerateurId,
    private roles: PolitiqueRoles,
  ) {}

  async executer(c: { email: string; motDePasse: string }): Promise<Utilisateur> {
    const email = Email.de(c.email);
    if (await this.utilisateurs.parEmail(email.valeur)) throw new EmailDejaUtilise();
    const utilisateur: Utilisateur = {
      id: this.ids.nouveau(),
      email,
      hashMotDePasse: await this.hacheur.hacher(c.motDePasse),
      role: this.roles.roleInitial(email.valeur),
    };
    await this.utilisateurs.enregistrer(utilisateur);
    return utilisateur;
  }
}

export class SeConnecter {
  constructor(
    private utilisateurs: UtilisateurRepository,
    private hacheur: HacheurMotDePasse,
    readonly emetteur: EmetteurJetonAcces,
    readonly fabrique: FabriqueJetonOpaque,
    readonly refreshTokens: RefreshTokenRepository,
    readonly ids: GenerateurId,
    readonly horloge: Horloge,
  ) {}

  async executer(c: { email: string; motDePasse: string }): Promise<Jetons> {
    const utilisateur = await this.trouverParEmail(c.email);
    if (!utilisateur || !(await this.hacheur.verifier(utilisateur.hashMotDePasse, c.motDePasse))) {
      throw new IdentifiantsInvalides();
    }

    // Une connexion ouvre une nouvelle famille
    return delivrerJetons(this, utilisateur, this.ids.nouveau());
  }

  private async trouverParEmail(brut: string): Promise<Utilisateur | null> {
    try {
      return await this.utilisateurs.parEmail(Email.de(brut).valeur);
    } catch (e) {
      if (e instanceof EmailInvalide) return null;
      throw e;
    }
  }
}

export class Rafraichir {
  constructor(
    private utilisateurs: UtilisateurRepository,
    readonly emetteur: EmetteurJetonAcces,
    readonly fabrique: FabriqueJetonOpaque,
    readonly refreshTokens: RefreshTokenRepository,
    readonly ids: GenerateurId,
    readonly horloge: Horloge,
  ) {}

  async executer(refreshToken: string): Promise<Jetons> {
    const maintenant = this.horloge.maintenant();
    const jeton = await this.refreshTokens.parEmpreinte(this.fabrique.empreinteDe(refreshToken));

    if (!jeton || jeton.revoqueLe !== null) throw new RefreshTokenInvalide();
    if (jeton.utiliseLe !== null) {
      await this.refreshTokens.revoquerFamille(jeton.famille, maintenant);
      throw new RefreshTokenReutilise();
    }

    if (jeton.expireLe.getTime() <= maintenant.getTime()) throw new RefreshTokenInvalide();
    if (!(await this.refreshTokens.marquerUtilise(jeton.id, maintenant))) {
      await this.refreshTokens.revoquerFamille(jeton.famille, maintenant);
      throw new RefreshTokenReutilise();
    }

    const utilisateur = await this.utilisateurs.parId(jeton.utilisateurId);
    if (!utilisateur) throw new RefreshTokenInvalide();

    return delivrerJetons(this, utilisateur, jeton.famille);
  }
}

export class SeDeconnecter {
  constructor(
    private fabrique: FabriqueJetonOpaque,
    private refreshTokens: RefreshTokenRepository,
    private horloge: Horloge,
  ) {}

  async executer(refreshToken: string): Promise<void> {
    const jeton = await this.refreshTokens.parEmpreinte(this.fabrique.empreinteDe(refreshToken));
    if (jeton) await this.refreshTokens.revoquerFamille(jeton.famille, this.horloge.maintenant());
  }
}
