# Inklura Sync 0.8.12

Shopify has an independent connection in **WooCommerce → Shopify Sync**, also linked from the main Sync navigation. See [Shopify setup and scope](docs/SHOPIFY.md) before enabling a store. This direct release is distributed through the licensed Inklura update feed. Install the PrestaShop 0.8.12 companion for a WooCommerce/PrestaShop pair; Marketplace distribution remains separate.

# Inklura Sync pour WooCommerce

Synchronisation directe **WooCommerce ↔ PrestaShop** : catalogue, stocks, commandes et contacts clients, avec webhooks signés et file d’attente persistante.

**Version WooCommerce : 0.8.12.** Ce dépôt contient le plugin WooCommerce ; la connexion PrestaShop utilise le [module partenaire](https://github.com/webdesign29/prestashop-woocommerce-bridge). Le connecteur Shopify fonctionne dans WooCommerce et ne remplace pas ce module.

[Télécharger les archives](https://plugins.inklura.fr/compte) (licence requise) · [Guide d’installation](https://plugins.inklura.fr/docs/licence) · [Exploitation et planificateur](OPERATIONS.md) · [Tests et cas particuliers](ACCEPTANCE.md)

## Administration

Les pages **Vue d’ensemble**, **Comparer & synchroniser**, **Activité**, **Rapports**, **Réglages** et **Licence & mises à jour** utilisent les composants natifs de la plateforme. L’en-tête distingue la boutique consultée et sa partenaire.

La comparaison affiche les originaux et leurs copies, les écarts de produits, commandes et contacts, puis permet une synchronisation individuelle, par famille ou complète dans le sens choisi. Les protections natives des formulaires, les contrôles de conflits et les modes automatiques sont conservés.

### Connexion Shopify

Le lien **Shopify** ouvre une configuration et une file indépendantes. Les produits simples et variables, leurs prix et stocks à un emplacement, les coordonnées clients et l’adresse par défaut peuvent être synchronisés dans les deux sens. Les créations WooCommerce → Shopify sont explicites ou activées séparément ; les produits exportés commencent en brouillon. Les étiquettes, images et collections ont leurs propres options. La copie des photos natives à la première création Shopify s’active séparément (jusqu’à 20 images publiques) ; les galeries déjà liées sont conservées. Les commandes Shopify restent des copies de consultation WooCommerce, sans nouveau paiement, remboursement ou mouvement de stock et sans inscription comme vente WooCommerce dans le registre financier KerAwen.

Les codes promotionnels ordinaires sans quota et la page de consultation des avantages KerAwen demandent des permissions Shopify supplémentaires et une activation séparée. Leur activation et validation réelles restent en attente sur la démo. Les cartes cadeaux, avoirs et points KerAwen ne sont pas utilisables au checkout Shopify. Les commandes et paiements Shopify réels restent à tester ; la boutique d’essai demande un abonnement avant d’accepter des commandes. [Configuration, permissions et limites](docs/SHOPIFY.md).

## Ce qui est synchronisé

| Domaine | Comportement actuel |
| --- | --- |
| Catalogue | Produits simples et variables, descriptions, catégories, attributs, caractéristiques, marques/fabricant, étiquettes, prix et déclinaisons. Une marque WooCommerce maximum correspond au fabricant PrestaShop. |
| Identifiants et présentation | EAN/UPC/ISBN/MPN, identifiants complémentaires, dimensions converties via les centimètres, images de produits et déclinaisons, titres/descriptions SEO selon les correspondances prises en charge. |
| Stocks | Quantité initiale conservée, puis propagation des mouvements par écarts, avec verrous et déduplication. Un stock inconnu ne devient pas automatiquement zéro. |
| Commandes | Enregistrements natifs miroirs, totaux et lignes historiques, liens aux produits réparés ultérieurement si nécessaire, identités de lignes stables et correspondances de statuts. Les opérations financières restent sur la boutique d’origine. |
| Clients | Répertoire privé de contacts inscrits et invités, coordonnées et adresses source. Comptes natifs facultatifs, désactivés par défaut, avec mot de passe indépendant et sans fusion automatique par e-mail. |
| Métadonnées Woo / ACF | Liste explicite de champs autorisés et portées produit, déclinaison, commande ou client selon le type. Métadonnées de commandes HPOS prises en charge ; définitions ACF locales requises. [Contrat détaillé](CUSTOM-FIELDS.md). |
| Champs côté PrestaShop | Conservation privée et éditeur des valeurs déjà reçues pour produits, déclinaisons et commandes, avec protection contre les modifications concurrentes. Cela ne crée pas de champs KerAwen. |
| Fournisseurs | Fournisseur principal, références, coût d’achat HT et relations fournisseurs supplémentaires par produit/déclinaison. [Détails](SUPPLIERS.md). |
| Remboursements / avoirs | Copie du registre de la source pour consultation. Aucun second remboursement monétaire, document fiscal ou mouvement de remise en stock n’est déclenché. |
| Suppressions et images | Suppression définitive d’un produit source déjà lié : archivage du miroir, sans supprimer ses médias ni modifier son stock. Retrait des images importées facultatif et réversible depuis le panneau. [Galeries et restauration](GALLERY.md). |

### Identités et conflits

Chaque fiche conserve une identité d’origine, par exemple `woo:product:1001`. Les UGS vides et les adresses e-mail ne servent jamais à fusionner automatiquement des fiches. Le rapprochement initial conserve les produits propres à chaque boutique.

Pour le catalogue, choisissez une pause pour examen ou une priorité WooCommerce/PrestaShop, identique des deux côtés. Les conflits réels de commandes restent à examiner. L’action **Relancer les mises à jour de commandes équivalentes** ne reprend que les ajouts techniques équivalents — champs nouveaux vides ou identifiants de lignes — après vérification des valeurs natives du miroir.

Les contacts se modifient sur leur boutique d’origine. Les mots de passe, rôles et consentements marketing existants ne sont pas transférés. La suppression d’un profil source efface ses coordonnées du répertoire miroir, sans effacer les adresses historiques des commandes ni supprimer son compte natif.

## Installation et mise en service

Installez l’archive WooCommerce de la version choisie depuis **Extensions → Ajouter une extension → Téléverser**. Ouvrez **WooCommerce → Inklura Sync** (`admin.php?page=wd29-bridge`). Pour Shopify, ouvrez ensuite **Shopify** ; son webhook et son secret sont indépendants de l’appairage PrestaShop.

1. Installez les deux archives du lot direct 0.8.12 pour une paire WooCommerce/PrestaShop. La connexion Shopify se configure dans WooCommerce ; la distribution Marketplace reste distincte.
2. Configurez une même clé aléatoire d’au moins 32 caractères dans les réglages privés des deux boutiques. Ne la placez jamais dans un dépôt, une capture ou une URL.
3. Copiez le webhook affiché par chaque plugin dans le réglage de l’autre. Utilisez HTTPS, puis passez les deux boutiques en **audit** et lancez **Tester la connexion**.
4. Vérifiez la fiscalité et la priorité du catalogue. La saisie des prix WooCommerce peut rester en **TTC**, avec une TVA correctement configurée. Une fiscalité manquante demande une base HT/TTC et un taux explicites ; le connecteur ne les devine pas.
5. Capturez les catalogues, puis les contacts et les historiques de commandes nécessaires. Les actions de capture travaillent par lots ; examinez les erreurs, les stocks inconnus et les lignes sans lien.
6. Effectuez les [tests de mise en service](ACCEPTANCE.md), puis activez le mode **live**. En audit, les événements entrants sont reçus mais ne sont pas appliqués aux fiches, stocks et commandes.
   Mise à jour en ligne de commande (wp-cli, rsync) sur un hébergement dont l’opcache ne relit pas les fichiers (`opcache.validate_timestamps=0`) : à partir de 0.9.4 l’extension rafraîchit seule ses fichiers ; pour passer de 0.9.3 ou avant à 0.9.4, invalidez une fois ses fichiers dans le pool PHP-FPM du site ([OPERATIONS.md](OPERATIONS.md), « Updating on hosts whose opcache never re-reads files »).
7. Installez et vérifiez le worker sur l’hébergement, idéalement chaque minute sur chaque boutique, suivant [OPERATIONS.md](OPERATIONS.md). La présence du fichier CLI n’installe pas un planificateur. WP-Cron seul dépend des visites.

Les statuts PrestaShop inconnus sont créés dans WooCommerce avec leur identifiant et libellé d’origine. Le panneau WordPress permet de les associer à un statut WooCommerce existant, sans transformer cette correspondance en opération de paiement.

## Lire les deux côtés du connecteur

Le bandeau indique **Vous êtes ici** sur la boutique dont vous consultez l’administration et affiche les domaines des deux boutiques. Dans les comparaisons, **WordPress reste à gauche et PrestaShop à droite**. Chaque commande affiche son identifiant, sa référence et son statut natif ; **Original** et **Copie importée** distinguent les deux enregistrements. Le bouton d’application nomme toujours la boutique modifiée.

Les rapports de catalogue, commandes et contacts concernent les fiches suivies par ce connecteur, avec un filtre pour les originaux et les copies reçues. Le journal nomme explicitement les plateformes de départ et d’arrivée.

## Rattraper une commande manuellement

Ouvrez **Commandes à synchroniser**. Choisissez **Comparer WordPress → PrestaShop** ou **Comparer PrestaShop → WordPress**. Le tableau distingue les commandes absentes, identiques, modifiées et en conflit, par lots de 20 ; utilisez **Suivant** pour parcourir les autres commandes. Ces actions concernent la paire WooCommerce/PrestaShop ; les copies de consultation Shopify n’y deviennent pas des ventes WooCommerce.

**Importer cette commande** ou **Envoyer cette commande** applique uniquement la commande choisie et ses coordonnées. Cela fonctionne aussi en mode arrêté ou audit, sans réactiver le suivi automatique ni importer tout le catalogue. Les brouillons de checkout sont exclus. La destination doit avoir une licence autorisant les écritures. Les changements intervenus après la comparaison et les modifications locales du miroir sont protégés : actualisez ou examinez le conflit avant de réessayer.

Compatibilité PrestaShop : **8.2 à 9.1**, avec vérifications natives sur **8.2.8 et 9.1.5**.

## Licence et mises à jour

Le code est sous GPL-2.0-or-later. L’usage en mode **live** demande une licence Inklura Sync ([tarifs](https://plugins.inklura.fr/tarifs)) :

- Saisissez la même clé `WD29-XXXX-XXXX-XXXX-XXXX` dans le panneau **Licence** des deux boutiques.
- Chaque boutique vérifie sa licence une fois par jour depuis le worker (8 s au plus, jamais pendant une visite). Les réponses sont signées Ed25519 et vérifiées localement ; serveur injoignable ou réponse non vérifiable : aucun changement.
- Sans licence utilisable (clé absente après 14 jours, licence expirée depuis plus de 14 jours, révoquée ou inconnue), le mode live bascule en **audit** : les événements sont reçus et conservés, rien n’est appliqué ni supprimé, et le mode live reprend automatiquement.
- Seuls la clé, le type de boutique, son adresse, celle du partenaire et la version sont transmis à plugins.inklura.fr.
- Mises à jour depuis l’administration avec une licence active (écran Extensions de WordPress, bouton **Mettre à jour le module** de PrestaShop), archive contrôlée par SHA-256. Historique : [versions](https://plugins.inklura.fr/docs/versions).

## Sécurité et exploitation

- Échanges HTTPS signés HMAC-SHA256, horodatage et protection contre le rejeu par identifiant de livraison.
- Files persistantes, reprises progressives, ordre de traitement par fiche et diagnostics. Une réception réussie ne garantit pas encore l’application native : vérifiez les deux panneaux.
- Configurations, données clients, correspondances et contenus des événements restent dans les bases privées des boutiques. Ne publiez pas d’export de ces tables.
- La désactivation conserve les correspondances et l’historique de déduplication. Ne réutilisez pas ces tables pour une autre paire de boutiques.
- N’activez les comptes natifs et les retraits de galeries qu’après avoir choisi ces comportements. Aucun rapprochement automatique avec un compte utilisant déjà le même e-mail.

## Cas particuliers et validation

**Ce connecteur n’est pas une certification KerAwen.** Les tests natifs WooCommerce/PrestaShop et les scénarios locaux de concurrence, rejeu et annulation ne remplacent pas une vente et un retour réalisés dans la caisse KerAwen réelle.

- Fidélité, cartes cadeaux, achats et champs privés KerAwen : contrat d’API pris en charge ; tests dédiés dans la caisse réelle.
- Les mouvements de stock asynchrones convergent, mais ne réservent pas atomiquement le dernier article vendu simultanément sur les deux boutiques.
- Multiboutique, packs, téléchargements protégés, variantes génériques et stock mutualisé au parent demandent des adaptations spécifiques. Les quantités mixtes suivies/inconnues doivent être harmonisées.
- Écotaxe, devises incompatibles, fiscalité non mappée et écarts de frais/remises non expliqués peuvent bloquer une fiche ou une commande.
- Les définitions ACF ne sont pas copiées. Groupes, médias, relations vers produits synchronisés, taxonomies de catalogue existantes et traductions de structures complexes sont pris en charge selon le [contrat ACF](CUSTOM-FIELDS.md). Avec **ACF PRO**, le stockage natif des champs se vérifie sur l’installation cible ; les tests de traduction utilisent des schémas synthétiques.
- La suppression/désactivation des comptes natifs n’est pas propagée automatiquement. Les remboursements financiers restent exécutés sur leur plateforme d’origine.

Voir [ACCEPTANCE.md](ACCEPTANCE.md) pour la liste des vérifications à effectuer dans l’environnement cible.

## Développement

```sh
php tests/protocol.php
php tests/manual-orders.php
php tests/admin-context.php
python3 scripts/package.py
```

Test natif, **uniquement dans l’installation jetable prévue** :

```sh
WD29_WP_ROOT=/chemin/wordpress php tests/wordpress-integration.php
```

Les suites natives refusent les bases et domaines autres que leurs fixtures `wd29woo` / `wd29ps` et `woo.example.test` / `ps.example.test`. Certaines suites réinitialisent les tables du connecteur dans ces fixtures. Ne les lancez jamais sur une boutique client.

Les fichiers communs `includes/Protocol.php` et `includes/Engine.php` doivent rester identiques entre les deux dépôts. Le paquet ZIP est construit par liste explicite ; les fixtures et captures de documentation ne sont pas du code à installer sur les boutiques.

### Reproduire la capture sans données privées

```sh
php scripts/docs-preview.php > /tmp/wd29-documentation.html
```

Ce script CLI rend le composant de présentation avec une configuration fictive, sans charger WordPress, PrestaShop, une base de données ou un secret. Voir [la provenance des captures](docs/screenshots/README.md). Les captures ne représentent pas un état opérationnel réel.

## Évolutions récentes

- **0.5.1** : boutique locale et partenaire identifiés ; commandes comparées côte à côte avec statuts natifs ; filtres originaux/copies et sens des échanges explicites.

- **0.5.0** : comparaison et synchronisation manuelles des commandes dans les deux sens, y compris à l’arrêt ; exclusion des brouillons ; compatibilité PrestaShop 9.1.

- **0.4.0** : administration entièrement en français (réglages, actions, rapports, messages) ; bandeau de licence dans tout le back-office PrestaShop.
- **0.3.2** : messages de licence sans répétition, lien Réglages dans la liste des extensions (WordPress).
- **0.3.1** : mise à jour WordPress aussi depuis WP-CLI et les tâches planifiées.
- **0.3.0** : licence (panneau, vérification quotidienne signée, bascule en audit), mises à jour depuis l’administration.
- **0.2.2** : présentation commune des panneaux, indicateurs, rapports repliables, tableaux défilants et badges d’état.
- **0.2.1** : archivage des sources supprimées, galeries réversibles, contrôle des conflits techniques de commandes, ACF flexible et taxonomies de catalogue.
- **0.2.0** : champs personnalisés étendus, fournisseurs, registre des remboursements, comptes natifs facultatifs, lignes de commandes stables et diagnostics CLI.


## Pages et synchronisation manuelle (0.6)

L’administration propose Vue d’ensemble, Comparer & synchroniser, Activité, Rapports, Réglages et Licence. Les liens directs existants restent utilisables. Mettez les deux plugins en 0.6.0 avant les comparaisons de produits et contacts.

Comparer & synchroniser interroge les deux boutiques, dans le sens choisi, par lots de 20 originaux. Les actions individuelles et les lots complets fonctionnent aussi à l’arrêt/audit sans modifier ces modes. Les lots complets traitent un enregistrement par requête, d’abord les produits puis les contacts et commandes, avec arrêt après la fiche courante et journal copiable. Gardez l’onglet ouvert ; après une interruption, relancer reconnaît les copies identiques. Les conflits et erreurs restent à examiner.

Les variantes, images et champs autorisés suivent leurs produits. Les stocks existants restent gérés par les événements de stock et ne sont pas forcés par ces actions ; leurs écarts sont signalés séparément. Les contacts restent dans le répertoire du plugin sauf activation préalable des comptes natifs. Une comparaison ne crée aucune correspondance ni aucun compte.


## Liens entre les fiches produit (0.6.4)

Dans WooCommerce, ouvrez une fiche produit : le panneau latéral **Inklura Sync** propose **Voir sur PrestaShop**. Dans PrestaShop 8 ou 9, ouvrez l’onglet **Modules** de la fiche produit puis le panneau Inklura Sync : **Voir sur WooCommerce** ouvre la fiche publique correspondante dans un nouvel onglet.

Mettez les deux connecteurs à jour en 0.6.4. La correspondance repose sur l’identité enregistrée par Sync, pour les originaux comme les copies importées ; elle n’est jamais déduite du SKU ou de l’identifiant local. La vérification est différée jusqu’à l’affichage du panneau, sans polling et sans modifier les données ou le mode de synchronisation. Elle fonctionne aussi lorsque la synchronisation automatique est arrêtée.

Les produits non synchronisés, supprimés ou non publiés et les partenaires indisponibles ont un état explicite. **Réessayer** relance uniquement la lecture. Les liens publics ne donnent aucun accès à l’administration distante. Les autorisations natives de modification du produit, les protections CSRF et les signatures entre boutiques restent exigées.


## Actions depuis les fiches natives (0.6.4)

Le panneau **Inklura Sync** apparaît aussi sur les commandes (y compris HPOS dans WooCommerce) et les fiches clients natives. **Comparer** lit uniquement les données enregistrées et indique les différences, la source, la cible, les modes et l’activité récente. Enregistrez d’abord vos modifications dans l’éditeur natif.

Une fiche originale propose l’envoi vers son partenaire ; une copie importée propose sa mise à jour depuis l’original. L’action demande une confirmation simple puis vérifie à nouveau les deux instantanés. Une modification intervenue entre-temps, un conflit local, une licence insuffisante ou un retrait de variation à vérifier bloque l’écriture. L’application réussie avec confirmation distante en attente reste signalée comme partielle.

Les ajouts et modifications de variations suivent leur produit parent. Les retraits ne suppriment pas silencieusement les anciennes identités de stock : vérifiez-les dans l’administration cible avant de reprendre. L’activité affichée sur une fiche produit concerne le parent ; les événements de stock des variations restent dans le journal.

Pour les clients, le statut compare le répertoire privé Sync ; la création/mise à jour des comptes natifs reste facultative. Les copies natives liées font l’objet d’une vérification supplémentaire des noms, coordonnées, adresses et métadonnées écrasables. Une fiche non liée n’est jamais rapprochée par adresse email. Les contacts invités de commandes miroir ne sont pas traités comme de nouveaux clients originaux.

**Ouvrir l’administration distante** ouvre la fiche correspondante après connexion sur le partenaire et vérification de vos droits. Il ne transfère ni session, ni mot de passe, ni jeton d’administration. Dans PrestaShop, ouvrez une fois l’administration après la mise à jour pour enregistrer son chemin natif.

## Distribution channels

`includes/Distribution.php` fixes the channel at build time. The source and default archive remain `direct`; the Marketplace packager substitutes `woo-marketplace` in an independent copy. Stored configuration, a request parameter, a license key, or a transient never selects the distribution.

The direct-sale edition keeps the existing signed-license gate and update server. The Woo Marketplace edition sells annual updates and support through Woo, includes both connectors, and never needs a second Inklura subscription or key. Existing synchronization continues after the Woo subscription expires. The UI identifies the installed edition without claiming that a Woo subscription has been verified.

Before switching an existing pair, record its current configuration and put both stores in audit mode. Deactivate the other WooCommerce plugin, install/activate the new edition, and upload the companion from that same release through PrestaShop Module Manager. Do not uninstall either connector: settings, keys, mappings, pending events and history remain in their existing database records. Verify connection, tax and conflict settings in audit mode before explicitly returning to live mode.

A Woo connector update includes the current companion archive. Download it from Updates & support and update the PrestaShop module manually. The Marketplace companion does not fetch direct-sale updates or send a key to Inklura.

Build the companion first in the PrestaShop repository:

```sh
python3 scripts/package.py --channel woo-marketplace
```

Then build the WooCommerce archive in its repository with the actual matching companion:

```sh
python3 scripts/package.py --channel woo-marketplace --companion /path/to/same-version-marketplace-companion.zip
```

The Woo archive is `dist/woo-marketplace/inklura-sync.zip`, rooted at `inklura-sync/`, with `inklura-sync.php` as its main file. The PrestaShop archive retains its required `wd29woobridge/` folder. Packaging rejects a direct-sale companion or a version mismatch. Both packagers are deterministic and leave source files unchanged. `python3 scripts/package.py` still creates the direct-sale archive.

After extracting each Marketplace archive, run `php tests/marketplace-distribution.php /absolute/path/to/extracted/plugin`. In the Woo repository also run `php tests/marketplace-admin.php /absolute/path/to/inklura-sync` and `php tests/marketplace-bootstrap.php /absolute/path/to/inklura-sync/inklura-sync.php`. Run the existing direct-sale license, synchronization and admin regression checks too.

The Woo build passed the native integration suite on WordPress 7.1.3 / WooCommerce 11.2.1 / PHP 8.3 using both legacy order storage and HPOS with compatibility synchronization disabled. HPOS compatibility is declared. The new Marketplace distribution requires WordPress 7.0+ and WooCommerce 11.2.1+; earlier combinations are not yet claimed. It does not customize the cart or checkout UI, so it does not declare a separate Cart/Checkout Blocks extension. Marketplace submission still requires English-default localization, managed QIT checks and Woo business/technical/UX approval. Existing French screens are explicitly disclosed.

### KerAwen integration status

Registered customer/order links and source account activation are synchronized. The optional Woo account view reads KerAwen points and account-bound vouchers directly. Commerce Pro supplies the separate opt-in shared-benefits and native checkout workflows; Sync transports their signed authority requests and source-order proofs. KerAwen remains the balance authority. These Woo/PrestaShop workflows do not enable Shopify checkout redemption. See [KerAwen integration status](docs/KERAWEN-COMMERCE.md).
