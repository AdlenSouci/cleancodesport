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
| Cours annulé | 409 | nouvelle inscription ou désinscription |
| Conflit de version | 409 | écriture concurrente sur un cours |
| Capacité < 1 | 422 | `POST /cours` |

Les schémas refusent les champs inconnus (`additionalProperties: false`).

## Captures Bruno (TP-04)

Dossier `docs/captures/` :

- `tp04-auth-inscription-201.png` — création de compte
- `tp04-auth-connexion-200.png` — login + `accessToken`
- `tp04-sport-cours-401.png` — `GET /cours` sans jeton
- `tp04-sport-sante-200.png` — `GET /sante` sans jeton
- `tp04-sport-cours-bearer-200.png` — `GET /cours` avec `Authorization: Bearer …`


## Événements asynchrones (TP-05)

Le service enregistre actuellement la désinscription ou l'annulation du cours en base puis publie `PlaceLiberee` ou `CoursAnnule` dans RabbitMQ : si RabbitMQ est indisponible après l'enregistrement, l'action peut être persistée sans événement publié, et la requête peut échouer malgré l'enregistrement métier. Une outbox corrigerait cette fenêtre en écrivant l'événement dans une table dédiée au sein de la même transaction métier ; un publieur séparé enverrait ensuite les lignes en attente avec confirmation RabbitMQ. Comme une panne entre la confirmation et le marquage de l'outbox peut provoquer un doublon, le consommateur doit rester idempotent.

Voir [la topologie et le contrat des événements](docs/evenements/topologie.md).
Pour les commandes de démarrage, les scénarios API et les preuves à capturer, voir le [guide d’utilisation du worker TP-05](docs/tp-05/guide-worker.md).
