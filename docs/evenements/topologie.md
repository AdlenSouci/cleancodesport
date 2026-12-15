# Événement `PlaceLiberee`

Le corps du message suit le [schéma JSON de l'événement](../../contrats/evenements/place-liberee.schema.json). Il contient les identifiants du cours, du participant libéré et du premier participant en attente ; le worker n'a pas à rappeler l'API pour connaître la cible de la promotion. `premierEnAttenteId` vaut `null` si la file d'attente est vide.

## Exchange et files

| Élément | Nom | Type / configuration |
|---|---|---|
| Exchange | `sport.evenements` | `topic`, durable |
| File principale | `sport.place.liberee.q` | durable ; liée à `sport.place.liberee` |
| Retry 1 s | `sport.place.liberee.retry.1s` | durable ; TTL `1000` ms |
| Retry 2 s | `sport.place.liberee.retry.2s` | durable ; TTL `2000` ms |
| Retry 4 s | `sport.place.liberee.retry.4s` | durable ; TTL `4000` ms |
| Retry 8 s | `sport.place.liberee.retry.8s` | durable ; TTL `8000` ms |
| File de rejet | `sport.evenements.rejet` | durable ; reçoit les messages invalides et ceux ayant épuisé leurs tentatives |

Chaque file de retry est liée à `sport.evenements` avec une clé de routage dédiée de même nom. À l'expiration, elle renvoie le message vers `sport.evenements` avec la clé `sport.place.liberee` (dead-letter exchange et routing key).

La file de rejet est liée à l'exchange avec la clé `sport.evenements.rejet`. Elle n'est liée à aucune file de traitement : un message rejeté ne doit pas être consommé comme une `PlaceLiberee` valide.

## Publication et en-têtes

- Clé de routage de l'événement : `sport.place.liberee`.
- `content_type` : `application/json`.
- `delivery_mode` : `2` (message persistant).
- `message_id` : la valeur `eventId` du corps.
- `x-attempt` : entier indiquant la tentative en cours ; l'adapter le définit à `1` à la publication initiale.
- `x-original-routing-key` : clé d'origine ajoutée lors du transfert vers la file de rejet.
- `x-reject-reason` : raison lisible ajoutée lors du transfert vers la file de rejet (contrat invalide ou tentatives épuisées).

Le worker valide le corps avec le schéma avant traitement. Un message invalide est transféré directement en rejet, sans retry. Après un échec de traitement à la tentative `n` :

| Tentative échouée | Action |
|---:|---|
| 1 | retry 1 s ; prochaine tentative `2` |
| 2 | retry 2 s ; prochaine tentative `3` |
| 3 | retry 4 s ; prochaine tentative `4` |
| 4 | retry 8 s ; prochaine tentative `5` |
| 5 | file de rejet |

Le transfert vers retry ou rejet doit être confirmé par RabbitMQ avant l'acquittement du message original.

## Événement `CoursAnnule`

Le corps suit le [schéma JSON de `CoursAnnule`](../../contrats/evenements/cours-annule.schema.json). Il contient la liste complète des inscrits et des personnes en attente, afin que le worker puisse notifier tout le monde sans rappeler l'API. L'annulation conserve le cours et ses inscriptions avec le statut `annule`.

| Élément | Nom | Type / configuration |
|---|---|---|
| Clé de routage | `sport.cours.annule` | distincte de `PlaceLiberee` |
| File principale | `sport.cours.annule.q` | durable |
| Retry 1/2/4/8 s | `sport.cours.annule.retry.1s`, `.2s`, `.4s`, `.8s` | durable ; mêmes TTL et politique |

Chaque file de retry est liée à l'exchange sous son propre nom et dead-letter vers `sport.evenements` avec la clé `sport.cours.annule`. Les deux événements utilisent le même exchange durable `sport.evenements` et la même file de rejet `sport.evenements.rejet`, mais leurs files principales et de retry sont distinctes.

L'API publie un message persistant avec `message_id = eventId`, `content_type = application/json` et `x-attempt = 1`, et attend le publisher confirm. Le worker valide le corps selon le schéma associé à la clé avant de notifier. `WORKER_FAILURE_RATE` simule une défaillance avant la notification ; l'événement n'est marqué traité qu'après le succès de toutes les notifications.

## Idempotence

Le worker enregistre `eventId` dans `sport.evenements_traites`, dont la clé primaire empêche les doubles insertions. Pour `PlaceLiberee`, l'insertion du marqueur, la promotion du participant, la renumérotation de la liste d'attente et l'incrément de version sont dans la même transaction PostgreSQL. Un doublon est ignoré ; si cette transaction échoue, son marqueur est annulé avec l'effet et l'événement peut être rejoué.

Pour `CoursAnnule`, le worker ignore un identifiant déjà traité et n'insère le marqueur qu'après la réussite de la notification simulée. La notification étant un effet externe, un arrêt brutal entre l'envoi réel et l'enregistrement du marqueur peut encore produire une nouvelle tentative ; un service de notification de production devrait aussi accepter une clé d'idempotence.

## Simulation des pannes

Le worker lit `WORKER_FAILURE_RATE`, un nombre entre `0` et `1`, et peut échouer aléatoirement avant l'appel à l'adapter PostgreSQL. Compose utilise `0.5` par défaut pour rendre les retries observables ; mettre la valeur à `0` désactive la simulation et à `1` permet de vérifier le transfert en rejet après cinq échecs.
.
