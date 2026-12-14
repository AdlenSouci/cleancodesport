import { describe, expect, it } from "vitest";
import { FabriqueJetonOpaqueAleatoire } from "../../src/infrastructure/crypto/jeton-opaque";

describe("FabriqueJetonOpaqueAleatoire", () => {
  const fabrique = new FabriqueJetonOpaqueAleatoire();

  it("produit une valeur différente à chaque appel", () => {
    expect(fabrique.fabriquer().valeur).not.toBe(fabrique.fabriquer().valeur);
  });

  it("donne une empreinte différente de la valeur, et retrouvable à partir de la valeur", () => {
    const { valeur, empreinte } = fabrique.fabriquer();

    expect(empreinte).not.toBe(valeur);
    expect(fabrique.empreinteDe(valeur)).toBe(empreinte);
  });

  it("produit une valeur assez longue pour ne pas être devinée (256 bits)", () => {
    // 32 octets en base64url = 43 caractères
    expect(fabrique.fabriquer().valeur).toHaveLength(43);
  });
});
