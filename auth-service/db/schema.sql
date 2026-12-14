CREATE TABLE IF NOT EXISTS utilisateurs (
  id                UUID PRIMARY KEY,
  email             VARCHAR(254) NOT NULL UNIQUE,
  hash_mot_de_passe VARCHAR(200) NOT NULL,
  role              VARCHAR(20) NOT NULL
);

-- Refresh tokens : seule l'empreinte (SHA-256) est stockée, jamais la valeur donnée au client.
-- Une famille = une connexion ; toutes les rotations qui en découlent partagent la famille.
CREATE TABLE IF NOT EXISTS refresh_tokens (
  id             UUID PRIMARY KEY,
  famille        UUID NOT NULL,
  utilisateur_id UUID NOT NULL REFERENCES utilisateurs (id) ON DELETE CASCADE,
  empreinte      CHAR(64) NOT NULL UNIQUE,
  expire_le      TIMESTAMPTZ NOT NULL,
  utilise_le     TIMESTAMPTZ,
  revoque_le     TIMESTAMPTZ
);

CREATE INDEX IF NOT EXISTS idx_refresh_tokens_famille ON refresh_tokens (famille);
