# cleancodesport — réservation de cours de sport

## Équipe

| Composant | Langage | Référent |
|---|---|---|
| auth-service | TypeScript | Enzo Carbonara |
| sport-service | PHP 8.3 | Adlen Soucis |
| worker | C++ | Jade Hurpet |

**Sujet n° 8 — Cours de sport.** Invariant : un cours ne dépasse pas sa capacité ;
au-delà, l'inscription va en liste d'attente. Value object : `Capacite`.

## Architecture de sport-service

```mermaid
flowchart TB
    subgraph Infrastructure
        RepoMem["CoursRepositoryEnMemoire"]
    end
    subgraph Application
        CreerCours
        InscrireParticipant
        CoursRepository[["«interface» CoursRepository"]]
        GenId[["«interface» GenerateurIdentifiant"]]
        ErrApp["ErreurApplication ← CoursIntrouvable"]
    end
    subgraph Domain
        Cours["Cours (agrégat)"]
        Capacite["Capacite (value object)"]
        Resultat["ResultatInscription (enum)"]
        ErrDom["ErreurDomaine ← CapaciteInvalide, ParticipantDejaInscrit"]
    end

    RepoMem -. implémente .-> CoursRepository
    CreerCours --> CoursRepository
    CreerCours --> GenId
    InscrireParticipant --> CoursRepository
    CreerCours --> Cours
    InscrireParticipant --> Cours
    Cours --> Capacite
    Cours --> Resultat
```

Les dépendances vont toujours vers le bas : `Infrastructure → Application → Domain`.
`Domain` n'importe rien ; `Application` n'importe rien d'`Infrastructure`.
La doublure `GenerateurIdentifiantPrevisible` (tests) implémente `GenerateurIdentifiant`.


## Erreurs HTTP (TP-03)

Frontière retenue :
- **400** : entrée mal formée (type / format / champ manquant) — refusée à la frontière HTTP.
- **422** : forme correcte, mais règle métier refusée (ex. capacité < 1).
- **404** : ressource absente.
- **409** : conflit d'état (déjà inscrit, écriture concurrente).

| Erreur | Statut | Route |
|---|---|---|
| Corps JSON / champ invalide (ex. `places` en texte) | 400 | `POST /cours` |
| `limit` / `offset` hors bornes | 400 | `GET /cours` |
| `coursId` inconnu | 404 | `GET /cours/{coursId}` |
| Inscription absente | 404 | `GET /cours/{coursId}/inscriptions/{participantId}` |
| Participant déjà inscrit | 409 | `POST /cours/{coursId}/inscriptions` |
| Conflit de version | 409 | écriture concurrente sur un cours |
| Capacité < 1 | 422 | `POST /cours` |

Les schémas HTTP refusent les **champs inconnus** (`additionalProperties: false`) : le client
ne peut pas envoyer de propriétés hors contrat.