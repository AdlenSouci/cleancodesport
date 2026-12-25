import { Inscrire, Rafraichir, SeConnecter, SeDeconnecter } from "../../src/application/cas-usage";
import { HacheurArgon2 } from "../../src/infrastructure/crypto/argon2";
import { FabriqueJetonOpaqueAleatoire } from "../../src/infrastructure/crypto/jeton-opaque";
import { EmetteurJwtJose } from "../../src/infrastructure/crypto/jwt";
import {
  construireApp,
  type ConfigurationLimiteurConnexion,
} from "../../src/infrastructure/http/app";
import { LimiteurMemoire } from "../../src/infrastructure/http/limiteur-debit";
import {
  RefreshTokenRepositoryMemoire,
  UtilisateurRepositoryMemoire,
} from "../../src/infrastructure/memoire/repositories-memoire";
import { GenerateurUuid, HorlogeSysteme, RolesParConfiguration } from "../../src/infrastructure/systeme/systeme";

export const ISSUER = "http://auth-service:3001";
export const AUDIENCE = "sport-service";

export async function appDeTest(configurationLimiteur: ConfigurationLimiteurConnexion = {}) {
  const utilisateurs = new UtilisateurRepositoryMemoire();
  const refreshTokens = new RefreshTokenRepositoryMemoire();
  const hacheur = new HacheurArgon2();
  const ids = new GenerateurUuid();
  const horloge = new HorlogeSysteme();
  const fabrique = new FabriqueJetonOpaqueAleatoire();
  const emetteur = await EmetteurJwtJose.creer({ issuer: ISSUER, audience: AUDIENCE, horloge });

  return construireApp({
    inscrire: new Inscrire(utilisateurs, hacheur, ids, new RolesParConfiguration()),
    seConnecter: new SeConnecter(utilisateurs, hacheur, emetteur, fabrique, refreshTokens, ids, horloge),
    rafraichir: new Rafraichir(utilisateurs, emetteur, fabrique, refreshTokens, ids, horloge),
    seDeconnecter: new SeDeconnecter(fabrique, refreshTokens, horloge),
    jwks: () => emetteur.jwks(),
  }, { limiteur: new LimiteurMemoire(), ...configurationLimiteur });
}
