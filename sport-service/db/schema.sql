-- Schéma sport-service. Les CREATE IF NOT EXISTS peuvent être appliqués sans effacer le volume :
-- docker compose exec -T postgres psql -U app -d sport -f /schemas/sport.sql

CREATE TABLE IF NOT EXISTS cours (
  id         UUID PRIMARY KEY,
  intitule   VARCHAR(200) NOT NULL,
  places     INTEGER NOT NULL CHECK (places >= 1),
  debut      TIMESTAMPTZ NOT NULL,
  statut     VARCHAR(20) NOT NULL DEFAULT 'actif'
               CHECK (statut IN ('actif', 'annule')),
  version    INTEGER NOT NULL DEFAULT 1 CHECK (version >= 1)
);

ALTER TABLE cours
  ADD COLUMN IF NOT EXISTS statut VARCHAR(20) NOT NULL DEFAULT 'actif';

DO $$
BEGIN
  IF NOT EXISTS (
    SELECT 1
    FROM pg_constraint
    WHERE conname = 'cours_statut_check'
      AND conrelid = 'cours'::regclass
  ) THEN
    ALTER TABLE cours
      ADD CONSTRAINT cours_statut_check CHECK (statut IN ('actif', 'annule'));
  END IF;
END
$$;

-- Participants d'un cours : inscrits ou liste d'attente (ordre = position).
CREATE TABLE IF NOT EXISTS inscriptions (
  cours_id       UUID NOT NULL REFERENCES cours (id) ON DELETE CASCADE,
  participant_id UUID NOT NULL,
  statut         VARCHAR(20) NOT NULL
                   CHECK (statut IN ('inscrit', 'en_liste_attente')),
  position       INTEGER NOT NULL CHECK (position >= 1),
  PRIMARY KEY (cours_id, participant_id)
);

CREATE INDEX IF NOT EXISTS idx_inscriptions_cours_statut_position
  ON inscriptions (cours_id, statut, position);

CREATE TABLE IF NOT EXISTS evenements_traites (
  event_id   UUID PRIMARY KEY,
  traite_le  TIMESTAMPTZ NOT NULL DEFAULT now()
);
