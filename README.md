# GnakryPay for WordPress

Boutons de paiement, dons, bloc Gutenberg, écran « Paiements » + export CSV (GPL-2.0-or-later, SDK `gnakry/gnakrypay-php`).

- `[gnakrypay amount="10000" label="Payer" description="…"]` — montant fixe **signé côté serveur** (non modifiable dans le navigateur).
- `[gnakrypay_don amounts="5000,10000,25000"]` — montants proposés + montant libre (minimum 1 000 GNF), nom et e-mail facultatifs.
- `[gnakrypay_adhesion amount="50000" months="12"]` — adhésion (nom + e-mail requis), date d'expiration enregistrée, rappel par e-mail 7 jours avant (paiement unique ; le prélèvement automatique attend la route Abonnements de l'API).
- **Easy Digital Downloads 3.x** — GnakryPay apparaît comme moyen de paiement quand la boutique est en GNF ; la vente passe à « Terminée » seulement après confirmation relue chez GnakryPay (montant et devise contrôlés).
- Tâche horaire de rattrapage des paiements restés « en attente », e-mail d'alerte au propriétaire, bouton « Tester la connexion », durée du lien réglable.
- Webhook : `/wp-json/gnakrypay-wp/v1/webhook` (signature vérifiée, paiement relu via l'API avant application ; jamais de rétrogradation d'un paiement confirmé).
- Clés dans `wp-config.php` possibles : `GNAKRYPAY_SECRET_KEY`, `GNAKRYPAY_WEBHOOK_SECRET`.

```bash
composer install && composer test
php bin/build.php        # dist/gnakrypay-wordpress.zip
```

**Prérequis côté GnakryPay** : le site doit être en **HTTPS** et son domaine **déclaré** dans votre compte (sinon l'API refuse l'adresse de retour). Les webhooks d'un compte de test s'enregistrent avec `POST /v1/webhooks` ; événements : `payment.success`, `payment.failed`, `payment.expired`.

**État** : essayé en mode test sur un vrai WordPress 7.2 : formulaires (montant et durée signés côté serveur, refus d'un montant falsifié, d'un nonce absent, d'une adhésion sans e-mail), création du paiement chez GnakryPay, migration de la table, tâches planifiées, passerelle Easy Digital Downloads 3.7 (commande créée, décisions « terminée », « échouée », « montant différent », rejeu sans doublon). E-mails de rappel d'adhésion (envoyé une seule fois) et d'alerte au propriétaire : contenu et déclenchement vérifiés (l'envoi réel dépend du serveur de messagerie du site). Pas encore essayé : mode live. Voir le dépôt `gnakrypay-integrations` pour les autres plateformes.
