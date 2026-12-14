# ADR 0002 - Stockage et transport du refresh token

- Statut : accepté
- Date : 2026-12-14

## Contexte

L'auth-service délivre un jeton d'accès JWT RS256 de 15 minutes, vérifié par le
sport-service sans rappeler l'auth-service. Pour éviter une reconnexion toutes les
15 minutes, il délivre aussi un refresh token. Ce jeton est plus sensible que le
jeton d'accès : il vit plus longtemps et permet d'en obtenir de nouveaux. Il faut
décider où le client le garde, comment il circule, comment le serveur le stocke
et combien de temps il vit.

Contraintes : la base ne doit contenir aucun refresh token en clair ; un refresh
token ne sert qu'une fois ; un refresh token volé puis rejoué doit être détecté ;
la déconnexion doit invalider la session. Les clients actuels sont Bruno, les
tests et Swagger : il n'y a pas encore de front web.

## Options envisagées

### Côté client : où garder le refresh token et comment le transporter

1. Dans le corps JSON des réponses et des requêtes, gardé par le client
   (en mémoire, ou dans le stockage sécurisé d'une application mobile).
   Avantages : simple, explicite dans le contrat OpenAPI, utilisable tel quel
   par Bruno, les tests et une application mobile ; aucun risque CSRF puisque
   le navigateur ne l'envoie jamais tout seul.
   Inconvénients : dans un navigateur, si le client le range dans le
   localStorage, un script injecté (XSS) peut le lire.

2. Dans un cookie `HttpOnly; Secure; SameSite=Strict`, limité au chemin
   `/auth/rafraichissement`.
   Avantages : illisible par JavaScript, donc protégé contre le vol par XSS ;
   envoyé automatiquement par le navigateur.
   Inconvénients : nécessite une protection CSRF (SameSite=Strict la couvre en
   grande partie) ; moins pratique hors navigateur ; impose que le front et
   l'API partagent un domaine.

### Côté serveur : forme du refresh token et stockage

3. Refresh token opaque (256 bits aléatoires), stocké en base sous forme
   d'empreinte SHA-256, avec rotation et famille.
   Avantages : révocable à tout moment (déconnexion, réutilisation détectée) ;
   une fuite de la base ne donne aucun token utilisable ; SHA-256 suffit car la
   valeur est aléatoire et longue, contrairement à un mot de passe (Argon2
   serait inutilement coûteux).
   Inconvénients : une lecture en base à chaque rafraîchissement.

4. Refresh token sous forme de JWT signé, sans stockage.
   Avantages : aucune base à interroger.
   Inconvénients : impossible à révoquer avant son expiration ; ni usage unique
   ni détection de réutilisation sans revenir à un stockage. Incompatible avec
   les exigences du TP.

## Décision

Le refresh token est un jeton opaque de 256 bits, transporté dans le corps JSON
(option 1), stocké en base uniquement sous forme d'empreinte SHA-256 (option 3),
valable 7 jours.

- Chaque rafraîchissement le marque utilisé et en délivre un nouveau dans la même
  famille (rotation). Le marquage est une seule requête SQL
  `UPDATE … WHERE utilise_le IS NULL` : si deux requêtes arrivent en même temps,
  une seule réussit.
- Un refresh token déjà utilisé qui revient révoque toute sa famille : on ne sait
  pas qui, du client ou de l'attaquant, est légitime, donc on coupe la session.
- La déconnexion révoque la famille du refresh token présenté.

## Conséquences

- La base ne contient jamais de refresh token en clair, et une session volée est
  coupée dès que le voleur ou le client légitime rejoue un ancien token.
- Le contrat reste simple, et le scénario se rejoue dans Bruno
  (`bruno/scenario-tp04`).
- Un client qui envoie deux fois la même requête de rafraîchissement (double
  clic, nouvel essai réseau) voit sa famille révoquée et doit se reconnecter :
  c'est le prix de la détection de réutilisation.
- La table `refresh_tokens` grossit à chaque rafraîchissement : il faudra purger
  les tokens expirés.
- Si un front web arrive, l'option 2 (cookie HttpOnly) deviendra préférable pour
  le navigateur ; ce changement fera l'objet d'un nouvel ADR.
