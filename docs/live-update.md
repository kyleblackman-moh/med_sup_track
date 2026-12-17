# Updating The Live Server

Run these in Git Bash, in the app folder, one at a time. Stop at the first error.

| # | Command | When |
|---|---|---|
| 1 | `git pull --ff-only` | Always |
| 2 | `composer install` | Only if `composer.lock` changed |
| 3 | `npm install` | Only if `package.json` changed |
| 4 | `php artisan migrate` | Only if there are new files in `database/migrations` |
| 5 | `npm run build` | Always |
| 6 | `php artisan optimize` | Always, last |
| 7 | Restart the queue worker, the way it is normally started | Always: it keeps the old code and settings until then |

`php artisan optimize` saves the config, routes, events and views as ready-made files, so the app does not rebuild them on every click. It also replaces the saved files from the last update.

## Things To Know

- **After any change to `.env`, run `php artisan optimize` again.** Until then the app keeps using the old values. Restart the queue worker too.
- **To go back to no saved files:** `php artisan config:clear`, `php artisan route:clear`, `php artisan event:clear` and `php artisan view:clear`. The app then works as before, only slower. Do not use `php artisan optimize:clear` for this: it also empties the app's cache.
- A change to `php.ini` (such as turning on OPcache) needs an IIS restart.
