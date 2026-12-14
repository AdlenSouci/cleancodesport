import type { Pool } from "pg";
import type { RefreshTokenRepository, UtilisateurRepository } from "../../application/ports";
import { Email, type RefreshToken, type Role, type Utilisateur } from "../../domain/modele";

export class UtilisateurRepositoryPostgres implements UtilisateurRepository {
  constructor(private pool: Pool) {}

  async parEmail(email: string) { return this.un("email = $1", email); }
  async parId(id: string) { return this.un("id = $1", id); }

  async enregistrer(u: Utilisateur) {
    await this.pool.query(
      `INSERT INTO utilisateurs (id, email, hash_mot_de_passe, role) VALUES ($1, $2, $3, $4)
       ON CONFLICT (id) DO UPDATE SET email = $2, hash_mot_de_passe = $3, role = $4`,
      [u.id, u.email.valeur, u.hashMotDePasse, u.role],
    );
  }

  private async un(condition: string, valeur: string): Promise<Utilisateur | null> {
    const { rows } = await this.pool.query(`SELECT * FROM utilisateurs WHERE ${condition}`, [valeur]);
    if (rows.length === 0) return null;
    const r = rows[0];
    return { id: r.id, email: Email.de(r.email), hashMotDePasse: r.hash_mot_de_passe, role: r.role as Role };
  }
}

export class RefreshTokenRepositoryPostgres implements RefreshTokenRepository {
  constructor(private pool: Pool) {}

  async enregistrer(j: RefreshToken) {
    await this.pool.query(
      `INSERT INTO refresh_tokens (id, famille, utilisateur_id, empreinte, expire_le, utilise_le, revoque_le)
       VALUES ($1, $2, $3, $4, $5, $6, $7)`,
      [j.id, j.famille, j.utilisateurId, j.empreinte, j.expireLe, j.utiliseLe, j.revoqueLe],
    );
  }

  async parEmpreinte(empreinte: string): Promise<RefreshToken | null> {
    const { rows } = await this.pool.query(`SELECT * FROM refresh_tokens WHERE empreinte = $1`, [empreinte]);
    if (rows.length === 0) return null;
    const r = rows[0];
    return {
      id: r.id,
      famille: r.famille,
      utilisateurId: r.utilisateur_id,
      empreinte: r.empreinte,
      expireLe: r.expire_le,
      utiliseLe: r.utilise_le,
      revoqueLe: r.revoque_le,
    };
  }

  async marquerUtilise(id: string, quand: Date) {
    const r = await this.pool.query(
      `UPDATE refresh_tokens SET utilise_le = $2 WHERE id = $1 AND utilise_le IS NULL`,
      [id, quand],
    );
    return r.rowCount === 1;
  }

  async revoquerFamille(famille: string, quand: Date) {
    await this.pool.query(
      `UPDATE refresh_tokens SET revoque_le = $2 WHERE famille = $1 AND revoque_le IS NULL`,
      [famille, quand],
    );
  }
}
