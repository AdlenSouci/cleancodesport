import Fastify, { type FastifyInstance } from "fastify";
import swagger from "@fastify/swagger";
import swaggerUi from "@fastify/swagger-ui";
import { fileURLToPath } from "node:url";
import { z } from "zod";
import type { JWK } from "jose";
import type { Inscrire, Jetons, Rafraichir, SeConnecter, SeDeconnecter } from "../../application/cas-usage";
import { LimiteDeDebitAtteinte, LimiteurMemoire, type LimiteurDebit } from "./limiteur-debit";
import {
  EmailDejaUtilise,
  EmailInvalide,
  ErreurAuth,
  IdentifiantsInvalides,
  RefreshTokenInvalide,
  RefreshTokenReutilise,
} from "../../domain/modele";

export interface CasUsageAuth {
  inscrire: Inscrire;
  seConnecter: SeConnecter;
  rafraichir: Rafraichir;
  seDeconnecter: SeDeconnecter;
  jwks: () => Promise<{ keys: JWK[] }>;
}

export interface ConfigurationLimiteurConnexion {
  limiteur?: LimiteurDebit;
  limite?: number;
}

const CorpsRefreshToken = z.object({
  refreshToken: z.string().min(1).max(512),
});

const Identifiants = z.object({
  email: z.string().trim().min(3).max(254),
  motDePasse: z.string().min(12).max(128),
});

const IdentifiantsConnexion = z.object({
  email: z.string().trim().min(1).max(254),
  motDePasse: z.string().min(1).max(128),
});

const DUREE_JETON_ACCES_SECONDES = 15 * 60;
export const LIMITE_CONNEXION_PAR_DEFAUT = 5;
const FENETRE_CONNEXION_SECONDES = 60;

const TYPE_BASE = "https://exemple.fr/problemes/";
const STATUTS = new Map<Function, number>([
  [EmailInvalide, 422],
  [EmailDejaUtilise, 409],
  [IdentifiantsInvalides, 401],
  [RefreshTokenInvalide, 401],
  [RefreshTokenReutilise, 401],
]);

const representerJetons = ({ accessToken, refreshToken }: Jetons) =>
  ({ accessToken, tokenType: "Bearer", expiresIn: DUREE_JETON_ACCES_SECONDES, refreshToken });
const CONTRAT = fileURLToPath(new URL("../../../openapi.yaml", import.meta.url));

class EntreeInvalide extends Error {
  constructor(readonly erreurs: { champ: string; message: string }[]) { super("Entrée invalide"); }
}

function valider<T>(schema: z.ZodType<T>, donnees: unknown): T {
  const r = schema.safeParse(donnees);
  if (!r.success) throw new EntreeInvalide(r.error.issues.map((i) => ({ champ: i.path.join("."), message: i.message })));
  return r.data;
}

export async function construireApp(
  cas: CasUsageAuth,
  configurationLimiteur: ConfigurationLimiteurConnexion = {},
): Promise<FastifyInstance> {
  const limiteurConnexion = configurationLimiteur.limiteur ?? new LimiteurMemoire();
  const limiteConnexion = configurationLimiteur.limite ?? LIMITE_CONNEXION_PAR_DEFAUT;
  const app = Fastify({ logger: process.env.NODE_ENV !== "test" });
  await app.register(swagger, { mode: "static", specification: { path: CONTRAT, baseDir: "" } });
  await app.register(swaggerUi, { routePrefix: "/docs" });

  app.setErrorHandler((erreur: Error & { statusCode?: number }, req, reply) => {
    if (erreur instanceof LimiteDeDebitAtteinte) {
      return reply
        .code(429)
        .type("application/problem+json")
        .header("Retry-After", erreur.retryApres)
        .send({
          type: `${TYPE_BASE}limite-debit-depassee`,
          title: "Trop de tentatives de connexion",
          status: 429,
          instance: req.url,
        });
    }

    const probleme =
      erreur instanceof EntreeInvalide
        ? { type: `${TYPE_BASE}entree-invalide`, title: erreur.message, status: 400, erreurs: erreur.erreurs }
        : erreur instanceof ErreurAuth
          ? { type: TYPE_BASE + erreur.code, title: erreur.message, status: STATUTS.get(erreur.constructor) ?? 400 }
          : erreur.statusCode && erreur.statusCode < 500
            ? { type: `${TYPE_BASE}requete-invalide`, title: erreur.message, status: erreur.statusCode }
            : (req.log.error(erreur), { type: `${TYPE_BASE}erreur-interne`, title: "Erreur interne", status: 500 });
    return reply.code(probleme.status).type("application/problem+json").send({ ...probleme, instance: req.url });
  });

  app.addHook("onRequest", async (req, reply) => {
    if (req.method !== "POST" || req.url.split("?")[0] !== "/auth/connexion") return;

    const decision = await limiteurConnexion.verifier(
      `connexion:${req.ip}`,
      limiteConnexion,
      FENETRE_CONNEXION_SECONDES,
    );
    reply
      .header("RateLimit-Limit", decision.limite)
      .header("RateLimit-Remaining", decision.restantes);
    if (!decision.autorisee) {
      throw new LimiteDeDebitAtteinte(decision.retryApres);
    }
  });

  app.get("/sante", async () => ({ statut: "ok" }));

  app.post("/auth/inscription", async (req, reply) => {
    const u = await cas.inscrire.executer(valider(Identifiants, req.body));
    return reply.code(201).send({ id: u.id, email: u.email.valeur, role: u.role });
  });

  app.post("/auth/connexion", async (req) =>
    representerJetons(await cas.seConnecter.executer(valider(IdentifiantsConnexion, req.body))));

  app.post("/auth/rafraichissement", async (req) => {
    const { refreshToken } = valider(CorpsRefreshToken, req.body);
    return representerJetons(await cas.rafraichir.executer(refreshToken));
  });

  app.post("/auth/deconnexion", async (req, reply) => {
    const { refreshToken } = valider(CorpsRefreshToken, req.body);
    await cas.seDeconnecter.executer(refreshToken);
    return reply.code(204).send();
  });

  app.get("/.well-known/jwks.json", async () => cas.jwks());

  return app;
}
