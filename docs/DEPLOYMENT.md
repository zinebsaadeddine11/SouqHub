# Guide de Déploiement — Firebase Hosting + Cloud Run + Docker

Ce document décrit l’architecture et la procédure de déploiement de **SouqHub** sur Google Cloud / Firebase (`souqhub-519320`).

## 1. Architecture cible de déploiement

- **Frontend (SPA React/Vite)** : déployé sur **Firebase Hosting** (`frontend/dist`), configuré dans `firebase.json` et `.firebaserc`.
- **Backend API (Laravel 13 + Apache/PHP 8.5)** : conteneurisé via `backend/Dockerfile` et déployé sur **Cloud Run** (`serviceId: souqhub-api`, région `europe-west1`).
- **Routage unifié** : `firebase.json` redirige `/api/**` vers le service Cloud Run `souqhub-api` afin d’éviter les problèmes CORS et de conserver une origine HTTPS unique.
- **Services managés requis en production** :
  - Base relationnelle MySQL 8.0 (Cloud SQL) avec `--log-bin-trust-function-creators=1` pour les triggers d’immutabilité du grand livre.
  - Instance Meilisearch persistante (VM / Cloud Run avec volume ou Meilisearch Cloud).
  - Redis ou worker dédié pour `queue:work` et Cloud Scheduler pour `schedule:run` (libération des réservations 15 min et du séquestre J+7).
  - Stockage objet compatible S3 (Google Cloud Storage) pour les images produits, justificatifs KYC et pièces de litiges (`FILESYSTEM_DISK=s3`).

> **Important (Sécurité Production)** : Dans `backend/Dockerfile`, `APP_ENV=production` et `APP_DEBUG=false` sont activés par défaut. Tant qu’un prestataire de paiement réel (CMI/Payzone) n’est pas intégré, `PaymentGatewayManager` désactive automatiquement le driver `sandbox` en production (erreurs `503`), empêchant toute fausse commande financière.

## 2. Préparation des images et build local

### 2.1 Vérification du build frontend
```powershell
cd frontend
npm ci
npm run build
```
Si vous déployez le frontend sur Firebase Hosting avec réécriture `/api/**` vers Cloud Run, laissez `VITE_API_URL` non défini (ou égal à `/api/v1`) afin d’utiliser l’origine HTTPS courante.

### 2.2 Build et test local du conteneur Docker backend
Le fichier `backend/Dockerfile` embarque PHP 8.5, Apache (`mod_rewrite`), `pdo_mysql`, et écoute sur `${PORT:-8080}` conformément aux exigences de Cloud Run.

```powershell
cd backend
docker build -t souqhub-api:local .
docker run --rm -p 8080:8080 -e APP_KEY=base64:... souqhub-api:local
```
Vérifier la route de santé : `GET http://127.0.0.1:8080/up`.

Le fichier `backend/.dockerignore` exclut `.env`, `vendor`, `storage/logs`, `tests`, et les données locales sensibles de l’image.

## 3. Déploiement sur Cloud Run (Backend API)

1. Activer la facturation (plan Blaze) et les APIs Google Cloud (`run.googleapis.com`, `artifactregistry.googleapis.com`, `sqladmin.googleapis.com`, `secretmanager.googleapis.com`).
2. Pousser l’image vers Artifact Registry :
```bash
gcloud builds submit ./backend --tag europe-west1-docker.pkg.dev/souqhub-519320/souqhub/souqhub-api:latest
```
3. Déployer sur Cloud Run avec les secrets injectés (ne jamais stocker les secrets dans le dépôt) :
```bash
gcloud run deploy souqhub-api \
  --image europe-west1-docker.pkg.dev/souqhub-519320/souqhub/souqhub-api:latest \
  --region europe-west1 \
  --platform managed \
  --allow-unauthenticated \
  --set-env-vars "APP_ENV=production,APP_DEBUG=false,SCOUT_DRIVER=meilisearch,FILESYSTEM_DISK=s3" \
  --set-secrets "APP_KEY=souqhub-app-key:latest,DB_PASSWORD=souqhub-db-pass:latest,GOOGLE_CLIENT_ID=souqhub-google-client-id:latest,MEILISEARCH_KEY=souqhub-meili-key:latest,PAYMENT_WEBHOOK_SECRET=souqhub-pay-secret:latest,CARRIER_WEBHOOK_SECRET=souqhub-carrier-secret:latest"
```
4. Exécuter les migrations (via Cloud Run Job) :
```bash
gcloud run jobs execute souqhub-migrate --region europe-west1
```

## 4. Déploiement sur Firebase Hosting (Frontend)

1. Vérifier `.firebaserc` (`"default": "souqhub-519320"`) et `firebase.json` (`"public": "frontend/dist"`).
2. Construire le frontend et déployer :
```bash
cd frontend && npm run build && cd ..
firebase deploy --only hosting
```
3. Ajouter l’URL publique (`https://souqhub-519320.web.app` et `https://souqhub-519320.firebaseapp.com`) aux **Origines JavaScript autorisées** dans Google Cloud Console (Client OAuth Web) ainsi que dans `FRONTEND_ORIGINS` côté backend.

## 5. Variables d’environnement critiques

| Variable | Rôle | Exemple |
|---|---|---|
| `APP_ENV` | Environnement (`local` / `production`) | `production` |
| `APP_KEY` | Clé de chiffrement AES-256 (RIB, CIN, adresses) | `base64:...` |
| `PAYMENT_DRIVER` | `sandbox` en local/recette, bloqué en production | `disabled` |
| `GOOGLE_CLIENT_ID` | Client ID OAuth Web Google | `...apps.googleusercontent.com` |
| `DB_*` | Connexion MySQL 8 | `mysql`, port `3306` |
| `SCOUT_DRIVER` / `MEILISEARCH_*` | Indexation et recherche produits | `meilisearch` |
| `PAYMENT_WEBHOOK_SECRET` | Secret HMAC-SHA256 webhooks paiement | hex 64 chars |
| `CARRIER_WEBHOOK_SECRET` | Secret HMAC-SHA256 webhooks transporteur | hex 64 chars |
| `FRONTEND_ORIGINS` | Origines CORS autorisées | `https://souqhub-519320.web.app` |
