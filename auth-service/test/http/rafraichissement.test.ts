import { beforeEach, describe, expect, it } from "vitest";
import { appDeTest } from "./app-de-test";

const IDENTIFIANTS = { email: "ada@exemple.fr", motDePasse: "correct horse battery" };

describe("Rafraîchissement et déconnexion (HTTP)", () => {
  let app: Awaited<ReturnType<typeof appDeTest>>;

  const connexion = async () =>
    (await app.inject({ method: "POST", url: "/auth/connexion", payload: IDENTIFIANTS })).json();
  const rafraichir = (refreshToken: string) =>
    app.inject({ method: "POST", url: "/auth/rafraichissement", payload: { refreshToken } });

  beforeEach(async () => {
    app = await appDeTest();
    await app.inject({ method: "POST", url: "/auth/inscription", payload: IDENTIFIANTS });
  });

  it("POST /auth/rafraichissement renvoie 200 et une nouvelle paire de jetons", async () => {
    const { refreshToken } = await connexion();

    const r = await rafraichir(refreshToken);

    expect(r.statusCode).toBe(200);
    const corps = r.json();
    expect(corps.tokenType).toBe("Bearer");
    expect(corps.refreshToken).not.toBe(refreshToken);
  });

  it("scénario de vol : l'ancien token est refusé, puis le token légitime de la même famille aussi", async () => {
    const { refreshToken: ancien } = await connexion();
    const { refreshToken: legitime } = (await rafraichir(ancien)).json();

    const rejeu = await rafraichir(ancien);
    expect(rejeu.statusCode).toBe(401);
    expect(rejeu.json().type).toContain("refresh-token-reutilise");

    const apres = await rafraichir(legitime);
    expect(apres.statusCode).toBe(401);
    expect(apres.json().type).toContain("refresh-token-invalide");
  });

  it("401 au format Problem Details pour un refresh token inconnu", async () => {
    const r = await rafraichir("jamais-emis");

    expect(r.statusCode).toBe(401);
    expect(r.headers["content-type"]).toContain("application/problem+json");
  });

  it("400 si le corps ne contient pas de refresh token", async () => {
    const r = await app.inject({ method: "POST", url: "/auth/rafraichissement", payload: {} });

    expect(r.statusCode).toBe(400);
  });

  it("POST /auth/deconnexion renvoie 204 et révoque la session", async () => {
    const { refreshToken } = await connexion();

    const r = await app.inject({ method: "POST", url: "/auth/deconnexion", payload: { refreshToken } });

    expect(r.statusCode).toBe(204);
    expect((await rafraichir(refreshToken)).statusCode).toBe(401);
  });
});
