import { randomUUID } from "node:crypto";
import { exportJWK, generateKeyPair, SignJWT, type CryptoKey, type JWK } from "jose";
import type { EmetteurJetonAcces, Horloge } from "../../application/ports";
import type { Role } from "../../domain/modele";

const DUREE_SECONDES = 15 * 60;

export interface ConfigJwt {
  issuer: string;   
  audience: string; 
  horloge: Horloge;
}
export class EmetteurJwtJose implements EmetteurJetonAcces {
  private constructor(
    private readonly clePrivee: CryptoKey,
    private readonly clePublique: CryptoKey,
    private readonly kid: string,
    private readonly config: ConfigJwt,
  ) {}

  static async creer(config: ConfigJwt): Promise<EmetteurJwtJose> {
    const { privateKey, publicKey } = await generateKeyPair("RS256", { extractable: true });
    return new EmetteurJwtJose(privateKey, publicKey, randomUUID(), config);
  }

  async emettre(u: { id: string; role: Role }): Promise<string> {
    const iat = Math.floor(this.config.horloge.maintenant().getTime() / 1000);
    return new SignJWT({ role: u.role })
      .setProtectedHeader({ alg: "RS256", kid: this.kid })
      .setSubject(u.id)
      .setIssuer(this.config.issuer)
      .setAudience(this.config.audience)
      .setIssuedAt(iat)
      .setExpirationTime(iat + DUREE_SECONDES)
      .sign(this.clePrivee);
  }

  async jwks(): Promise<{ keys: JWK[] }> {
    const publique = await exportJWK(this.clePublique);
    return { keys: [{ ...publique, kid: this.kid, alg: "RS256", use: "sig" }] };
  }
}
