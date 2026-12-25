import pg from "pg";
import Redis from "ioredis";
import { Inscrire, Rafraichir, SeConnecter, SeDeconnecter } from "./application/cas-usage";
import { HacheurArgon2 } from "./infrastructure/crypto/argon2";
import { FabriqueJetonOpaqueAleatoire } from "./infrastructure/crypto/jeton-opaque";
import { EmetteurJwtJose } from "./infrastructure/crypto/jwt";
import { construireApp, LIMITE_CONNEXION_PAR_DEFAUT } from "./infrastructure/http/app";
import { LimiteurDebitRedis } from "./infrastructure/http/limiteur-debit-redis";
import {
  RefreshTokenRepositoryPostgres,
  UtilisateurRepositoryPostgres,
} from "./infrastructure/postgres/repositories-postgres";
import { GenerateurUuid, HorlogeSysteme, RolesParConfiguration } from "./infrastructure/systeme/systeme";

const limiteConnexion = Number(process.env.AUTH_RATE_LIMIT_MAX ?? LIMITE_CONNEXION_PAR_DEFAUT);
if (!Number.isSafeInteger(limiteConnexion) || limiteConnexion < 1) {
  throw new Error("AUTH_RATE_LIMIT_MAX doit être un entier positif");
}

const pool = new pg.Pool({ connectionString: process.env.DATABASE_URL });
const redis = new Redis(process.env.REDIS_URL ?? "redis://127.0.0.1:6379", {
  enableOfflineQueue: false,
  maxRetriesPerRequest: 1,
  connectTimeout: 5000,
});
redis.on("error", (erreur: Error) => {
  console.error("Erreur Redis dans auth-service:", erreur.message);
});
const utilisateurs = new UtilisateurRepositoryPostgres(pool);
const refreshTokens = new RefreshTokenRepositoryPostgres(pool);

const hacheur = new HacheurArgon2();
const ids = new GenerateurUuid();
const horloge = new HorlogeSysteme();
const fabrique = new FabriqueJetonOpaqueAleatoire();

const emetteur = await EmetteurJwtJose.creer({
  issuer: process.env.JWT_ISSUER ?? "http://auth-service:3001",
  audience: process.env.JWT_AUDIENCE ?? "sport-service",
  horloge,
});

const app = await construireApp({
  inscrire: new Inscrire(utilisateurs, hacheur, ids, new RolesParConfiguration(process.env.ROLES_ADMIN)),
  seConnecter: new SeConnecter(utilisateurs, hacheur, emetteur, fabrique, refreshTokens, ids, horloge),
  rafraichir: new Rafraichir(utilisateurs, emetteur, fabrique, refreshTokens, ids, horloge),
  seDeconnecter: new SeDeconnecter(fabrique, refreshTokens, horloge),
  jwks: () => emetteur.jwks(),
}, {
  limiteur: new LimiteurDebitRedis(redis),
  limite: limiteConnexion,
});

await app.listen({ host: "0.0.0.0", port: Number(process.env.PORT ?? 3001) });
