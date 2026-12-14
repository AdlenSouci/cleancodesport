import { createLocalJWKSet, jwtVerify } from "jose";
import { beforeEach, describe, expect, it } from "vitest";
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

const ISSUER = "http://auth-service:3001";
const AUDIENCE = "sport-service";
const IDENTIFIANTS = { email: "ada@exemple.fr", motDePasse: "correct horse battery" };

describe("Connexion et JWKS", () => {
  let app: Awaited<ReturnType<typeof construireApp>>;

  beforeEach(async () => {
    const utilisateurs = new UtilisateurRepositoryMemoire();
    const hacheur = new HacheurArgon2();
    const ids = new GenerateurUuid();
    const horloge = new HorlogeSysteme();
    const emetteur = await EmetteurJwtJose.creer({ issuer: ISSUER, audience: AUDIENCE, horloge });

    app = await construireApp({
      inscrire: new Inscrire(utilisateurs, hacheur, ids, new RolesParConfiguration()),
      seConnecter: new SeConnecter(
        utilisateurs, hacheur, emetteur, new FabriqueJetonOpaqueAleatoire(),
        new RefreshTokenRepositoryMemoire(), ids, horloge,
      ),
      jwks: () => emetteur.jwks(),
    });
    await app.inject({ method: "POST", url: "/auth/inscription", payload: IDENTIFIANTS });
  });

  it("POST /auth/connexion renvoie 200 avec un jeton d'accès et un refresh token", async () => {
    const r = await app.inject({ method: "POST", url: "/auth/connexion", payload: IDENTIFIANTS });

    expect(r.statusCode).toBe(200);
    const corps = r.json();
    expect(corps.tokenType).toBe("Bearer");
    expect(corps.expiresIn).toBe(900);
    expect(typeof corps.accessToken).toBe("string");
    expect(typeof corps.refreshToken).toBe("string");
  });

  it("le jeton reçu se vérifie avec le JWKS publié par le service", async () => {
    const { accessToken } = (await app.inject({ method: "POST", url: "/auth/connexion", payload: IDENTIFIANTS })).json();
    const jwks = (await app.inject({ method: "GET", url: "/.well-known/jwks.json" })).json();

    const { payload } = await jwtVerify(accessToken, createLocalJWKSet(jwks), {
      issuer: ISSUER, audience: AUDIENCE, algorithms: ["RS256"],
    });
    expect(payload.role).toBe("membre");
  });

  it("GET /.well-known/jwks.json publie une clé RSA publique", async () => {
    const r = await app.inject({ method: "GET", url: "/.well-known/jwks.json" });

    expect(r.statusCode).toBe(200);
    const { keys } = r.json();
    expect(keys).toHaveLength(1);
    expect(keys[0]).toMatchObject({ kty: "RSA", alg: "RS256", use: "sig" });
    expect(keys[0]).not.toHaveProperty("d");
  });

  it("401 avec la même réponse pour un mauvais mot de passe et un e-mail inconnu", async () => {
    const mauvaisMdp = await app.inject({
      method: "POST", url: "/auth/connexion", payload: { ...IDENTIFIANTS, motDePasse: "mauvais mot de passe" },
    });
    const inconnu = await app.inject({
      method: "POST", url: "/auth/connexion", payload: { ...IDENTIFIANTS, email: "inconnu@exemple.fr" },
    });

    for (const r of [mauvaisMdp, inconnu]) {
      expect(r.statusCode).toBe(401);
      expect(r.headers["content-type"]).toContain("application/problem+json");
    }
    expect(mauvaisMdp.json().type).toBe(inconnu.json().type);
    expect(mauvaisMdp.json().title).toBe(inconnu.json().title);
  });

  it("400 si le corps est incomplet", async () => {
    const r = await app.inject({ method: "POST", url: "/auth/connexion", payload: { email: "ada@exemple.fr" } });

    expect(r.statusCode).toBe(400);
  });
});
