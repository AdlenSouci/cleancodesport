# TP-06 — guide d’utilisation du cache Redis et de la revalidation HTTP

Ce guide décrit le fonctionnement du cache de `GET /cours`, les commandes pour
le vérifier et les mesures de performance du TP-06. Les exemples sont prévus
pour Windows et PowerShell, sauf mention contraire.

Les résultats complets et leurs conditions sont consignés dans le
[README](../../README.md). La décision d’architecture est détaillée dans
l’[ADR 0003](../adr/0003-cache-aside-et-etag.md).

## 1. Fonctionnement

Lorsque `CACHE_ENABLED=true`, le repository décorateur met en cache dans Redis
les pages de cours et leur total. Le TTL est défini par `CACHE_TTL_SECONDS` et
vaut 10 secondes par défaut. La deuxième lecture d’une même page peut ainsi
réutiliser sa valeur, sans rappeler PostgreSQL.

Après chaque écriture réussie du `sport-service`, le décorateur avance la
génération des clés de cache. Les écritures directes du worker C++ contournent le
repository PHP : leurs modifications peuvent rester visibles dans une page déjà
cachée pendant au plus le TTL configuré.

`GET /cours` calcule ensuite un ETag sur les octets JSON qu’il renvoie. La
réponse inclut `Cache-Control: no-cache` pour demander une revalidation. Si le
client renvoie un ETag correspondant dans `If-None-Match`, l’API répond 304 sans
corps. Une valeur périmée produit un 200 avec la représentation actuelle et son
nouvel ETag.

Une panne Redis fait échouer la requête : le service ne traite pas une panne
comme un cache miss et ne renvoie pas silencieusement une ancienne valeur.
`CACHE_ENABLED=false` désactive uniquement ce décorateur ; Redis reste utilisé
par le limiteur de débit de l’API.

## 2. Démarrer et vérifier les services

Depuis la racine du dépôt :

```powershell
Set-Location 'C:\Users\jadeh\Documents\GitHub\cleancodesport'
docker compose up -d --build redis sport-service worker
docker compose ps
Invoke-RestMethod http://localhost:3000/sante
```

La pile utilise les adresses suivantes depuis Windows :

| Service | Rôle | Adresse |
|---|---|---|
| `sport-service` | API métier PHP | `http://localhost:3000` |
| `redis` | Cache et limiteur API | `localhost:6379` |
| `postgres` | Données métier | `localhost:5433` |
| `worker` | Traitement asynchrone C++ | pas de port HTTP |

Dans le réseau Compose, les conteneurs utilisent les noms de service, par
exemple `redis:6379` et `postgres:5432`.

## 3. Obtenir un jeton de test

Un compte membre suffit pour consulter la collection. Le compte créé ici est
aléatoire et n’ajoute ni ne modifie aucun cours :

```powershell
$email = "tp06-guide-$([guid]::NewGuid())@exemple.fr"
$password = "Tp06-" + [guid]::NewGuid().ToString("N")
$body = @{ email = $email; motDePasse = $password } | ConvertTo-Json -Compress

Invoke-RestMethod -Method Post -Uri http://localhost:3001/auth/inscription `
  -ContentType application/json -Body $body | Out-Null
$session = Invoke-RestMethod -Method Post -Uri http://localhost:3001/auth/connexion `
  -ContentType application/json -Body $body
$token = $session.accessToken
$headers = @{ Authorization = "Bearer $token" }
```

## 4. Observer une lecture et les clés Redis

Effectue deux lectures de la même page. Les deux doivent répondre 200 :

```powershell
$premiereLecture = Invoke-WebRequest -Uri http://localhost:3000/cours `
  -Headers $headers -UseBasicParsing
$secondeLecture = Invoke-WebRequest -Uri http://localhost:3000/cours `
  -Headers $headers -UseBasicParsing

$premiereLecture.StatusCode
$secondeLecture.StatusCode
$premiereLecture.Headers.ETag
$premiereLecture.Headers.'Cache-Control'
```

Quand le cache est actif, Redis doit contenir une clé de page et une clé de total.
Le TTL d’une page doit être positif et ne pas dépasser la configuration :

```powershell
$clesCache = @(docker compose exec -T redis redis-cli --scan `
  --pattern 'sport:cours:cache:v1:*')
$clesCache

$clePage = $clesCache | Where-Object { $_ -match ':page:' } | Select-Object -First 1
docker compose exec -T redis redis-cli TTL $clePage
```

Les clés de génération ne portent pas de TTL ; les valeurs de page et de total
ont un TTL court. Une lecture cache ne renouvelle pas le TTL. Pour vérifier la
durée par défaut, utilise `CACHE_TTL_SECONDS=10` ou consulte sa valeur dans le
conteneur :

```powershell
docker compose exec -T sport-service printenv CACHE_ENABLED
docker compose exec -T sport-service printenv CACHE_TTL_SECONDS
```

## 5. Vérifier la revalidation ETag

Récupère l’ETag de la réponse 200 puis renvoie-le avec `If-None-Match` :

```powershell
$lecture = Invoke-WebRequest -Uri http://localhost:3000/cours `
  -Headers $headers -UseBasicParsing
$etag = $lecture.Headers.ETag

curl.exe -i http://localhost:3000/cours `
  -H "Authorization: Bearer $token" `
  -H "If-None-Match: $etag"
```

Résultat attendu : **304**, le même `ETag`, `Cache-Control: no-cache`, les
en-têtes de quota et aucun corps. Si la collection a changé depuis la lecture
initiale, la réponse est 200 et contient un nouvel ETag.

Les tests HTTP couvrent également un ETag faible, une liste d’ETag, le corps
vide du 304 et l’ETag périmé. Pour ne pas fausser la mesure de référence, évite
d’ajouter un cours de test au jeu persistant de quatre cours.

## 6. Désactiver le cache temporairement

Cette commande recrée le service avec le cache désactivé, vérifie une lecture,
puis restaure la valeur par défaut (`true`) même si la vérification échoue :

```powershell
$ancienneValeurCache = [Environment]::GetEnvironmentVariable('CACHE_ENABLED', 'Process')
try {
  $env:CACHE_ENABLED = 'false'
  docker compose up -d --force-recreate sport-service
  Invoke-WebRequest -Uri http://localhost:3000/cours `
    -Headers $headers -UseBasicParsing | Select-Object StatusCode
}
finally {
  if ($null -eq $ancienneValeurCache) {
    Remove-Item Env:CACHE_ENABLED -ErrorAction SilentlyContinue
  } else {
    $env:CACHE_ENABLED = $ancienneValeurCache
  }
  docker compose up -d --force-recreate sport-service
}
```

`GET /cours` doit toujours répondre 200. Pour vérifier la valeur effectivement
utilisée après restauration :

```powershell
docker compose exec -T sport-service printenv CACHE_ENABLED
```

## 7. Reproduire les mesures comparatives

Les mesures enregistrées ont utilisé quatre cours, 20 connexions, 10 secondes,
`hey` v0.1.5 dans l’image `golang:1.24-alpine` et une limite API temporaire de
100 000 requêtes/minute. Le README contient les résultats détaillés. Les commandes
ci-dessous supposent que `$token` est encore défini.

```powershell
$env:RATE_LIMIT_API_MAX = '100000'
$env:TP06_TOKEN = $token
$env:CACHE_ENABLED = 'false'
docker compose up -d --force-recreate sport-service

$commandeHey = @'
go install github.com/rakyll/hey@v0.1.5
/go/bin/hey -z 10s -c 20 -H Authorization:\ Bearer\ $TP06_TOKEN http://host.docker.internal:3000/cours
'@
docker run --rm -e TP06_TOKEN golang:1.24-alpine sh -c $commandeHey
```

Active ensuite le cache, réchauffe la page avec une requête 200 et relance le
même scénario :

```powershell
$env:CACHE_ENABLED = 'true'
docker compose up -d --force-recreate sport-service
Invoke-WebRequest -Uri http://localhost:3000/cours `
  -Headers $headers -UseBasicParsing | Out-Null
docker run --rm -e TP06_TOKEN golang:1.24-alpine sh -c $commandeHey
```

Pour le scénario 304, récupère un nouvel ETag après le redémarrage :

```powershell
$lecture = Invoke-WebRequest -Uri http://localhost:3000/cours `
  -Headers $headers -UseBasicParsing
$env:TP06_ETAG = $lecture.Headers.ETag
$commandeEtag = @'
go install github.com/rakyll/hey@v0.1.5
/go/bin/hey -z 10s -c 20 -H Authorization:\ Bearer\ $TP06_TOKEN -H If-None-Match:\ $TP06_ETAG http://host.docker.internal:3000/cours
'@
docker run --rm -e TP06_TOKEN -e TP06_ETAG golang:1.24-alpine sh -c $commandeEtag
```

Les trois scénarios doivent produire respectivement des statuts 200, 200 et 304.
Autocannon lancé directement depuis Windows n’a pas fourni de corps exploitable
dans cet environnement ; les résultats de référence et comparatifs ont donc été
obtenus avec `hey`.

## 8. Vérifier le limiteur avec une rafale

Pour tester les 429, règle temporairement la limite à 20/minute et lance un
conteneur client neuf sur le réseau Compose afin d’utiliser une nouvelle IP :

```powershell
$env:RATE_LIMIT_API_MAX = '20'
$env:TP06_TOKEN = $token
docker compose up -d --force-recreate sport-service
$commandeRafale = @'
go install github.com/rakyll/hey@v0.1.5
/go/bin/hey -n 100 -c 20 -H Authorization:\ Bearer\ $TP06_TOKEN http://sport-service:3000/cours
'@
docker run --rm --network cleancodesport_default -e TP06_TOKEN `
  golang:1.24-alpine sh -c $commandeRafale
```

Sur la mesure enregistrée, 20 requêtes ont répondu 200 et 80 ont répondu 429.
Pour répéter la rafale depuis une IP réutilisée, attends l’expiration de la
fenêtre du limiteur (60 secondes).

Après les mesures, enlève les variables temporaires et recrée le service afin de
revenir aux valeurs Compose par défaut :

```powershell
Remove-Item Env:TP06_TOKEN,Env:TP06_ETAG,Env:RATE_LIMIT_API_MAX,Env:CACHE_ENABLED `
  -ErrorAction SilentlyContinue
docker compose up -d --force-recreate sport-service
docker compose exec -T sport-service printenv CACHE_ENABLED
docker compose exec -T sport-service printenv CACHE_TTL_SECONDS
docker compose exec -T sport-service printenv RATE_LIMIT_API_MAX
```

Valeurs attendues : `true`, `10` et `1000`.

## 9. Exécuter les tests

Depuis la racine du dépôt, si Composer n’est pas installé sur Windows :

```powershell
docker run --rm -v "${PWD}\sport-service:/app" -w /app composer:2 `
  sh -c "composer install --ignore-platform-req=ext-sockets --no-interaction --no-progress && composer test"
```

Pour l’auth-service et ses contrats :

```powershell
Set-Location 'C:\Users\jadeh\Documents\GitHub\cleancodesport\auth-service'
npm.cmd test
npm.cmd run typecheck
npm.cmd run test:architecture
npm.cmd run lint:contrat
& '.\node_modules\.bin\redocly.cmd' lint --config '..\redocly.yaml' '..\sport-service\openapi.yaml'
```

Le build du worker exécute sa suite CTest :

```powershell
Set-Location 'C:\Users\jadeh\Documents\GitHub\cleancodesport'
docker compose build --no-cache --progress plain worker
```

Pour cette étape, la suite auth a passé 46 tests ; sport a passé 87 tests et
275 assertions (4 tests ignorés) ; CTest a passé les 5 tests du worker. Les deux
contrats OpenAPI sont valides ; le lint sport conserve l’avertissement
préexistant sur l’absence de réponse 4xx pour `/sante`.

## 10. Résultats et limites

Sur le poste et le jeu de quatre cours utilisés, le cache a augmenté le débit
mesuré de 20,45 à 25,47 req/s. La revalidation a bien produit des 304 sans corps,
mais elle n’évite pas au serveur de calculer la représentation et l’ETag. La
bande passante économisée n’a pas été mesurée ; ces résultats ne doivent pas être
généralisés à une charge ou à un jeu de données plus importants.

Le détail des latences, les options comparées et les conséquences de la décision
se trouvent dans le [README](../../README.md) et l’[ADR 0003](../adr/0003-cache-aside-et-etag.md).
