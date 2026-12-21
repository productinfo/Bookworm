## Dev Setup (Docker)

#### Prerequisites
- Docker

#### First time
```
docker-compose up --build
```

This setup now keeps `vendor`, `bootstrap/cache`, and `storage/framework` inside Docker-managed Linux volumes instead of the Windows bind mount. That cuts the biggest local PHP filesystem bottleneck on Docker Desktop, and the container auto-seeds `vendor` on first boot.

#### Every time
```
# Terminal 1
docker-compose up

# Terminal 2
npm install && npm run dev
```

Open http://localhost:8001

#### If the app suddenly feels slow again
```
docker-compose down
docker volume rm bookworm_bookworm-vendor bookworm_bookworm-bootstrap-cache bookworm_bookworm-storage-framework
docker-compose up --build
```

For the best Docker performance on Windows, keep the repo inside your WSL/Linux filesystem instead of a mounted drive like `G:\...` when possible. PHP routes touch a lot of files, and Windows bind mounts are much slower than static assets for that workload.

---

## Dev Setup (Linux)

#### Prerequisites
```
sudo apt install php8.0-cli php8.0-fpm php8.0-mbstring php8.0-xml php8.0-pgsql
```

#### First time
```
composer install
npm install
cp .env.example .env  # set DB creds
php artisan key:generate
php artisan migrate
```

#### Every time
```
# Terminal 1
php artisan serve

# Terminal 2
npm run dev
```

#### Note
laravel.log permission error: `sudo chown www-data:www-data storage -R`

---

## AI apps (MCP)

Bookworm serves an MCP server at `/mcp`, so apps like Claude and Codex can read and change your books and notes. Connect one from **Connect AI Apps** in the menu, which also lists the connected apps and disconnects them.

A book taken off a list goes to that user's Recycle Bin, a button on Home. Apps can put books there, but only the user can restore them or delete them for good.

#### Setup
```
php artisan migrate
php artisan passport:keys
```

PHP needs the `sodium` extension. The keys sign the apps' logins and are written to `storage/`. Create them as the user PHP runs as, such as with `sudo -u www-data`, since nobody else can read them. To keep them out of it, set `PASSPORT_PRIVATE_KEY` and `PASSPORT_PUBLIC_KEY` instead. Replacing them does not disconnect an app, which gets a new login by itself. Disconnect it from **Connect AI Apps** instead.

The web server must pass `/.well-known/oauth-*` to Laravel, since a rule that blocks dotfiles stops apps from finding the login.

#### How it works
- Tools are in `app/Mcp/Tools`. They and the pages save through `app/Services/Library.php`, so both follow the same rules.
- An app identifies itself with a [client ID metadata document](https://datatracker.ietf.org/doc/draft-ietf-oauth-client-id-metadata-document/). Only the hosts listed in `app/Mcp/Auth/ClientMetadata.php` are accepted.
- Open book pages and lists check for outside changes every 10 seconds and when you come back to them. A save made from an old copy of a book is refused, and the page offers to load the latest version. An app that replaces or deletes a note has to pass the revision it read, and is refused in the same way.

#### Tests
The tests erase their database, so `phpunit.xml` points them at one named `bookworm_test`. Create it once, then run `php vendor/bin/phpunit`.
