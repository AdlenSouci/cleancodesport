# cleancodesport

Sujet 8 — réservation de cours de sport.

Équipe :
- auth-service (TypeScript) : Enzo Carbonara
- sport-service (PHP) : Adlen Souci
- worker (C++) : Jade Hurpet

Un cours ne dépasse pas sa capacité. S'il n'y a plus de place, l'inscription va en liste d'attente.

## Erreurs HTTP (TP-03)

- **400** : JSON / champs invalides (refusés avant le métier)
- **422** : données OK en forme, mais règle métier refusée (ex. capacité < 1)
- **404** : ressource introuvable
- **409** : conflit (déjà inscrit, écriture concurrente)

| Erreur | Statut | Route |
|---|---|---|
| Corps JSON / champ invalide (ex. `places` en texte) | 400 | `POST /cours` |
| `limit` / `offset` hors bornes | 400 | `GET /cours` |
| `coursId` inconnu | 404 | `GET /cours/{coursId}` |
| Inscription absente | 404 | `GET /cours/{coursId}/inscriptions/{participantId}` |
| Participant déjà inscrit | 409 | `POST /cours/{coursId}/inscriptions` |
| Conflit de version | 409 | écriture concurrente sur un cours |
| Capacité < 1 | 422 | `POST /cours` |

Les schémas refusent les champs inconnus (`additionalProperties: false`).
