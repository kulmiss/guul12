# Docker for local development (secondary PC)

The owner's choice (DECISIONS #87): on the secondary PC, the project lives in **WSL** (`~/projects/guul12`).
- The **backend runs in Docker**: PHP 8.3 and MySQL 8.4.
- **Flutter runs inside WSL**, and the phone connects over Wi-Fi.

The main PC keeps Laragon. Docker is for local work only, never the live server.

## One-time setup

### 1. Docker

Install **Docker Desktop** for Windows. In Settings → Resources → **WSL integration**, turn on **Ubuntu**.
Check in WSL that it works:

```bash
docker run --rm hello-world
```

### 2. Database settings in `backend/.env`

Set these lines (keep everything else, especially `APP_KEY`):

```
DB_CONNECTION=mysql
DB_HOST=db
DB_PORT=3306
DB_DATABASE=guul12
DB_USERNAME=guul
DB_PASSWORD=guul
```

They go in `.env` on purpose, not in `compose.yaml`. Real environment variables would win over
`phpunit.xml`, and then `php artisan test` would wipe this dev database.

### 3. First start

```bash
cd ~/projects/guul12
docker compose up -d --build
docker compose logs -f app     # wait for "Server running on [http://0.0.0.0:8000]", then Ctrl+C
```

The first build takes a few minutes. Starting `app` also runs `composer install` each time, which is quick when nothing changed.

### 4. Nova and the database (first time)

```bash
docker compose exec app composer config repositories.nova path nova
docker compose exec app composer require "laravel/nova:*"
docker compose exec app php artisan migrate --force
docker compose exec app php artisan db:seed --force
docker compose exec app php artisan content:import
docker compose exec app php artisan content:import-textbook
```

Then make your Nova account. Run `docker compose exec app php artisan tinker` and follow
"Create your super admin account" in `docs/nova-setup.md`.

| Address | What |
|---|---|
| http://localhost:8000 | Website |
| http://localhost:8000/nova | Nova |

### 5. Flutter inside WSL (one time)

The Windows Flutter cannot work in the WSL folder: the `W:` drive cannot lock files, so Flutter waits forever.

1. Tools:
   ```bash
   sudo apt update
   sudo apt install -y git curl unzip xz-utils zip openjdk-21-jdk
   ```
2. Flutter **3.50.1** (the same version as CI):
   ```bash
   git clone -b 3.50.1 --depth 1 https://github.com/flutter/flutter.git ~/flutter
   ```
3. The Android command-line tools for Linux:
   - Download the "Command line tools only" **Linux** zip from https://developer.android.com/studio#command-tools.
   - Unzip it into `~/android/cmdline-tools/latest` (the `bin` folder must end up at `~/android/cmdline-tools/latest/bin`).
4. Add to the end of `~/.bashrc`, then open a new WSL window:
   ```bash
   export ANDROID_HOME="$HOME/android"
   export PATH="$HOME/flutter/bin:$ANDROID_HOME/cmdline-tools/latest/bin:$ANDROID_HOME/platform-tools:$PATH"
   ```
5. Then:
   ```bash
   sdkmanager "platform-tools"
   flutter doctor --android-licenses     # answer y
   flutter config --no-enable-swift-package-manager
   which flutter                         # must be /home/<you>/flutter/bin/flutter, not /mnt/c/...
   flutter doctor
   ```

### 6. The phone over Wi-Fi (WSL cannot see USB)

The phone and the PC must be on the same Wi-Fi.

1. On the phone: Developer options → **Wireless debugging** → on → **Pair device with pairing code**.
2. In WSL, using the IP, port and code the phone shows:
   ```bash
   adb pair 192.168.x.x:PAIR_PORT
   adb connect 192.168.x.x:PORT
   ```
   Wireless debugging shows the main `PORT`; it is not the pairing port.

## Every day

```bash
cd ~/projects/guul12
git update-index --no-skip-worktree backend/composer.json backend/composer.lock
git stash
git pull
git stash drop
docker compose up -d
docker compose exec app composer config repositories.nova path nova
docker compose exec app composer require "laravel/nova:*"
git update-index --skip-worktree backend/composer.json backend/composer.lock
docker compose exec app php artisan migrate --force
```

Then the app on the phone:

```bash
adb connect 192.168.x.x:PORT          # the port Wireless debugging shows today
adb reverse tcp:8000 tcp:8000
cd app
flutter pub get
flutter run --dart-define=API_BASE_URL=http://127.0.0.1:8000
```

Stop the backend at the end of the day with `docker compose stop`. Your data stays.

## Useful commands

| What | Command |
|---|---|
| Any artisan command | `docker compose exec app php artisan <command>` |
| Backend tests (uses its own in-memory database, never your data) | `docker compose exec app php artisan test` |
| Nova tests | `docker compose exec app php artisan test --testsuite=Nova` |
| Logs | `docker compose logs -f app` |
| After changing `backend/.env` | `docker compose restart app` |
| Backup of the dev database | `docker compose exec app php artisan guul:backup` |
| Database shell | `docker compose exec db mysql -uguul -pguul guul12` |
| Start the database again from empty | `docker compose down -v`, then setup step 4 (**deletes all local data**) |

## Database tool (HeidiSQL, DBeaver)

The database has no port on the PC by default. To get one, make `compose.override.yaml` next to
`compose.yaml` (it is in `.gitignore`), with a free port, for example 3310:

```yaml
services:
  db:
    ports:
      - "127.0.0.1:3310:3306"
```

Then run `docker compose up -d` and connect to 127.0.0.1:3310 with user `guul` and password `guul`.

## Problems

| Problem | Fix |
|---|---|
| "ports are not available" or "port … is already allocated" for 8000 | An old `php artisan serve` still runs in WSL. Stop it with Ctrl+C in its window, or run `pkill -f "artisan serve"`. |
| 8000 is used by another Docker project | Start with another port: `APP_PORT=8010 docker compose up -d`. The browser then uses http://localhost:8010. For the phone use `adb reverse tcp:8000 tcp:8010`: the app keeps `API_BASE_URL=http://127.0.0.1:8000`. |
| Permission errors on `vendor/` or `storage/` | Your WSL user is not 1000. Run `id -u`, then `UID=$(id -u) GID=$(id -g) docker compose up -d --build`. |
| The phone app says it is offline | Run `adb reverse tcp:8000 tcp:8000` again after every reconnect, and check that `docker compose ps` shows `app` running. |
