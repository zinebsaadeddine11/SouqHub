# SouqHub

SouqHub est une marketplace multi-vendeurs avec une interface React et une API Laravel. Le projet comprend notamment le catalogue, les commandes, les espaces vendeur et administration, ainsi que la gestion des candidatures et des litiges.

## Technologies

- **Frontend** : React 19, TypeScript et Vite
- **Backend** : Laravel 13, PHP 8.5 et MySQL 8
- **Recherche** : Meilisearch
- **Environnement local** : Docker Compose

## Structure

- `frontend/` — application web
- `backend/` — API, migrations et tests
- `docs/` — documentation technique
- `docker-compose.yml` — MySQL et Meilisearch pour le développement

## Installation locale

Prérequis : PHP 8.5 avec les extensions requises par Laravel et MySQL, Composer, Node.js et Docker Compose.

Démarrer les services locaux depuis la racine :

```bash
docker compose up -d
```

Configurer et démarrer le backend :

```bash
cd backend
cp .env.example .env
composer install
php artisan key:generate
php artisan migrate
php artisan serve
```

Sous PowerShell, remplacer `cp .env.example .env` par `Copy-Item .env.example .env` si nécessaire. Vérifier les paramètres de connexion et les identifiants des services dans `backend/.env`.

Dans un second terminal, démarrer le frontend :

```bash
cd frontend
npm ci
npm run dev
```

Les identifiants Google OAuth doivent être configurés pour utiliser la connexion Google. Les variables d'environnement et les secrets locaux ne sont pas inclus dans le dépôt.

## Vérifications

```bash
cd frontend
npm run build
```

```bash
cd backend
php artisan test
```

Le fichier d'environnement d'exemple configure le paiement en mode sandbox. Une mise en production nécessite une configuration adaptée et des intégrations de paiement et de livraison réelles.
