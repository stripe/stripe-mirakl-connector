Stripe Mirakl Connector Docker Sample
=======================

## About this sample

Based on [TrafeX/docker-php-nginx](https://github.com/TrafeX/docker-php-nginx), this sample project shows how to build and start the [Stripe Mirakl Connector](https://github.com/stripe/stripe-mirakl-connector) application on PHP-FPM 7.3, Nginx 1.16 and PostgreSQL 11.5 using Docker.

Although not production-ready as-is, it shows the basic configuration required.

Some examples of tasks required to complete the configuration for production:
- Replace the [certs](app/certs) content with valid certificates.
- Update [nginx.conf](app/config/nginx.conf) and [php.ini](app/config/php.ini) to fit your server configuration.
- Deny access to the OpenAPI specs.

## Installation

1. Rename [.env.dist](../../.env.dist) to `.env` and update the configuration, see the [Configuration](https://stripe.com/docs/plugins/mirakl/configuration) step in our docs.
2. From the [examples/docker](./) folder, run `make install` to start the application.
3. If you are starting the application for the first time, run `make db-install` to set up the database.

> **Security:** this sample is meant for local development. It uses default database credentials (`symfony:symfony`) and does not publish the PostgreSQL port to the host.
> The database also stores the Symfony Messenger queues that drive Stripe captures, transfers, refunds and payouts, so anyone with write access to it can move money.
> For any deployment reachable from a network, use strong unique credentials and never expose the database port (Docker-published ports bypass `ufw`-style host firewalls).

## Versioning

See also [Versioning](../../README.md#versioning).

To upgrade:

1. Delete the `var` folder to clean the cache.
2. From the root of your clone, run `git pull` to download changes.
3. From the [examples/docker](./) folder, run `docker-compose up -d --build app` to rebuild and deploy the new version.
4. Run `make db-install` to check and apply database updates.

To downgrade:

1. Find the latest database migration for the targeted version in [src/Migrations](../../src/Migrations).
2. Run the database migrations with that version, e.g. `docker-compose run --rm app bin/console doctrine:migration:migrate --no-interaction 20201016122853`
3. Delete the `var` folder to clean the cache.
4. From the root of your clone, run `git reset` to the desired commit or tag.
5. From the [examples/docker](./) folder, run `docker-compose up -d --build app` to rebuild and deploy the desired version.

## Start jobs manually

1. Find the command you wish to run manually in [app/config/crontab](app/config/crontab).
2. Run the command through docker, e.g. `docker-compose run --rm app php bin/console connector:dispatch:process-transfer`

## Read logs

Logs are available under the `app` service: `docker-compose logs -tf app`.
