# Growvia — Smart Greenhouse Backend

Web dashboard for monitoring a smart greenhouse.

- **Device 1** (ESP32) — air temperature & humidity (2× AHT10) + fan relay
- **Device 2** (ESP32) — soil moisture (3× capacitive sensors) + water tank level (HC-SR04) + pump relay

Sensors publish data via MQTT → this app stores it → you see live readings, charts, and controls (fan/pump, auto or manual) from the web or the mobile app.

> Companion repos: [Growvia Mobile](https://github.com/JustSEMI/GrowviaMobile) (Flutter app) · ESP32 firmware lives outside this repo.

## Quick start

```sh
composer setup      # install dependencies, app key, migrations
npm install
npm run build
php artisan serve   # http://127.0.0.1:8000
```

### First admin account

The seeder is intentionally empty — `php artisan db:seed` creates **no** account. Create the first admin manually:

```sh
php artisan tinker --execute 'App\Models\User::create(["name"=>"Admin","email"=>"admin@example.test","password"=>"change-me-now","role"=>"admin"]);'
```

Login is rate-limited to 5 attempts/minute. Password reset goes through email (locally: check `laravel.log`, mailer is `log`).

## How it works

```
ESP32 ──MQTT──▶ Broker (EMQX, TLS/WSS) ──▶ php artisan mqtt:consume ──▶ MariaDB (readings)
                                                              │
Web / Mobile ──REST + MQTT control──▶ Laravel ──▶ MQTT ──▶ ESP32 (fan_mode, pump_mode, thresholds)
```

- **Roles:** `admin` (dashboard, settings, users) and `farmer/user` (garden panels + guides)
- **Auto modes:** fan follows the max-temperature threshold; pump follows the soil threshold (stop = start + 30%). Both modes are stored in the DB and sent to the devices as retained MQTT config, so a device restores its last mode on boot.
- **Settings UI:** thresholds, MQTT broker, and notifications — admin only.

## Project layout

| Path | What it is |
|---|---|
| `routes/web.php` | All web routes |
| `app/Http/Controllers/` | `SettingsController`, `UsersController`, `Auth/*`, API `Api/V1/*` |
| `app/Support/` | `MqttPublisher`, `DeviceControl`, `SettingRules`, … |
| `resources/views/` | Blade pages (`layouts/`, `components/`, `petani/`, `errors/`) |
| `database/migrations/` | Users (+ role) and the key-value `settings` table |
| `tests/` | PHP tests — self-contained, run from this folder |

Full API/architecture notes: see `CONTEXT.md`.

## Tests & build

```sh
php vendor/bin/phpunit     # PHP tests
npm run test:ui            # JS tests
npm run build              # front-end assets
```

## Notes

- Don't re-run `composer setup` or the seeder on a live database just to clear cache — it can rotate keys or touch accounts.
- Blade gotcha: don't put `$arr['key']` inside inline `@php(...)` or bound component attributes (`:prop="..."`) — the compiler fails silently. Compute it in the controller/route and pass a plain variable.
