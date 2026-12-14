import type { RefreshToken, Role, Utilisateur } from "../domain/modele";

export interface UtilisateurRepository {
  parEmail(email: string): Promise<Utilisateur | null>;
  parId(id: string): Promise<Utilisateur | null>;
  enregistrer(u: Utilisateur): Promise<void>;
}

export interface HacheurMotDePasse {
  hacher(motDePasse: string): Promise<string>;
  verifier(hash: string, motDePasse: string): Promise<boolean>;
}

export interface PolitiqueRoles {
  roleInitial(email: string): Role;
}
export interface EmetteurJetonAcces {
    emettre(utilisateur: { id: string; role: Role }): Promise<string>;
}

export interface FabriqueJetonOpaque {
    fabriquer(): { valeur: string; empreinte: string };
    empreinteDe(valeur: string): string;
}

export interface RefreshTokenRepository {
    enregistrer(jeton: RefreshToken): Promise<void>;
    parEmpreinte(empreinte: string): Promise<RefreshToken | null>;
    marquerUtilise(id: string, quand: Date): Promise<boolean>;
    revoquerFamille(famille: string, quand: Date): Promise<void>;
}

export interface Horloge {
  maintenant(): Date;
}

export interface GenerateurId {
  nouveau(): string;
}
