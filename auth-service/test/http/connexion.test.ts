import { createLocalJWKSet, jwtVerify } from "jose";
import { beforeEach, describe, expect, it } from "vitest";
import { appDeTest, AUDIENCE, ISSUER } from "./app-de-test";

const IDENTIFIANTS = { email: "ada@exemple.fr", motDePasse: "correct horse battery" };

describe("Connexion et JWKS", () => {
  let app: Awaited<ReturnType<typeof appDeTest>>;

  beforeEach(async () => {
    app = await appDeTest();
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
    expect(r.headers["ratelimit-limit"]).toBe("5");
    expect(r.headers["ratelimit-remaining"]).toBe("4");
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

  it("renvoie 429 et Retry-After à la sixième tentative dans la minute", async () => {
    const appLimitee = await appDeTest();
    await appLimitee.inject({ method: "POST", url: "/auth/inscription", payload: IDENTIFIANTS });

    const reponses = [];
    for (let i = 0; i < 6; i += 1) {
      reponses.push(await appLimitee.inject({
        method: "POST",
        url: "/auth/connexion",
        payload: { ...IDENTIFIANTS, motDePasse: "mauvais mot de passe" },
      }));
    }

    expect(reponses.slice(0, 5).every((reponse) => reponse.statusCode === 401)).toBe(true);
    expect(reponses.slice(0, 5).every((reponse) => reponse.headers["ratelimit-limit"] === "5")).toBe(true);
    expect(reponses.slice(0, 5).map((reponse) => reponse.headers["ratelimit-remaining"])).toEqual([
      "4", "3", "2", "1", "0",
    ]);
    expect(reponses[5].statusCode).toBe(429);
    expect(reponses[5].headers["retry-after"]).toBeDefined();
    expect(reponses[5].headers["ratelimit-limit"]).toBe("5");
    expect(reponses[5].headers["ratelimit-remaining"]).toBe("0");
    expect(reponses[5].headers["content-type"]).toContain("application/problem+json");
    expect(reponses[5].json()).toMatchObject({
      type: "https://exemple.fr/problemes/limite-debit-depassee",
      status: 429,
    });
  });

  it("400 si le corps est incomplet", async () => {
    const r = await app.inject({ method: "POST", url: "/auth/connexion", payload: { email: "ada@exemple.fr" } });

    expect(r.statusCode).toBe(400);
    expect(r.headers["ratelimit-limit"]).toBe("5");
    expect(r.headers["ratelimit-remaining"]).toBe("4");
  });

  it("ne limite pas les routes de santé", async () => {
    const appLimitee = await appDeTest();
    const reponses = await Promise.all(
      Array.from({ length: 6 }, () => appLimitee.inject({ method: "GET", url: "/sante" })),
    );

    expect(reponses.every((reponse) => reponse.statusCode === 200)).toBe(true);
    expect(reponses.every((reponse) => reponse.headers["ratelimit-limit"] === undefined)).toBe(true);
  });

  it("échoue la connexion si le limiteur est indisponible au lieu de désactiver la protection", async () => {
    const appAvecRedisIndisponible = await appDeTest({
      limiteur: {
        verifier: async () => {
          throw new Error("Redis indisponible");
        },
      },
    });
    const reponse = await appAvecRedisIndisponible.inject({
      method: "POST",
      url: "/auth/connexion",
      payload: IDENTIFIANTS,
    });

    expect(reponse.statusCode).toBe(500);
    expect(reponse.json()).toMatchObject({ status: 500 });
  });

  it("applique la limite de connexion configurée", async () => {
    const appAvecLimiteBasse = await appDeTest({ limite: 1 });
    const reponses = await Promise.all([
      appAvecLimiteBasse.inject({ method: "POST", url: "/auth/connexion", payload: IDENTIFIANTS }),
      appAvecLimiteBasse.inject({ method: "POST", url: "/auth/connexion", payload: IDENTIFIANTS }),
    ]);

    expect(reponses.map((reponse) => reponse.statusCode)).toEqual([401, 429]);
    expect(reponses.map((reponse) => reponse.headers["ratelimit-limit"])).toEqual(["1", "1"]);
  });
});
