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

## TP-06 — mesures comparatives cache et ETag

Pour démarrer la pile, vérifier le cache et rejouer les scénarios, consulter le
[guide d’utilisation TP-06](docs/tp-06/guide-cache.md) ; les options et la décision
technique sont décrites dans l’[ADR 0003](docs/adr/0003-cache-aside-et-etag.md).

Mesure réalisée le 25 décembre 2026 sur Windows 11 Professionnel avec Docker
Desktop, avec quatre cours en base. `hey` v0.1.5 a tourné dans un conteneur
`golang:1.24-alpine` et a interrogé le port publié de l'API. Le endpoint
`GET /cours` était authentifié ; le cache et le limiteur TP-06 n'étaient pas encore
implémentés. Paramètres : 20 workers concurrents pendant 10 secondes.

| Scénario | Débit moyen (req/s) | p50 (ms) | p99 (ms) | Réponses 200 | 304 | 429 |
|---|---:|---:|---:|---:|---:|---:|
| Référence, avant cache | 22,84 | 797,1 | 1 311,9 | 245/245 (100 %) | 0 % | 0 % |

Les mesures comparatives ont été réalisées le même jour, avec les mêmes quatre
cours, 20 connexions et `hey` v0.1.5 lancé dans `golang:1.24-alpine`. La limite
API a été portée temporairement à 100 000 requêtes/minute pour ne pas fausser
les scénarios de lecture. Le TTL du cache était de 10 secondes.

| Scénario | Débit moyen (req/s) | p50 (ms) | p99 (ms) | Réponses 200 | 304 | 429 |
|---|---:|---:|---:|---:|---:|---:|
| Sans cache | 20,45 | 982,0 | 1 198,9 | 228/228 (100 %) | 0 % | 0 % |
| Cache Redis | 25,47 | 753,8 | 1 077,2 | 270/270 (100 %) | 0 % | 0 % |
| Cache Redis + revalidation ETag | 22,92 | 860,2 | 1 068,1 | 0 % | 249/249 (100 %) | 0 % |
| Rafale, limite 20/minute, 100 requêtes | 45,86 | 392,9 | 599,8 | 20/100 (20 %) | 0 % | 80/100 (80 %) |

La rafale utilisait un conteneur client neuf sur le réseau Compose pour avoir une
IP sans quota déjà consommé. Les trois premières mesures montrent que le cache
améliore ici le débit et les latences p50/p99 par rapport au scénario sans cache.
La revalidation a bien renvoyé 304 sans corps, mais le test ne mesure pas la
bande passante économisée ; le serveur doit encore calculer la représentation
pour vérifier l'ETag. Ces résultats restent indicatifs pour un petit jeu de
quatre cours et une seule machine.

Pour reproduire, obtenir d'abord un jeton Bearer valide. Un compte membre suffit :

```powershell
$email = "tp06-$([guid]::NewGuid())@exemple.fr"
$password = "Tp06-" + [guid]::NewGuid().ToString("N")
$body = @{ email = $email; motDePasse = $password } | ConvertTo-Json -Compress
Invoke-RestMethod -Method Post -Uri http://localhost:3001/auth/inscription `
  -ContentType application/json -Body $body | Out-Null
$session = Invoke-RestMethod -Method Post -Uri http://localhost:3001/auth/connexion `
  -ContentType application/json -Body $body
$token = $session.accessToken
```

La mesure utilise `hey` dans Linux Docker, car le client Autocannon testé directement
sur Windows n'a pas reçu de réponse du serveur PHP intégré. Le conteneur atteint
l'hôte par `host.docker.internal` :

```powershell
$env:TP06_TOKEN = $token
$script = @'
go install github.com/rakyll/hey@v0.1.5
/go/bin/hey -z 10s -c 20 -H Authorization:\ Bearer\ $TP06_TOKEN http://host.docker.internal:3000/cours
'@
docker run --rm -e TP06_TOKEN golang:1.24-alpine sh -c $script
Remove-Item Env:TP06_TOKEN
```

Les mesures comparatives reprennent ce jeton et cette commande `hey`. Lancer
successivement les scénarios sans cache, avec cache, puis avec ETag :

```powershell
Set-Location 'C:\Users\jadeh\Documents\GitHub\cleancodesport'
$env:RATE_LIMIT_API_MAX = '100000'
$env:TP06_TOKEN = $token

$env:CACHE_ENABLED = 'false'
docker compose up -d --force-recreate sport-service
$script = @'
go install github.com/rakyll/hey@v0.1.5
/go/bin/hey -z 10s -c 20 -H Authorization:\ Bearer\ $TP06_TOKEN http://host.docker.internal:3000/cours
'@
docker run --rm -e TP06_TOKEN golang:1.24-alpine sh -c $script

$env:CACHE_ENABLED = 'true'
docker compose up -d --force-recreate sport-service
Invoke-WebRequest http://localhost:3000/cours `
  -Headers @{ Authorization = "Bearer $token" } -UseBasicParsing | Out-Null
docker run --rm -e TP06_TOKEN golang:1.24-alpine sh -c $script

$lecture = Invoke-WebRequest http://localhost:3000/cours `
  -Headers @{ Authorization = "Bearer $token" } -UseBasicParsing
$env:TP06_ETAG = $lecture.Headers.ETag
$scriptEtag = @'
go install github.com/rakyll/hey@v0.1.5
/go/bin/hey -z 10s -c 20 -H Authorization:\ Bearer\ $TP06_TOKEN -H If-None-Match:\ $TP06_ETAG http://host.docker.internal:3000/cours
'@
docker run --rm -e TP06_TOKEN -e TP06_ETAG golang:1.24-alpine sh -c $scriptEtag

Remove-Item Env:TP06_TOKEN,Env:TP06_ETAG,Env:RATE_LIMIT_API_MAX,Env:CACHE_ENABLED `
  -ErrorAction SilentlyContinue
docker compose up -d --force-recreate sport-service
```

La rafale de quotas utilise un nouveau conteneur client afin d'avoir une IP
distincte pour le limiteur :

```powershell
$env:RATE_LIMIT_API_MAX = '20'
$env:TP06_TOKEN = $token
docker compose up -d --force-recreate sport-service
$scriptBurst = @'
go install github.com/rakyll/hey@v0.1.5
/go/bin/hey -n 100 -c 20 -H Authorization:\ Bearer\ $TP06_TOKEN http://sport-service:3000/cours
'@
docker run --rm --network cleancodesport_default -e TP06_TOKEN `
  golang:1.24-alpine sh -c $scriptBurst
Remove-Item Env:TP06_TOKEN,Env:RATE_LIMIT_API_MAX -ErrorAction SilentlyContinue
docker compose up -d --force-recreate sport-service
```

## TP-06 — cache-aside Redis

`GET /cours` met en cache les pages et le total dans Redis. Les écritures du
`sport-service` invalident ces entrées après le succès de l'enregistrement en
base. `CACHE_ENABLED=false` contourne le décorateur ; `CACHE_TTL_SECONDS` règle
la durée de vie (10 secondes par défaut). Une erreur Redis fait échouer la
requête plutôt que de renvoyer silencieusement une valeur périmée.

Le worker C++ met à jour PostgreSQL directement et ne passe pas par le décorateur
PHP. Une promotion effectuée par le worker peut donc ne pas apparaître tout de
suite dans une page déjà mise en cache ; cette incohérence est bornée par
`CACHE_TTL_SECONDS` (10 secondes par défaut).
