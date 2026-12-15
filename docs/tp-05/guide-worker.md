# TP-05 — guide d’utilisation et de vérification du worker

Ce guide explique les deux événements asynchrones du projet, le rôle du worker C++ et les commandes utiles pour le démarrer, le tester et observer son fonctionnement. Les exemples sont prévus pour Windows et PowerShell, sauf mention contraire.

Pour les contrats complets et les noms de toutes les files, voir [la topologie RabbitMQ](../evenements/topologie.md), le schéma [`PlaceLiberee`](../../contrats/evenements/place-liberee.schema.json) et le schéma [`CoursAnnule`](../../contrats/evenements/cours-annule.schema.json).

## 1. Le rôle du worker

Le worker est un second point d’entrée du service métier, écrit en C++. Il est construit et lancé comme service Docker Compose, séparément de l’API PHP. Il ne rappelle pas l’API : les informations nécessaires au traitement sont déjà dans le corps JSON de l’événement.

Les services communiquent dans le réseau Docker avec leurs noms Compose :

| Service | Rôle | Adresse depuis Windows |
|---|---|---|
| `sport-service` | API métier PHP et publication des événements | `http://localhost:3000` |
| `worker` | Consommation, validation et traitement des événements | pas de port HTTP |
| `postgres` | Données métier et registre d’idempotence | `localhost:5433` |
| `rabbitmq` | Exchange, files, retry et rejet | `localhost:5672` ; interface `http://localhost:15672` |

Dans les conteneurs, le worker se connecte à `rabbitmq:5672` et à `postgres:5432`. Il reçoit ces adresses par variables d’environnement dans [`compose.yaml`](../../compose.yaml).

## 2. Les deux parcours métier

### `PlaceLiberee` — promouvoir la liste d’attente

1. Un participant annule son inscription par `DELETE /cours/{coursId}/inscriptions/{participantId}`.
2. Le service PHP enregistre la désinscription. Il ne publie l’événement que si la personne occupait une place, et non si elle était seulement en attente.
3. Le publieur envoie un message persistant sur l’exchange `sport.evenements`, avec la clé `sport.place.liberee`. Il attend la confirmation de RabbitMQ.
4. Le worker reçoit le message dans `sport.place.liberee.q`, valide son contrat, puis appelle PostgreSQL.
5. Dans une transaction, PostgreSQL enregistre `eventId`, verrouille le cours et promeut le premier participant en attente. Le marqueur et la promotion sont annulés ensemble si la transaction échoue.
6. Le worker acquitte le message après le traitement ou après avoir confirmé son transfert vers une file de retry ou de rejet.

### `CoursAnnule` — notifier les participants

1. Un administrateur annule un cours par `DELETE /cours/{coursId}`.
2. Le cours n’est pas supprimé : son statut devient `annule`, et ses inscriptions sont conservées.
3. Après l’enregistrement, le service publie `CoursAnnule` avec les identifiants des inscrits et des personnes en attente, sous la clé `sport.cours.annule`.
4. Le worker consomme `sport.cours.annule.q`, valide le contrat et simule les notifications par des lignes de journal.
5. Il enregistre `eventId` dans `evenements_traites` après le succès des notifications. Si l’effet échoue, le marqueur n’est pas enregistré et le message reste rejouable.

Les clés et files principales sont distinctes : chaque événement arrive au bon traitement. Les deux partagent l’exchange, la file de rejet et les délais de retry.

## 3. Validation, retry, rejet et idempotence

À la réception, le worker sélectionne le schéma selon la clé de routage. Un corps invalide part directement dans `sport.evenements.rejet`, sans exécuter le traitement. Les messages valides commencent à la tentative `1`.

| Tentative échouée | Action |
|---:|---|
| 1 | retry après 1 seconde |
| 2 | retry après 2 secondes |
| 3 | retry après 4 secondes |
| 4 | retry après 8 secondes |
| 5 | transfert vers la file de rejet |

Les files de retry utilisent un TTL et renvoient le message vers sa file principale par dead-letter. Lors d’un transfert, le worker attend la confirmation RabbitMQ avant d’acquitter le message original.

Les deux traitements utilisent `evenements_traites`, dont `event_id` est une clé primaire :

- Pour `PlaceLiberee`, le marqueur, la promotion et la mise à jour des positions sont dans la même transaction PostgreSQL.
- Pour `CoursAnnule`, le worker ignore un identifiant déjà marqué et enregistre le marqueur après l’effet. Un arrêt brutal après une notification externe mais avant l’écriture du marqueur peut toutefois entraîner une nouvelle tentative ; un service de notification réel devrait lui aussi accepter une clé d’idempotence.

La variable `WORKER_FAILURE_RATE` simule une panne avant l’effet. Sa valeur Compose par défaut est `0.5`. `0` désactive la simulation ; `1` force l’échec à chaque tentative et permet de vérifier le transfert final en rejet. Avec `0.5`, un échec est aléatoire : un événement peut aussi réussir dès la première tentative.

## 4. Démarrer les services

Ouvre PowerShell à la racine du dépôt :

```powershell
Set-Location C:\Users\jadeh\Documents\GitHub\cleancodesport
docker compose up -d --build
docker compose ps
docker compose logs --tail 30 worker
```

Le journal doit indiquer que le worker consomme `sport.place.liberee.q` et `sport.cours.annule.q`. Pour suivre les événements en direct :

```powershell
docker compose logs -f worker
```

`Ctrl+C` arrête seulement le suivi des logs, pas le conteneur.

Si le volume PostgreSQL existe déjà et que le schéma a changé, applique la migration additive. Ne supprime pas le volume avec `docker compose down -v` :

```powershell
docker compose exec -T postgres psql -v ON_ERROR_STOP=1 -U app -d sport -f /schemas/sport.sql
```

## 5. Exécuter les tests automatisés

Le build du worker compile le programme et exécute ses tests C++ via CTest :

```powershell
docker compose build worker
```

Le conteneur étant démarré, tu peux aussi relancer CTest directement :

```powershell
docker compose exec worker ctest --test-dir /app/build --output-on-failure
```

Pour les tests PHP, si Composer n’est pas installé sur Windows, lance-les dans le conteneur Composer depuis la racine du dépôt.

**PowerShell :**

```powershell
docker run --rm -v "${PWD}\sport-service:/app" -w /app composer:2 sh -c "composer install --ignore-platform-req=ext-sockets --no-interaction --no-progress && composer test"
```

**CMD.exe :**

```cmd
docker run --rm -v "%CD%\sport-service:/app" -w /app composer:2 sh -c "composer install --ignore-platform-req=ext-sockets --no-interaction --no-progress && composer test"
```

Ces commandes supposent que le répertoire courant est la racine `cleancodesport`, afin que le volume monté contienne `sport-service/composer.json`. Elles installent les dépendances dans `sport-service/vendor`, sans modifier les fichiers de dépendances.

## 6. Tester `PlaceLiberee` depuis l’API

Il faut un jeton Bearer valide. Les exemples supposent qu’il est déjà disponible dans `$adminToken`. Pour les opérations réservées à un participant, utilise de préférence les identifiants UUID de comptes de test ; l’API valide leur format UUID.

```powershell
$headers = @{ Authorization = "Bearer $adminToken" }
$aliceId = [guid]::NewGuid().ToString()
$bobId = [guid]::NewGuid().ToString()
$debut = (Get-Date).AddDays(1).ToString('yyyy-MM-ddTHH:mm:sszzz')

$cours = Invoke-RestMethod -Method Post `
  -Uri 'http://localhost:3000/cours' `
  -Headers $headers `
  -ContentType 'application/json' `
  -Body (@{ intitule = 'TP05 — promotion'; places = 1; debut = $debut } | ConvertTo-Json)
$coursId = $cours.id

Invoke-RestMethod -Method Post `
  -Uri "http://localhost:3000/cours/$coursId/inscriptions" `
  -Headers $headers -ContentType 'application/json' `
  -Body (@{ participantId = $aliceId } | ConvertTo-Json)

Invoke-RestMethod -Method Post `
  -Uri "http://localhost:3000/cours/$coursId/inscriptions" `
  -Headers $headers -ContentType 'application/json' `
  -Body (@{ participantId = $bobId } | ConvertTo-Json)
```

Bob doit d’abord être en liste d’attente. Libère la place d’Alice, puis vérifie la ressource de Bob :

```powershell
Invoke-RestMethod -Method Delete `
  -Uri "http://localhost:3000/cours/$coursId/inscriptions/$aliceId" `
  -Headers $headers

Start-Sleep -Seconds 2
Invoke-RestMethod -Method Get `
  -Uri "http://localhost:3000/cours/$coursId/inscriptions/$bobId" `
  -Headers $headers
```

Le résultat attendu pour Bob est `statut: inscrit`. Si le worker a simulé une panne, consulte ses logs et laisse les retries se terminer avant de conclure.

## 7. Tester `CoursAnnule` depuis l’API

Crée un second cours, inscris Alice et Bob, puis annule-le avec le jeton admin :

```powershell
$coursAnnulation = Invoke-RestMethod -Method Post `
  -Uri 'http://localhost:3000/cours' `
  -Headers $headers `
  -ContentType 'application/json' `
  -Body (@{ intitule = 'TP05 — annulation'; places = 1; debut = $debut } | ConvertTo-Json)
$coursAnnulationId = $coursAnnulation.id

# Réutilise les deux appels POST d'inscription ci-dessus avec $coursAnnulationId.
Invoke-RestMethod -Method Delete `
  -Uri "http://localhost:3000/cours/$coursAnnulationId" `
  -Headers $headers

Invoke-RestMethod -Method Get `
  -Uri "http://localhost:3000/cours/$coursAnnulationId" `
  -Headers $headers
```

Vérifie que la réponse contient `statut: annule` et que les inscriptions sont encore consultables. Une nouvelle inscription à ce cours doit répondre **409**. Dans les logs du worker, cherche `Notification d'annulation` pour les identifiants des deux participants, puis `CoursAnnule traité`.

## 8. Observer RabbitMQ et PostgreSQL

Interface RabbitMQ : ouvre `http://localhost:15672`, puis connecte-toi avec les identifiants de développement `guest` / `guest`. Dans **Exchanges**, vérifie `sport.evenements`. Dans **Queues and Streams**, vérifie les deux files principales, les files retry et `sport.evenements.rejet`.

La commande suivante affiche les files et leurs compteurs :

```powershell
docker compose exec -T rabbitmq rabbitmqctl list_queues name messages_ready messages_unacknowledged
```

Pour consulter les marqueurs d’idempotence :

```powershell
docker compose exec -T postgres psql -U app -d sport -c "SELECT event_id, traite_le FROM evenements_traites ORDER BY traite_le DESC LIMIT 20;"
```

Pour inspecter les cours annulés et les cours actifs :

```powershell
docker compose exec -T postgres psql -U app -d sport -c "SELECT id, intitule, statut FROM cours ORDER BY debut DESC LIMIT 20;"
```

La file de rejet peut déjà contenir des messages issus d’essais précédents. Ne la purge pas globalement : vérifie les identifiants dans les logs et la console RabbitMQ.

## 9. Simuler et vérifier une panne

Dans PowerShell, depuis la racine du dépôt, force temporairement l’échec des traitements du worker :

```powershell
$env:WORKER_FAILURE_RATE = '1'
docker compose up -d --force-recreate worker
```

Déclenche ensuite un nouvel événement `CoursAnnule` ou `PlaceLiberee` depuis l’API, puis suis les logs :

```powershell
docker compose logs -f worker
```

Le worker doit afficher les tentatives `1` à `5`, puis le transfert vers le rejet. Pour cette simulation, l’événement ne doit pas laisser de marqueur dans `evenements_traites` pour son identifiant.

Rétablis le taux par défaut après le test :

```powershell
Remove-Item Env:WORKER_FAILURE_RATE
docker compose up -d --force-recreate worker
docker compose exec -T worker printenv WORKER_FAILURE_RATE
```

La dernière commande doit afficher `0.5`. Pour désactiver les pannes simulées le temps d’un test, définis la variable à `0` avant de recréer le worker.

## 10. Captures d’écran à joindre

Enregistre les captures dans `docs/captures/`. Les noms ci-dessous sont des suggestions.

| Nom suggéré | Contenu à montrer | Preuve apportée |
|---|---|---|
| `tp05-services-worker.png` | `docker compose ps` avec `sport-service`, RabbitMQ, PostgreSQL et `worker` démarrés | Le worker tourne avec la stack |
| `tp05-rabbitmq-topologie.png` | Console RabbitMQ : exchange, files principales, retry et rejet | Topologie et séparation des événements |
| `tp05-place-liberee-promotion.png` | Réponse de consultation de Bob après désinscription d’Alice, montrant `inscrit` | Traitement asynchrone de `PlaceLiberee` |
| `tp05-cours-annule-notifications.png` | Logs worker avec l’`eventId`, les notifications et `CoursAnnule traité` ; réponse API avec `statut: annule` | Annulation persistée et notifications |
| `tp05-worker-retry-dlq.png` | Logs avec tentatives 1 à 5 et transfert en rejet ; idéalement la file de rejet visible dans RabbitMQ | Retry exponentiel et DLQ |
| `tp05-tests.png` | Résultat des tests C++ et PHP | Vérifications automatisées |

Ne capture pas un jeton Bearer, un mot de passe, ni des données personnelles réelles. Masque les identifiants si nécessaire. Pour illustrer un retry réussi, prends une capture séparée où un message échoue puis réussit ; le test forcé à `1` démontre le chemin vers la file de rejet, pas le succès.

## 11. Limite de publication à connaître

Le service enregistre l’action métier puis publie directement dans RabbitMQ. Si RabbitMQ est indisponible après l’enregistrement, l’action peut rester enregistrée sans événement et la requête peut échouer. Une outbox corrigerait cette fenêtre en écrivant l’événement dans la transaction métier, puis en le publiant par un relais. Le dépôt décrit ce risque dans le [README principal](../../README.md).
