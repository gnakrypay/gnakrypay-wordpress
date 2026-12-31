=== GnakryPay for WordPress ===
Contributors: gnakrypay
Tags: payment, donation, membership, easy digital downloads, mobile money, guinea
Requires at least: 6.0
Requires PHP: 7.4
Stable tag: 0.2.0
License: GPLv2 or later

Boutons de paiement, dons, adhésions et Easy Digital Downloads avec GnakryPay (mobile money et carte, en francs guinéens).

== Description ==
* `[gnakrypay amount="10000" label="Payer"]` : bouton à montant fixe (signé côté serveur).
* `[gnakrypay_don amounts="5000,10000,25000"]` : dons, montants proposés ou libre, nom et e-mail facultatifs.
* `[gnakrypay_adhesion amount="50000" months="12"]` : adhésion d'une durée donnée, rappel par e-mail avant l'échéance.
* Easy Digital Downloads 3.x : GnakryPay comme moyen de paiement (boutique en GNF).
* Bloc « Bouton GnakryPay », écran Paiements avec export CSV, e-mail d'alerte au propriétaire.

Le statut d'un paiement n'est confirmé que par webhook signé puis relecture via l'API, avec une tâche de rattrapage chaque heure.

== Installation ==
1. Installez le zip, activez le plugin.
2. GnakryPay › Réglages : collez votre clé secrète (`sk_test_…` pour essayer), puis « Tester la connexion ».
3. Dans votre tableau de bord GnakryPay, déclarez le domaine de votre site (HTTPS obligatoire) et le webhook affiché dans les réglages ; collez son secret.

== Changelog ==
= 0.2.0 =
* Adhésions avec rappel par e-mail, passerelle Easy Digital Downloads, tâche de rattrapage, e-mail d'alerte, « Tester la connexion », messages d'erreur visibles, durée du lien réglable.
= 0.1.0 =
* Première version.
