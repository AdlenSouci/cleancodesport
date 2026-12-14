import { createLocalJWKSet, decodeProtectedHeader, jwtVerify } from "jose";
import { describe, expect, it } from "vitest";
import { EmetteurJwtJose } from "../../src/infrastructure/crypto/jwt";

const MAINTENANT = new Date("2026-12-14T10:00:00Z");
const config = {
  issuer: "http://auth-service:3001",
  audience: "sport-service",
  horloge: { maintenant: () => MAINTENANT },
};
const verification = { issuer: config.issuer, audience: config.audience, algorithms: ["RS256"], currentDate: MAINTENANT };

describe("EmetteurJwtJose", () => {
  it("émet un JWT RS256 vérifiable avec la clé publiée dans le JWKS", async () => {
    const emetteur = await EmetteurJwtJose.creer(config);

    const jeton = await emetteur.emettre({ id: "u-1", role: "membre" });
    const { payload } = await jwtVerify(jeton, createLocalJWKSet(await emetteur.jwks()), verification);

    expect(payload.sub).toBe("u-1");
    expect(payload.role).toBe("membre");
    expect(payload.iss).toBe(config.issuer);
    expect(payload.aud).toBe(config.audience);
  });

  it("expire 15 minutes après l'émission, iat venant de l'horloge injectée", async () => {
    const emetteur = await EmetteurJwtJose.creer(config);

    const jeton = await emetteur.emettre({ id: "u-1", role: "membre" });
    const { payload } = await jwtVerify(jeton, createLocalJWKSet(await emetteur.jwks()), verification);

    expect(payload.iat).toBe(MAINTENANT.getTime() / 1000);
    expect(payload.exp! - payload.iat!).toBe(15 * 60);
  });

  it("annonce dans l'en-tête un kid présent dans le JWKS", async () => {
    const emetteur = await EmetteurJwtJose.creer(config);

    const jeton = await emetteur.emettre({ id: "u-1", role: "membre" });
    const entete = decodeProtectedHeader(jeton);
    const { keys } = await emetteur.jwks();

    expect(entete.alg).toBe("RS256");
    expect(keys.map((k) => k.kid)).toContain(entete.kid);
  });

  it("ne publie que la clé publique dans le JWKS", async () => {
    const { keys } = await (await EmetteurJwtJose.creer(config)).jwks();

    expect(keys).toHaveLength(1);
    expect(keys[0]).not.toHaveProperty("d"); // "d" = exposant privé RSA : ne doit jamais sortir
    expect(keys[0]).toMatchObject({ kty: "RSA", alg: "RS256", use: "sig" });
  });

  it("chaque démarrage génère une nouvelle clé : un nouveau kid", async () => {
    const a = await EmetteurJwtJose.creer(config);
    const b = await EmetteurJwtJose.creer(config);

    expect((await a.jwks()).keys[0].kid).not.toBe((await b.jwks()).keys[0].kid);
  });

  it("refuse un jeton signé par une autre clé", async () => {
    const emetteur = await EmetteurJwtJose.creer(config);
    const autre = await EmetteurJwtJose.creer(config);

    const jeton = await emetteur.emettre({ id: "u-1", role: "membre" });

    await expect(jwtVerify(jeton, createLocalJWKSet(await autre.jwks()), verification)).rejects.toThrow();
  });
});
