import { randomUUID } from "node:crypto";
import Redis from "ioredis";
import { afterEach, beforeEach, describe, expect, it } from "vitest";
import { LimiteurDebitRedis } from "../../src/infrastructure/http/limiteur-debit-redis";

const redisUrl = process.env.REDIS_URL ?? "";
const decrireIntegration = redisUrl ? describe : describe.skip;

decrireIntegration("LimiteurDebitRedis", () => {
  let redisA: Redis;
  let redisB: Redis;
  let limiteurA: LimiteurDebitRedis;
  let limiteurB: LimiteurDebitRedis;
  let cle: string;

  beforeEach(async () => {
    redisA = new Redis(redisUrl, {
      lazyConnect: true,
      enableOfflineQueue: false,
      maxRetriesPerRequest: 1,
    });
    redisB = new Redis(redisUrl, {
      lazyConnect: true,
      enableOfflineQueue: false,
      maxRetriesPerRequest: 1,
    });
    limiteurA = new LimiteurDebitRedis(redisA);
    limiteurB = new LimiteurDebitRedis(redisB);
    cle = `test:${randomUUID()}`;
    await Promise.all([redisA.connect(), redisB.connect()]);
  });

  afterEach(() => {
    redisA.disconnect();
    redisB.disconnect();
  });

  it("partage atomiquement un compteur entre deux adapters", async () => {
    await expect(limiteurA.verifier(cle, 1, 60)).resolves.toMatchObject({
      autorisee: true,
      restantes: 0,
    });
    await expect(limiteurB.verifier(cle, 1, 60)).resolves.toMatchObject({
      autorisee: false,
      restantes: 0,
      retryApres: expect.any(Number),
    });
  });
});
