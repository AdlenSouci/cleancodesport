# ADR 0003 - Cache-aside Redis et revalidation ETag

- Statut : accepté
- Date : 2026-12-25

## Contexte

La lecture paginée `GET /cours` charge les cours et leurs inscriptions depuis
PostgreSQL. Il faut réduire le coût des lectures répétées sans retourner une
collection durablement périmée. Le service utilise déjà Redis pour son limiteur
de débit ; le worker C++ écrit directement dans PostgreSQL et ne passe pas par
le repository PHP.

La comparaison a été réalisée avec quatre cours, 20 connexions, `hey` v0.1.5
dans `golang:1.24-alpine` et une limite API temporaire de 100 000 requêtes/minute.
Chaque scénario de lecture a duré 10 secondes.

| Scénario | Débit (req/s) | p50 (ms) | p99 (ms) | Statuts |
|---|---:|---:|---:|---|
| Sans cache | 20,45 | 982,0 | 1 198,9 | 228 × 200 |
| Cache Redis | 25,47 | 753,8 | 1 077,2 | 270 × 200 |
| Cache Redis + ETag | 22,92 | 860,2 | 1 068,1 | 249 × 304 |

Une rafale distincte de 100 requêtes, avec une limite de 20/minute, a produit
20 réponses 200 et 80 réponses 429.

## Options envisagées

1. **Ne pas mettre en cache.** Avantage : données lues directement depuis la
   base. Inconvénient : chaque requête répète le chargement des cours et des
   inscriptions ; le débit observé est le plus faible des deux scénarios 200.
2. **Utiliser uniquement ETag et `If-None-Match`.** Avantage : une réponse 304
   n'envoie pas le corps JSON. Inconvénient : le serveur doit toujours charger
   et sérialiser la représentation pour calculer l'ETag ; le débit observé reste
   inférieur au cache Redis.
3. **Combiner cache-aside Redis et ETag.** Avantage : les lectures répétées
   évitent les requêtes PostgreSQL et les clients peuvent revalider une
   représentation connue. Inconvénient : Redis devient nécessaire pour la
   lecture cache et il faut borner la cohérence des écritures externes.

## Décision

Retenir le cache-aside Redis pour les pages de cours et leur total, avec un TTL
configurable de 10 secondes par défaut, et conserver la revalidation ETag.
Chaque écriture réussie du repository fait avancer la génération des clés de
cache après l'enregistrement en base. Une erreur Redis remonte au lieu de
retourner une valeur périmée ou de masquer le défaut par un succès.

## Conséquences

- Dans cette mesure, le cache a augmenté le débit de 20,45 à 25,47 req/s et
  réduit p50 de 982,0 à 753,8 ms ; les résultats restent modestes et propres à
  quatre cours sur une seule machine.
- Le scénario ETag a renvoyé 100 % de 304, mais sa latence reste proche de celle
  d'une lecture complète : l'ETag économise le corps transféré, pas le calcul
  serveur de la représentation. La bande passante n'a pas été mesurée.
- Le worker modifie directement PostgreSQL ; ses changements peuvent donc
  rester invisibles dans une page déjà cachée pendant au plus le TTL configuré
  (10 secondes par défaut).
- En cas d'indisponibilité de Redis, la lecture échoue explicitement. Une
  disponibilité sans Redis nécessiterait une autre stratégie de cache ou un
  mécanisme de cohérence différent.
- Le limiteur API est revenu à sa valeur normale de 1000 requêtes/minute après
  les mesures ; `CACHE_ENABLED` est revenu à `true`.
