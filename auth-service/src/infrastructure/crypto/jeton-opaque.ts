import { createHash, randomBytes } from "node:crypto";
import type { FabriqueJetonOpaque } from "../../application/ports";


export class FabriqueJetonOpaqueAleatoire implements FabriqueJetonOpaque {
  fabriquer() {
    const valeur = randomBytes(32).toString("base64url");
    return { valeur, empreinte: this.empreinteDe(valeur) };
  }

  empreinteDe(valeur: string) {
    return createHash("sha256").update(valeur).digest("hex");
  }
}
