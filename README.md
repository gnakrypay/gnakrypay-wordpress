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

**État** : essayé en mode test sur un vrai WordPress (formulaires, signature des montants, création de paiement, EDD, cycle de vie des commandes). Voir le dépôt `gnakrypay-integrations` pour les autres plateformes.
