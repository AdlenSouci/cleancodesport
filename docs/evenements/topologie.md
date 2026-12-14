# Événement `InscriptionEnregistree`

Le corps du message suit le [schéma JSON de l'événement](../../contrats/evenements/inscription-enregistree.schema.json). Il contient toutes les données nécessaires au traitement : le worker ne rappelle pas l'API.

## Exchange et files

| Élément | Nom | Type / configuration |
|---|---|---|
| Exchange | `sport.evenements` | `topic`, durable |
| File principale | `sport.inscription.enregistree.q` | durable ; liée à `sport.inscription.enregistree` |
| Retry 1 s | `sport.inscription.enregistree.retry.1s` | durable ; TTL `1000` ms |
| Retry 2 s | `sport.inscription.enregistree.retry.2s` | durable ; TTL `2000` ms |
| Retry 4 s | `sport.inscription.enregistree.retry.4s` | durable ; TTL `4000` ms |
| Retry 8 s | `sport.inscription.enregistree.retry.8s` | durable ; TTL `8000` ms |
| File de rejet | `sport.evenements.rejet` | durable ; reçoit les messages invalides et ceux ayant épuisé leurs tentatives |

Chaque file de retry est liée à `sport.evenements` avec une clé de routage dédiée de même nom. À l'expiration, elle renvoie le message vers `sport.evenements` avec la clé `sport.inscription.enregistree` (dead-letter exchange et routing key).

La file de rejet est liée à l'exchange avec la clé `sport.evenements.rejet`. Elle n'est liée à aucune file de traitement : un message rejeté ne doit pas être consommé comme une inscription valide.

## Publication et en-têtes

- Clé de routage de l'événement : `sport.inscription.enregistree`.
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

## Second événement

La topologie de `CoursCree` sera ajoutée séparément à la partie E. Elle utilisera la même exchange et la même politique de retry/rejet, mais sa propre clé de routage et sa propre file principale.
