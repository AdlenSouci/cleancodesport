import { Email, EmailDejaUtilise, EmailInvalide, IdentifiantsInvalides, type Utilisateur } from "../domain/modele";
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
    private emetteur: EmetteurJetonAcces,
    private fabrique: FabriqueJetonOpaque,
    private refreshTokens: RefreshTokenRepository,
    private ids: GenerateurId,
    private horloge: Horloge,
  ) {}

  async executer(c: { email: string; motDePasse: string }): Promise<{ accessToken: string; refreshToken: string }> {
    const utilisateur = await this.trouverParEmail(c.email);
    if (!utilisateur || !(await this.hacheur.verifier(utilisateur.hashMotDePasse, c.motDePasse))) {
      throw new IdentifiantsInvalides();
    }

    const accessToken = await this.emetteur.emettre({ id: utilisateur.id, role: utilisateur.role });

    const { valeur, empreinte } = this.fabrique.fabriquer();
    const maintenant = this.horloge.maintenant();
    await this.refreshTokens.enregistrer({
      id: this.ids.nouveau(),
      famille: this.ids.nouveau(),
      utilisateurId: utilisateur.id,
      empreinte,
      expireLe: new Date(maintenant.getTime() + DUREE_REFRESH_TOKEN_MS),
      utiliseLe: null,
      revoqueLe: null,
    });

    return { accessToken, refreshToken: valeur };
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
