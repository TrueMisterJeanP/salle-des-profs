# Notes de sécurité V1

Cette revue a corrigé les failles simples directement dans le code. Les points suivants restent des recommandations de durcissement qui dépassent une correction ciblée.

## Déploiement

- Conserver `APP_ENV` à `production` afin de désactiver l’affichage des erreurs PHP.
- Définir `APP_BASE_URL` avec l’URL HTTPS publique exacte du site.
- Placer `database/` et `uploads/` hors du document root web quand c’est possible.
- Les règles Apache fournies refusent l’accès direct à `database/` et `uploads/`. Reproduire ces règles sous Nginx ou tout autre serveur. Les fichiers doivent être servis via `public/file.php`, qui vérifie les droits d’accès.
- Servir l’application en HTTPS afin de protéger les sessions et les jetons Mastodon.

## Sessions

- Les sessions utilisent des cookies `HttpOnly`, `SameSite=Lax` et `Secure` sous HTTPS.
- Déclarer les proxys inverses de confiance dans `TRUSTED_PROXY_IPS` afin de fiabiliser la limitation des tentatives de connexion.
- Chaque session est liée au mot de passe en vigueur à la connexion : le changer, par le profil, l’administration ou la récupération, ferme les autres sessions du compte.
- Envisager une durée d’inactivité maximale côté serveur pour les sessions.

## Jetons Mastodon

- Les jetons Mastodon sont stockés en clair dans SQLite dans la V1. Pour une version plus sensible, chiffrer ces valeurs avec une clé hors base de données.
- Limiter les jetons Mastodon au scope minimal, actuellement `write:statuses`.

## Uploads

- Les extensions enregistrées sont forcées d’après le MIME détecté, mais la détection MIME reste une défense imparfaite.
- Pour un usage public ou multi-tenant, ajouter une analyse antivirus et éventuellement une génération de vignettes côté serveur pour les images.
- Conserver les règles serveur refusant l’accès direct aux fichiers uploadés si le serveur expose le dossier `uploads/`.

## Autorisations

- Les contrôles d’accès sont faits dans les pages/endpoints concernés. Pour une V2, centraliser les règles d’autorisation des messages, groupes, articles et fichiers dans des helpers dédiés réduirait le risque de divergence.
- Les administrateurs peuvent accéder aux fichiers et modérer les contenus. Cette règle doit être documentée dans la politique d’exploitation.
- `api/fetch_messages.php` marque actuellement certains messages privés comme lus pendant une requête GET. Pour durcir strictement les sémantiques HTTP, déplacer cette mutation vers un endpoint POST protégé CSRF.

## Navigateur

- Ajouter une politique CSP adaptée après inventaire des scripts/styles réellement nécessaires.
- Les en-têtes `Referrer-Policy`, `X-Frame-Options` et `X-Content-Type-Options` sont appliqués par PHP et Apache.
- Ajouter ultérieurement une politique CSP adaptée après suppression ou mise sous nonce des scripts et styles intégrés aux pages.

## Journalisation

- Les erreurs détaillées ne devraient pas être affichées aux utilisateurs en production. Les enregistrer côté serveur dans des logs non publics.
- Ajouter une journalisation des actions sensibles : suppression utilisateur, changement de rôle, suppression de message, changement de visibilité, exécution de migration.

## URL inexistantes et scans automatisés

- Apache envoie les URL inexistantes vers `public/404.php`. Les paramètres `rest_route` adressés à `public/public.php` sont également traités comme des 404, car l'application n'expose pas l'API REST de WordPress.
- Pour un visiteur non connecté, trois URL inexistantes demandées par la même IP dans une fenêtre glissante de dix minutes déclenchent une réponse HTTP `429` avec l'en-tête `Retry-After`. Les pages valides consultées entre-temps ne remettent pas le compteur à zéro, afin qu'un scanner ne puisse pas contourner la règle en alternant sondes et pages réelles.
- Les ressources statiques absentes (`favicon.ico`, icônes, images, CSS, JS, polices) ne sont pas comptées : les navigateurs les demandent d'eux-mêmes et un visiteur légitime ne doit pas être banni pour cela.
- Pendant les dix minutes de bannissement, toutes les requêtes de l'IP (pages, API, URL inexistantes) renvoient la page `429`, à l'exception de `login.php`, `messenger_login.php` et `forgot_password.php`, déjà protégés par leur propre limiteur de tentatives : un utilisateur légitime peut ainsi se connecter, et sa session lève le blocage. Une nouvelle 404 pendant le bannissement ne prolonge pas sa durée.
- Un utilisateur connecté n'est jamais soumis à ce blocage, y compris lorsqu'il demande une URL inexistante.
- Les adresses IP sont hachées dans les tables `missing_route_attempts` et `blocked_clients`. Les traces de 404 sont nettoyées après 24 heures et les blocages expirés sont supprimés.
- Derrière un proxy inverse, renseigner impérativement `TRUSTED_PROXY_IPS`. Sinon, plusieurs visiteurs pourraient être vus comme la même adresse du proxy.
- Cette défense applicative protège les pages PHP. Pour absorber un déni de service volumétrique ou bloquer aussi les fichiers statiques, ajouter un pare-feu/WAF ou une règle équivalente chez l'hébergeur.

## Mot de passe oublié

- Désactivé par défaut ; il s'active dans `Admin > Configuration > Mot de passe oublié` avec une question de contrôle et sa réponse. Il reste indisponible tant que l'URL publique du site (`APP_BASE_URL` ou URL canonique des réglages) n'est pas connue.
- Les comptes administrateurs, désactivés ou non activés sont exclus. La page affiche le même message que l'adresse corresponde ou non à un compte, pour ne pas révéler qui est inscrit.
- Le lien envoyé contient un jeton aléatoire de 256 bits, stocké haché, valable 10 minutes et à usage unique. Le lien est construit depuis l'URL publique configurée, jamais depuis l'en-tête `Host`, qui pourrait sinon pointer vers un domaine pirate. À l'ouverture, le jeton passe en session et disparaît de l'adresse.
- Anti-robot : question de contrôle (casse, accents et espaces ignorés), champ piège invisible et délai minimal de 3 secondes. La question n'est pas un secret : elle est commune à tous les membres.
- Même limiteur que la connexion (5 tentatives en 15 minutes par adresse ou par IP) : au-delà, la page répond `429` avec `Retry-After`. `login.php` et `messenger_login.php` répondent désormais eux aussi `429` lorsque leur limiteur est atteint.
- Les administrateurs reçoivent une notification à chaque demande aboutie, et une notification plus un email à chaque mot de passe réinitialisé. Le membre reçoit un email de confirmation après le changement.

