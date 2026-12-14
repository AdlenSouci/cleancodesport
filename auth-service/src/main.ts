import pg from "pg";
import { Inscrire, Rafraichir, SeConnecter, SeDeconnecter } from "./application/cas-usage";
import { HacheurArgon2 } from "./infrastructure/crypto/argon2";
import { FabriqueJetonOpaqueAleatoire } from "./infrastructure/crypto/jeton-opaque";
import { EmetteurJwtJose } from "./infrastructure/crypto/jwt";
import { construireApp } from "./infrastructure/http/app";
import {
  RefreshTokenRepositoryPostgres,
  UtilisateurRepositoryPostgres,
} from "./infrastructure/postgres/repositories-postgres";
import { GenerateurUuid, HorlogeSysteme, RolesParConfiguration } from "./infrastructure/systeme/systeme";

const pool = new pg.Pool({ connectionString: process.env.DATABASE_URL });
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
});

await app.listen({ host: "0.0.0.0", port: Number(process.env.PORT ?? 3001) });
