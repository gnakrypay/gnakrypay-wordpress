# GnakryPay for WordPress

Boutons de paiement, dons, bloc Gutenberg, écran « Paiements » + export CSV (GPL-2.0-or-later, SDK `gnakry/gnakrypay-php`).

- `[gnakrypay amount="10000" label="Payer" description="…"]` — montant fixe **signé côté serveur** (non modifiable dans le navigateur).
- `[gnakrypay_don amounts="5000,10000,25000"]` — montants proposés + montant libre (minimum 1 000 GNF).
- Webhook : `/wp-json/gnakrypay-wp/v1/webhook` (signature vérifiée, paiement relu via l'API avant application ; jamais de rétrogradation d'un paiement confirmé).
- Clés dans `wp-config.php` possibles : `GNAKRYPAY_SECRET_KEY`, `GNAKRYPAY_WEBHOOK_SECRET`.

```bash
composer install && composer test
php bin/build.php        # dist/gnakrypay-wordpress.zip
```
**État** : la logique (`includes/class-core.php`) est testée ; la glu WordPress est vérifiée par lint seulement — à essayer sur un vrai WordPress avant diffusion. Adhésions (membership) et Easy Digital Downloads : non réalisés dans cette version.
