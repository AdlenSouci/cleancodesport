import { describe, expect, it } from "vitest";
import { Inscrire, SeConnecter } from "../../src/application/cas-usage";
import { HacheurArgon2 } from "../../src/infrastructure/crypto/argon2";
import { FabriqueJetonOpaqueAleatoire } from "../../src/infrastructure/crypto/jeton-opaque";
import { EmetteurJwtJose } from "../../src/infrastructure/crypto/jwt";
import { construireApp } from "../../src/infrastructure/http/app";
import {
  RefreshTokenRepositoryMemoire,
  UtilisateurRepositoryMemoire,
} from "../../src/infrastructure/memoire/repositories-memoire";
import { GenerateurUuid, HorlogeSysteme, RolesParConfiguration } from "../../src/infrastructure/systeme/systeme";

const app = async () => {
  const utilisateurs = new UtilisateurRepositoryMemoire();
  const hacheur = new HacheurArgon2();
  const horloge = new HorlogeSysteme();
  const emetteur = await EmetteurJwtJose.creer({ issuer: "test", audience: "test", horloge });
  return construireApp({
    inscrire: new Inscrire(utilisateurs, hacheur, new GenerateurUuid(), new RolesParConfiguration()),
    seConnecter: new SeConnecter(
      utilisateurs, hacheur, emetteur, new FabriqueJetonOpaqueAleatoire(),
      new RefreshTokenRepositoryMemoire(), new GenerateurUuid(), horloge,
    ),
    jwks: () => emetteur.jwks(),
  });
};

describe("POST /auth/inscription", () => {
  it("201 puis 409 sur le même e-mail", async () => {
    const a = await app();
    const corps = { email: "ada@exemple.fr", motDePasse: "correct horse battery" };
    expect((await a.inject({ method: "POST", url: "/auth/inscription", payload: corps })).statusCode).toBe(201);
    const r = await a.inject({ method: "POST", url: "/auth/inscription", payload: corps });
    expect(r.statusCode).toBe(409);
    expect(r.headers["content-type"]).toContain("application/problem+json");
  });

  it("400 sur un mot de passe trop court", async () => {
    const r = await (await app()).inject({ method: "POST", url: "/auth/inscription", payload: { email: "a@b.fr", motDePasse: "court" } });
    expect(r.statusCode).toBe(400);
  });
});
