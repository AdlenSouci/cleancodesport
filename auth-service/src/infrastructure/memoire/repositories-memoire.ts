import type { RefreshTokenRepository, UtilisateurRepository } from "../../application/ports";
import type { RefreshToken, Utilisateur } from "../../domain/modele";

export class UtilisateurRepositoryMemoire implements UtilisateurRepository {
  private parIdMap = new Map<string, Utilisateur>();
  async parEmail(email: string) {
    return [...this.parIdMap.values()].find((u) => u.email.valeur === email) ?? null;
  }
  async parId(id: string) { return this.parIdMap.get(id) ?? null; }
  async enregistrer(u: Utilisateur) { this.parIdMap.set(u.id, u); }
}

// Refresh tokens en mémoire (tests). Les jetons sont immuables : chaque changement
// remplace l'entrée par une copie modifiée.
export class RefreshTokenRepositoryMemoire implements RefreshTokenRepository {
  private parIdMap = new Map<string, RefreshToken>();

  async enregistrer(jeton: RefreshToken) { this.parIdMap.set(jeton.id, jeton); }

  async parEmpreinte(empreinte: string) {
    return [...this.parIdMap.values()].find((j) => j.empreinte === empreinte) ?? null;
  }

  // Ne marque que si le jeton n'était pas déjà utilisé : renvoie false sinon.
  // C'est le comportement que l'adapter PostgreSQL devra garantir même en concurrence.
  async marquerUtilise(id: string, quand: Date) {
    const jeton = this.parIdMap.get(id);
    if (!jeton || jeton.utiliseLe !== null) return false;
    this.parIdMap.set(id, { ...jeton, utiliseLe: quand });
    return true;
  }

  async revoquerFamille(famille: string, quand: Date) {
    for (const jeton of this.parIdMap.values()) {
      if (jeton.famille === famille && jeton.revoqueLe === null) {
        this.parIdMap.set(jeton.id, { ...jeton, revoqueLe: quand });
      }
    }
  }
}
