# LMDB Weather

Service autonome de prévisions horaires pour Dolibarr. Licence GPL-3.0-or-later.
Identifiant 450950 dans la [plage de Pierre Ardoin](https://wiki.dolibarr.org/index.php/List_of_modules_id).
Cible Dolibarr 20 à 25, PHP 8.0 minimum selon le core utilisé, MySQL ou MariaDB.

## Mise en service

1. Installer le dossier lmdbweather dans la racine des modules externes et activer LMDB Weather pour chaque entité.
2. Autoriser explicitement Open-Meteo et/ou MET Norway dans Réglages pour envoyer les coordonnées arrondies à quatre décimales. Aucune adresse ni clé client n’est envoyée. Les traces réseau du core peuvent contenir les coordonnées. Laisser la vérification TLS active et installer PHP cURL.
3. Attribuer le droit de lecture des prévisions aux utilisateurs internes concernés. Le bouton Test interroge Paris sur les six prochaines heures, cache compris. Les contrôles d’accès au site restent à la charge de l’appelant.
4. Activer le travail planifié météo dans Dolibarr pour rafraîchir deux fois par jour les points demandés pour des créneaux futurs. Il est initialement arrêté. Le traitement ne dépend pas des droits du compte de traçabilité. Les données sont propres à chaque entité, sans partage. La désactivation conserve la configuration, le travail et le cache.

## API PHP v1

```php
if (isModEnabled('lmdbweather') && $user->hasRight('lmdbweather', 'forecast', 'read')
    && dol_include_once('/lmdbweather/class/lmdbweather.class.php') && class_exists('LmdbWeather')) {
    $result = (new LmdbWeather($db))->getForecast($user, 48.8584, 2.2945, $start, $end, 'hourly');
}
```

Utiliser le compte authentifié et des coordonnées GPS validées. Sans coordonnées, conserver le statut inconnu. Les bornes Unix sont inclusives au départ et exclusives à la fin. Chaque heure UTC intersectée est demandée une fois, même au changement d’heure. Début au plus tôt la veille, fin future à 30 jours maximum. La couverture réelle est plus courte. Le service exclut les agrégats sur six heures et ne les interpole pas.

Le tableau contient version, source, status, reason, publishedAt, fetchedAt et hours. Les dates sont des secondes Unix. Chaque entrée de hours contient time, temperatureC, precipitationMm, probabilityPercent, windKmh, gustKmh, thunder (booléen) et humidityPercent. Toute mesure absente reste null. La présence d’un symbole d’orage ou d’une probabilité d’orage positive vaut true. Seule une probabilité explicitement nulle sans symbole d’orage vaut false.

- ok indique la présence des mesures demandées.
- partial signale des heures ou mesures manquantes.
- unknown signifie qu’aucune prévision n’est disponible. reason distingue notamment forbidden, disabled, invalid, cache, pending, quota, provider, empty, stale et coverage.

Aucun état ne décide de la sécurité d’un travail. Le module appelant applique ses règles par prestation et gère ses éventuelles alertes. Aucun report automatique.

## Source et exploitation

Données [MET Norway Locationforecast](https://api.met.no/weatherapi/locationforecast/2.0/documentation), sous [CC BY 4.0](https://creativecommons.org/licenses/by/4.0/). Afficher cette attribution et signaler la normalisation des mesures, dont la conversion de m/s en km/h. Respecter les [conditions du service](https://api.met.no/doc/TermsOfService). Les deux sources sont désactivées par défaut. Activer les deux pour privilégier [Open-Meteo avec AROME et ARPEGE de Météo-France](https://open-meteo.com/en/docs/meteofrance-api). L’offre gratuite est réservée à l’usage non commercial, sous [conditions et quotas](https://open-meteo.com/en/terms). Créditer Open-Meteo et Météo-France avec un lien, sous CC BY 4.0. Les cumuls et rafales de fin d’heure sont rattachés au début du créneau UTC. Le champ facultatif weatherCode contient le code météo OMM du créneau. Les codes 95, 96 et 99 signalent un orage. Une absence de code orageux ne prouve pas une probabilité nulle. La probabilité de pluie reste inconnue. La date de publication Open-Meteo est inconnue, fetchedAt indique la collecte.

En cas de panne, quota, réponse invalide ou absence de créneau exploitable, MET Norway prend le relais si autorisé. source identifie le fournisseur utilisé et fallbackReason indique le motif du secours. Une réponse partielle exploitable est conservée sans mélange de mesures. Les deux caches expirent indépendamment. Le premier accès remplace les anciennes données du cache sans migration de structure. À la réactivation, seule la condition standard historique du travail planifié est actualisée pour accepter Open-Meteo seul. Les horaires et les conditions personnalisées sont conservés.

La table lmdbweather_cache réserve chaque point avant le chargement. Elle conserve les échecs et les réponses pendant 3 à 6 heures selon le réglage appliqué lors du chargement. Les publications de plus de 12 heures sont refusées. Le travail planifié traite au maximum 25 points par passage et purge les demandes terminées depuis plus de 24 heures. Sans ce travail, le cache reste en base et le renouvellement se fait à la demande.

## Contrôles

Exécuter `php test/forecast.php` avec PDO SQLite et cURL. Le test hors réseau simule le contexte Dolibarr et adapte la syntaxe SQL à SQLite. Il couvre droits, entités, changement d’heure, unités, absence de données, déduplication, rafraîchissement et pannes. Vérifier séparément l’installation MySQL/MariaDB, les droits et la planification sur l’instance cible.

Pour les travaux planifiés natifs uniquement, getScheduledForecast utilise le cache et les fournisseurs de l’entité du planificateur. Les pages et API doivent toujours appeler getForecast avec les droits de l’utilisateur.
