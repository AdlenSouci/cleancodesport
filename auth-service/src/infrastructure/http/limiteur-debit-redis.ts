import type Redis from "ioredis";
import type { DecisionLimiteur, LimiteurDebit } from "./limiteur-debit";

const INCREMENTER_AVEC_EXPIRATION = `
local nombre = redis.call("INCR", KEYS[1])
if nombre == 1 then
  redis.call("PEXPIRE", KEYS[1], ARGV[1])
end
return { nombre, redis.call("PTTL", KEYS[1]) }
`;

export class LimiteurDebitRedis implements LimiteurDebit {
  constructor(
    private readonly redis: Redis,
    private readonly prefixe = "auth:limiteur:",
  ) {}

  async verifier(cle: string, limite: number, fenetreSecondes: number): Promise<DecisionLimiteur> {
    if (!Number.isSafeInteger(limite) || limite < 1) {
      throw new RangeError("La limite doit être un entier positif");
    }
    if (!Number.isSafeInteger(fenetreSecondes) || fenetreSecondes < 1) {
      throw new RangeError("La fenêtre doit être un entier positif");
    }
    const fenetreMillisecondes = fenetreSecondes * 1000;
    if (!Number.isSafeInteger(fenetreMillisecondes)) {
      throw new RangeError("La fenêtre dépasse la durée prise en charge");
    }

    const resultat: unknown = await this.redis.eval(
      INCREMENTER_AVEC_EXPIRATION,
      1,
      `${this.prefixe}${cle}`,
      String(fenetreMillisecondes),
    );
    if (
      !Array.isArray(resultat)
      || resultat.length !== 2
      || typeof resultat[0] !== "number"
      || !Number.isSafeInteger(resultat[0])
      || typeof resultat[1] !== "number"
      || !Number.isSafeInteger(resultat[1])
      || resultat[0] < 1
      || resultat[1] < 0
    ) {
      throw new Error("Réponse Redis invalide pour le limiteur de débit");
    }

    const [nombre, ttlMillisecondes] = resultat;
    return {
      autorisee: nombre <= limite,
      limite,
      restantes: Math.max(0, limite - nombre),
      retryApres: Math.max(1, Math.ceil(ttlMillisecondes / 1000)),
    };
  }
}
