import { randomUUID } from "node:crypto";
import pg from "pg";
import { afterAll, beforeEach, describe, expect, it } from "vitest";
import type { RefreshToken } from "../../src/domain/modele";
import { RefreshTokenRepositoryPostgres } from "../../src/infrastructure/postgres/repositories-postgres";
const pool = new pg.Pool({
  connectionString: process.env.DATABASE_URL_TEST ?? "postgres://app:app@localhost:5433/auth",
  max: 5,
});
const repo = new RefreshTokenRepositoryPostgres(pool);

const crees: string[] = [];

async function unUtilisateur(): Promise<string> {
  const id = randomUUID();
  await pool.query(
    `INSERT INTO utilisateurs (id, email, hash_mot_de_passe, role) VALUES ($1, $2, 'x', 'membre')`,
    [id, `integration-${id}@exemple.fr`],
  );
  crees.push(id);
  return id;
}

function unJeton(utilisateurId: string, famille = randomUUID()): RefreshToken {
  return {
    id: randomUUID(),
    famille,
    utilisateurId,
    empreinte: randomUUID().replaceAll("-", "").padEnd(64, "0"),
    expireLe: new Date(Date.now() + 60_000),
    utiliseLe: null,
    revoqueLe: null,
  };
}

describe("RefreshTokenRepositoryPostgres", () => {
  let utilisateurId: string;

  beforeEach(async () => {
    utilisateurId = await unUtilisateur();
  });

  afterAll(async () => {
    if (crees.length) await pool.query(`DELETE FROM utilisateurs WHERE id = ANY($1)`, [crees]);
    await pool.end();
  });

  it("enregistre puis relit un refresh token par son empreinte", async () => {
    const jeton = unJeton(utilisateurId);
    await repo.enregistrer(jeton);

    const relu = await repo.parEmpreinte(jeton.empreinte);

    expect(relu).toMatchObject({ id: jeton.id, famille: jeton.famille, utilisateurId, utiliseLe: null });
  });

  it("deux marquages simultanés du même refresh token : un seul est accepté", async () => {
    const jeton = unJeton(utilisateurId);
    await repo.enregistrer(jeton);

    const resultats = await Promise.all([
      repo.marquerUtilise(jeton.id, new Date()),
      repo.marquerUtilise(jeton.id, new Date()),
    ]);

    expect(resultats.filter(Boolean)).toHaveLength(1);
    expect((await repo.parEmpreinte(jeton.empreinte))!.utiliseLe).not.toBeNull();
  });

  it("vingt marquages simultanés : toujours un seul accepté", async () => {
    const jeton = unJeton(utilisateurId);
    await repo.enregistrer(jeton);

    const resultats = await Promise.all(Array.from({ length: 20 }, () => repo.marquerUtilise(jeton.id, new Date())));

    expect(resultats.filter(Boolean)).toHaveLength(1);
  });

  it("révoque tous les tokens d'une famille, et seulement ceux-là", async () => {
    const famille = randomUUID();
    const a = unJeton(utilisateurId, famille);
    const b = unJeton(utilisateurId, famille);
    const autre = unJeton(utilisateurId);
    for (const j of [a, b, autre]) await repo.enregistrer(j);

    await repo.revoquerFamille(famille, new Date());

    expect((await repo.parEmpreinte(a.empreinte))!.revoqueLe).not.toBeNull();
    expect((await repo.parEmpreinte(b.empreinte))!.revoqueLe).not.toBeNull();
    expect((await repo.parEmpreinte(autre.empreinte))!.revoqueLe).toBeNull();
  });

  it("ne stocke jamais de valeur en clair : la colonne empreinte fait 64 caractères (SHA-256 hex)", async () => {
    const { rows } = await pool.query(
      `SELECT character_maximum_length AS longueur FROM information_schema.columns
       WHERE table_name = 'refresh_tokens' AND column_name = 'empreinte'`,
    );
    expect(rows[0].longueur).toBe(64);
  });
});
