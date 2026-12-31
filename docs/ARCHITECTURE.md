# Architecture Technique — SouqHub

## 1. Vue d’ensemble

SouqHub est une marketplace multi-vendeurs bâtie sur une architecture découplée API + SPA :

- **Frontend (`frontend/`)** : application monopage React 19 + TypeScript + Vite (`src/main.tsx`, `src/Checkout.tsx`, `src/SellerApplication.tsx`, `src/Workspace.tsx`, `src/ProductDetail.tsx`, `src/Reviews.tsx`, `src/DisputeThread.tsx`, `src/i18n.tsx`), bilingue **Français (LTR)** et **Arabe (RTL)**.
- **Backend (`backend/`)** : API REST JSON versionnée `/api/v1` sous **Laravel 13** (`PHP 8.5`), authentification Sanctum + vérification OIDC Google (`GoogleIdentityVerifier`).
- **Base relationnelle** : **MySQL 8.0** (compatible PostgreSQL) pour les transactions ACID, la réservation atomique des stocks et l’immutabilité du grand livre par triggers SQL.
- **Moteur de recherche** : **Meilisearch v1.12** synchronisé depuis le modèle `App\Models\Variant` via Laravel Scout et requêté directement par `CatalogController` pour les facettes (`category`, `maker`) et le tri.
- **Asynchronisme & planification** : file de tâches (`QUEUE_CONNECTION=database`, configurable Redis en production) et planificateur Laravel (`routes/console.php`).

## 2. Diagramme d’architecture

```mermaid
flowchart LR
    U[Navigateur Acheteur / Vendeur / Modérateur] --> FH[Firebase Hosting / Vite SPA]
    FH -->|/api/v1/**| CR[Laravel 13 API - Cloud Run / PHP]
    CR --> MY[(MySQL 8.0 - Transactions & Grand Livre)]
    CR --> MS[(Meilisearch v1.12 - Index 400k+ variantes)]
    CR --> FS[(Stockage privé - KYC & Litiges)]
    CR --> Q[Queue Worker & Scheduler]
    Q -->|Webhooks HMAC-SHA256| CR
    CR -->|OAuth2 / OIDC| G[Google Identity]
    CR -->|PaymentGateway Interface| PG[Sandbox CMI/Payzone / Prestataire réel]
```

## 3. Découpage fonctionnel

### 3.1 Vitrine & Catalogue (`CatalogController`, `ReviewController`)
- Recherche plein texte tolérante aux fautes, synonymes (`config/scout.php`), facettes dynamiques (`category`, `maker`), filtrage par fourchette de prix (`min_price`, `max_price`), tri (`relevance`, `price_asc`, `price_desc`, `newest`) et suggestions temps réel (`/api/v1/products/suggest`).
- Optimisation recherche 400 000 produits : mise en cache des catégories (`Cache::remember`), requête directe via singleton `Meilisearch\Client` et lecture batch par clé primaire sur `variants` + `products`.
- Avis vérifiés : un acheteur ne peut publier un avis qu’après livraison (`delivered` / `completed`), une seule fois par produit et par commande, avec modération des signalements et réponse vendeur.

### 3.2 Onboarding Vendeur KYC (`SellerController`, `AdminController`) — Modules A1–A2
- Parcours en 5 étapes : Identité (`CIN` chiffrée au repos), Société (`ICE`, `RC`, forme juridique), Coordonnées bancaires (`RIB` 24 chiffres chiffré via `Crypt::encryptString`), Justificatifs KYC privés (`seller_kyc_documents`), et Signature électronique horodatée avec empreinte SHA-256 (`terms_signature_hash`).
- File de validation modérateur avec décisions `approved`, `changes_requested` (demande de compléments motivée) ou `rejected`, et journal d’audit chronologique (`seller_application_events`).

### 3.3 Panier, Éclatement & Stock (`CheckoutService`, `StockReservationService`)
- Recalcul systématique des prix et disponibilités côté serveur (`/checkout/preview` et `/checkout`).
- Réservation atomique des variantes par ordre déterministe d’ID (`ksort`), expiration à 15 minutes (`reservations.expires_at`), zéro survente possible (`WHERE (stock_physical - stock_reserved) >= ?`).
- Protection anti-double clic par clé d’idempotence unique par acheteur `(buyer_id, idempotency_key)`.
- Adresse de livraison chiffrée au repos sur la commande (`orders.shipping_address_encrypted`).
- Éclatement automatique en sous-commandes indépendantes par vendeur (`sub_orders`).

### 3.4 Paiement, Transporteur & Séquestre (`PaymentGateway`, `PaymentService`, `CarrierService`, `EscrowService`, `ReturnService`)
- Interface `App\Contracts\PaymentGateway` résolue par `PaymentGatewayManager` :
  - `SandboxPaymentGateway` actif uniquement hors `production` lorsque `PAYMENT_DRIVER=sandbox` (adaptateur CMI/Payzone 3-D Secure simulé + COD).
  - `DisabledPaymentGateway` forcé en `production` tant qu’aucun prestataire réel certifié PCI-DSS n’est branché.
- Webhooks entrants (`/webhooks/payment`, `/webhooks/carrier`) protégés par signature HMAC-SHA256 (`VerifyWebhookSignature`) et dédupliqués dans `webhook_events.event_id`.
- Transporteur centralisé dans `CarrierService` (génération du suivi, transition `preparing -> shipped -> delivered`, capture COD à la livraison).
- Séquestre J+7 (`EscrowService`) bloqué si un litige ou un retour actif existe sur la sous-commande concernée, sans impacter les autres vendeurs de la même commande.

## 4. Sécurité et Conformité

- **Authentification** : jetons Sanctum + middleware `google.identity` imposant une identité Google vérifiée hors environnement `testing`. Les routes `auth/register` et `auth/login` retournent `404` hors `testing`.
- **Données sensibles chiffrées** : `orders.shipping_address_encrypted`, `seller_profiles.rib_encrypted`, `seller_profiles.identity_cin_encrypted` via `Crypt::encryptString` (AES-256-CBC).
- **Fichiers privés** : pièces KYC (`kyc-documents/`) et pièces jointes de litiges (`disputes/`) stockées hors `public/` et servies uniquement aux ayants droit avec `X-Content-Type-Options: nosniff`.
- **PCI-DSS** : aucune donnée de carte bancaire n’est stockée ni transmise dans la base SouqHub.
