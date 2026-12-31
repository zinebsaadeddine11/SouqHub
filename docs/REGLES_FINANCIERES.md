# Règles Financières et Comptables — SouqHub

Ce document formalise les invariants financiers implémentés dans `App\Services\LedgerService`, `CheckoutService`, `PaymentService`, `EscrowService`, `ReturnService`, `CancellationService` et `AdminController`.

## 1. Principes fondamentaux (Invariants)

1. **Grand livre en partie double et immuable (`ledger_transactions`, `ledger_entries`)** :
   - Chaque écriture comptable passe exclusivement par `LedgerService::post(reference, description, entries)`.
   - Toute transaction ayant `SUM(debit) !== SUM(credit)` ou un montant `<= 0` lève une `InvalidArgumentException` et annule la transaction SQL.
   - Sous MySQL, deux triggers (`ledger_entries_no_update` et `ledger_entries_no_delete`) bloquent toute modification ou suppression a posteriori : toute régularisation passe par une écriture inverse.
2. **Montants en centimes entiers** :
   - Tous les montants sont stockés et calculés en **centimes de MAD** (`unsignedBigInteger`), avec division entière (`intdiv`) pour éviter toute erreur d’arrondi flottant.
3. **Commissions figées à la commande** :
   - Le taux `commission_basis_points` (ex. `1000` = `10,00 %`) est capturé et enregistré sur chaque ligne `order_lines` lors du `CheckoutService::create`. Une évolution ultérieure du barème n’a aucun effet rétroactif sur les commandes passées.
4. **Idempotence des rappels de paiement** :
   - Chaque événement webhook ou capture Sandbox insère d’abord `event_id` (index `UNIQUE`) dans `webhook_events`. Un rejeu du même rappel retourne `duplicate` sans jamais créer de seconde écriture au grand livre ni décrémenter une deuxième fois le stock.

## 2. Plan de comptes interne

| Compte | Nature | Rôle |
|---|---|---|
| `provider` | Actif / Prestataire | Encaissements carte (CMI/Payzone) ou COD collecté par le transporteur, et décaissements de remboursements |
| `escrow_seller` | Passif séquestre | Quote-part vendeur nette bloquée jusqu’à J+7 |
| `escrow_commission` | Passif séquestre | Commission plateforme bloquée jusqu’à J+7 |
| `escrow_vat` | Passif séquestre | Part TVA collectée associée à la ligne |
| `escrow_shipping` | Passif séquestre | Frais de port alloués à la sous-commande vendeur |
| `refund_payable` | Passif transitoire | Remboursements dus (ex. paiement reçu après expiration de réservation) |
| `seller_balance` | Solde disponible vendeur | Solde libéré et reversable au vendeur après J+7 |
| `commission_income` | Produit plateforme | Commission acquise définitivement à la plateforme |

## 3. Cycle de vie des flux financiers

### 3.1 Encaissement et éclatement par sous-commande (`PaymentService::capture`)
Lorsqu’un paiement total $T = \sum_{s} (\text{biens}_s + \text{port}_s)$ est capturé :
- **Débit** `provider` : $T$
- Pour chaque sous-commande $s$ non annulée et chaque ligne :
  - $\text{TVA} = \lfloor \text{prix\_unitaire} / 6 \rfloor \times q$
  - $\text{Commission} = \lfloor \text{prix\_unitaire} \times \text{bps} / 10000 \rfloor \times q$
  - $\text{Part vendeur} = \text{Total ligne} - \text{TVA} - \text{Commission}$
- **Crédit** (liés à `sub_order_id = s`) : `escrow_seller`, `escrow_commission`, `escrow_vat`, `escrow_shipping`.

Pour le **paiement à la livraison (COD)** : aucune écriture d’encaissement n’est passée à la création ; le stock est engagé à la confirmation, puis `PaymentService::captureCodForSubOrder` passe exactement la même écriture équilibrée lorsque le transporteur confirme le statut `delivered`.

### 3.2 Paiement tardif après expiration de réservation
Si les 15 minutes de réservation ont expiré et que le stock n’est plus disponible au moment du webhook paiement :
1. Écriture 1 (`late-payment-{orderId}`) : Débit `provider` / Crédit `refund_payable`.
2. Écriture 2 (`late-refund-{orderId}`) : Débit `refund_payable` / Crédit `provider`.
3. Les sous-commandes passent à `cancelled`, le grand livre reste strictement à zéro net.

### 3.3 Annulation avant expédition (`CancellationService::cancel`)
- **Avant paiement (`pending_payment`)** : si le paiement n’a pas encore démarré (`payment_started_at IS NULL`), les réservations actives sont libérées et le montant de la sous-commande est déduit de `orders.total_centimes`.
- **Après paiement (`confirmed`, `accepted`, `preparing`)** : les soldes exacts restants sur `escrow_seller`, `escrow_commission`, `escrow_vat` et `escrow_shipping` de la sous-commande sont débités pour créditer `provider`, et le stock physique est réincrémenté.

### 3.4 Retours et remboursements partiels (`ReturnService::refund`)
Pour un retour accepté de $q$ unités sur une ligne (avant libération du séquestre) :
- Seules les quotes-parts proportionnelles de `escrow_seller`, `escrow_commission` et `escrow_vat` correspondant aux $q$ unités sont débitées, et `provider` est crédité de $\text{prix\_unitaire} \times q$.
- `order_lines.refunded_quantity` est incrémenté atomiquement afin d’empêcher tout sur-remboursement (`refunded_quantity + q <= quantity`).

### 3.5 Libération du séquestre J+7 et gel par litige (`EscrowService::release`)
- Une sous-commande `delivered` devient libérable 7 jours après `delivered_at` (`now() >= delivered_at + 7 days`).
- **Gel ciblé par sous-commande** : la présence d’un litige `open` ou d’un retour `requested` / `accepted` sur la sous-commande $s$ bloque uniquement la libération de $s$. Les autres sous-commandes de la même commande multi-vendeurs sont libérées normalement à J+7.
- À la libération :
  - **Débit** : soldes nets de `escrow_seller`, `escrow_commission`, `escrow_vat`, `escrow_shipping`.
  - **Crédit** : `seller_balance` (`escrow_seller + escrow_vat + escrow_shipping`) et `commission_income` (`escrow_commission`).
  - `sub_orders.status` passe à `completed` et `released_at` est horodaté.

### 3.6 Médiation des litiges (`AdminController::resolveDispute`)
- `refund_buyer` : crée et exécute les remboursements de toutes les quantités non encore remboursées sur la sous-commande, puis passe le litige à `resolved`.
- `release_seller` : clôture le litige (`resolved`), débloquant ainsi la sous-commande pour la libération J+7 du séquestre vers `seller_balance`.
