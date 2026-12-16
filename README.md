# Smart-ID PHP demo application

This application shows how to sign people in to a [Symfony](https://symfony.com) application with
[smart-id-php-client](https://github.com/SK-EID/smart-id-php-client) version 3, which talks to Smart-ID RP API v3.

It demonstrates three ways of authenticating:

- **QR code** (device link flow): the user scans a QR code that changes every second. Nothing has to be known about
  the user beforehand.
- **App link** (device link flow, Web2App): on a phone, a button opens the Smart-ID app on the same device, and the
  app sends the user back when they are done. Offered next to the QR code over HTTPS.
- **Identity code** (notification flow): the user enters their country and national identity code, and Smart-ID
  sends a notification to their phone. The page shows a verification code to compare with the one in the app.

Smart-ID recommends the device link flows over the notification flow. With the checks this demo makes when the
user returns, the app link is fully resistant to phishing.

After signing in, the user lands on a small blog that only signed-in users can see.

## Running with Docker

You only need [Docker](https://docs.docker.com/get-docker/).

Build the image in the application folder. This is needed once, and again whenever the code changes:

```bash
docker build -t smart-id-php-demo:1.0 ./
```

Run it:

```bash
docker run --rm -p 8001:8000 smart-id-php-demo:1.0
```

Then open [http://localhost:8001/login](http://localhost:8001/login).

The container keeps its data in an SQLite file inside the container, so the blog starts empty every time.

## Trying it out

The application is set up for the [Smart-ID demo environment](https://sk-eid.github.io/smart-id-documentation/environments.html),
so no agreement with SK ID Solutions is needed to try it.

**Without a phone**, choose *Identity code* and use one of the
[test accounts](https://sk-eid.github.io/smart-id-documentation/test_accounts.html), which answer by themselves:

| Country | Identity code | What happens                              |
|---------|---------------|-------------------------------------------|
| Estonia | 40504040001   | Signs in                                  |
| Latvia  | 050405-10009  | Signs in                                  |
| Belgium | 05040400211   | Signs in                                  |
| Estonia | 30403039917   | The user refuses                          |
| Estonia | 30403039972   | The user picks the wrong verification code |
| Estonia | 30403039983   | The user does not answer in time          |

**With a phone**, scanning the QR code needs a Smart-ID account in the demo environment. An everyday Smart-ID
account belongs to the production environment and cannot complete a demo session.

### Opening the app from the same phone

The *Open the Smart-ID app* button appears on a phone or tablet when the application is reached over HTTPS,
which the Smart-ID app needs in order to return. `http://localhost:8001` is not HTTPS and a phone cannot reach
it, so put a tunnel in front of it:

1. Run the container so that it trusts the tunnel. Without this setting the page loads, but has no button:

   ```bash
   docker run --rm -p 127.0.0.1:8001:8000 -e SYMFONY_TRUSTED_PROXIES=private_ranges smart-id-php-demo:1.0
   ```

2. Open a tunnel. [cloudflared](https://github.com/cloudflare/cloudflared) needs no account for this:

   ```bash
   cloudflared tunnel --url http://localhost:8001
   ```

   It prints an address ending in `.trycloudflare.com`, new every time. Wait a couple of minutes before
   opening it: opened too early, it can keep answering "not found" for a while.

3. Open that address with `/login` in the phone's default browser and tap the button. The phone needs the
   Smart-ID app with an account in the demo environment.

The demo is reachable from the internet while the tunnel is open; stop it with Ctrl+C. A reverse proxy with a
certificate works the same way. In production, set `SYMFONY_TRUSTED_PROXIES` to the proxy's address.

### Testing device links without a phone

The demo environment has a [mock service](https://sk-eid.github.io/smart-id-documentation/rp-api/mock_service.html)
that plays the phone: you send it a device link and a test account, and it completes the session the way that
account would. It accepts QR code links and app links, and for an app link it tells you the callback URL the
app would have opened. That is how both device link flows of this demo were tested end to end.

## Running without Docker

### Requirements

- PHP 8.4 or newer with the `curl`, `mbstring`, `openssl` and `pdo_sqlite` extensions (`intl` is recommended)
- [Composer](https://getcomposer.org)
- optionally the [Symfony CLI](https://symfony.com/download)

No database server is needed: the two tables of the blog live in an SQLite file, `var/data.db`.

### Installing

```bash
composer install
```

This installs the PHP packages into `vendor/` and downloads the one front-end package (Bootstrap) into `assets/vendor/`.
There is no Node.js build step.

Create the database:

```bash
php bin/console doctrine:migrations:migrate --no-interaction
```

Optionally add a sample author with one post:

```bash
php bin/console doctrine:fixtures:load --no-interaction
```

### Running

With the Symfony CLI:

```bash
symfony serve
```

Or with PHP's built-in web server. It handles one request at a time unless it is given workers, and the login
page makes overlapping requests:

```bash
PHP_CLI_SERVER_WORKERS=4 php -S localhost:8000 -t public
```

Then open [http://localhost:8000/login](http://localhost:8000/login).

## How it works

An authentication has three steps, the same for every flow:

1. **Start.** The browser asks the application to start a Smart-ID session. The application gets back a session ID
   and shows the user a QR code, with an app link on a phone, or a verification code.
2. **Wait.** The browser keeps asking the application for the session status, and the application asks Smart-ID.
   With a QR code, the browser also fetches a new code every second: each code is only valid for the second it
   was made in, and it has to be made on the server because it is signed with a secret.
3. **Validate.** When Smart-ID reports the session as complete, the browser posts to `/login/complete`. The
   application verifies the signature and the certificate in the response and only then signs the user in.

Step 3 is the one that matters for security. A session that completed with `OK` proves nothing until the
response has been validated.

### The app link (Web2App)

The QR code and the app link share one Smart-ID session. It is started with a *callback URL*, the address the
app sends the user back to, which carries a random value kept in the user's session.

After the user confirms, the app opens the callback URL in a new browser tab, with two values added by
Smart-ID. `GET /login/callback` then takes the place of step 3. Before the usual validation it checks that:

1. the random value is the one kept in this browser's session,
2. `sessionSecretDigest` is the digest of this session's secret, and
3. the SHA-256 hash of `userChallengeVerifier` is the user challenge inside the signed response.

Only the browser the app returned to has these values, so someone who started a session and talked another
person into opening the link cannot finish it. That is what makes the flow resist phishing. The page that
showed the link cannot finish it either: it waits for the new tab and follows it to the blog.

A callback URL works once. Opened in a different browser, it finds no session, and the user is asked to try
again from their default browser. A QR code scan in the same session still finishes through `/login/complete`.

Where to find each part:

| File | What it does |
|------|--------------|
| [src/SmartId/SmartIdService.php](src/SmartId/SmartIdService.php) | Everything that uses the Smart-ID client: configuring it, starting the flows, building the QR code link and the app link, asking for the status, validating the response and the callback, and turning errors into messages |
| [src/SmartId/PendingAuthentication.php](src/SmartId/PendingAuthentication.php) | What is remembered in the HTTP session between the steps |
| [src/Controller/LoginController.php](src/Controller/LoginController.php) | The login page and the JSON endpoints for steps 1 and 2 |
| [src/Security/SmartIdAuthenticator.php](src/Security/SmartIdAuthenticator.php) | Step 3 as a Symfony authenticator, for `/login/complete` and `/login/callback`: validates the response and creates the user |
| [src/SmartId/QrCodeRenderer.php](src/SmartId/QrCodeRenderer.php) | Draws the device link as an SVG QR code |
| [assets/login.js](assets/login.js) | The browser side: starts a flow, refreshes the QR code, shows the app link on phones, waits and submits |
| [config/packages/security.yaml](config/packages/security.yaml) | Registers the authenticator and protects the blog |

The endpoints:

| Request | Purpose |
|---------|---------|
| `POST /login/device-link` | Start the device link flow; returns the first QR code and, over HTTPS, the app link |
| `POST /login/notification` | Start the identity code flow; returns the verification code |
| `GET /login/qr-code` | A QR code for the current second |
| `GET /login/status` | `RUNNING`, `COMPLETE` or `FAILED` with a message. After the app link also `CONFIRMED_IN_APP`, then `SIGNED_IN` |
| `POST /login/complete` | Validate the response and sign in |
| `GET /login/callback` | Where the Smart-ID app returns the user after the app link; checks the callback, validates the response and signs in |

## Configuration

The Smart-ID settings are environment variables with defaults in [.env](.env). To change them on your machine,
put your values in a file named `.env.local`, which is not committed.

| Variable | Default | Meaning |
|----------|---------|---------|
| `SMART_ID_ENVIRONMENT` | `demo` | `demo` or `production`. Decides which CA certificates are trusted and which kind of device link is built |
| `SMART_ID_HOST_URL` | `https://sid.demo.sk.ee/smart-id-rp/v3` | Address of the Smart-ID RP API |
| `SMART_ID_RP_UUID` | `00000000-0000-4000-8000-000000000000` | Your Relying Party UUID |
| `SMART_ID_RP_NAME` | `DEMO` | Your Relying Party name |
| `SMART_ID_SSL_PINS` | empty | Comma-separated public key pins of the API server. Empty means the demo pins that ship with the client |
| `DATABASE_URL` | SQLite file in `var/` | Any database Doctrine supports. After changing it, generate a new migration |

### Using the production environment

You need a contract with SK ID Solutions, which gives you a Relying Party UUID and name. Then set:

```dotenv
SMART_ID_ENVIRONMENT=production
SMART_ID_HOST_URL=https://rp-api.smart-id.com/v3
SMART_ID_RP_UUID=<your UUID>
SMART_ID_RP_NAME=<your name>
SMART_ID_SSL_PINS=sha256//<pin of the current certificate>,sha256//<pin of the next certificate>
```

The pins are described in the [HTTPS pinning documentation](https://sk-eid.github.io/smart-id-documentation/https_pinning.html).

In the demo environment the client uses test CA certificates and pins that are part of the
`smart-id-php-client` package. If Smart-ID changes them, update the package:

```bash
composer update sk-id-solutions/smart-id-php-client
```

## What this demo leaves out

- **App2App**, the app link flow started from a native app instead of a web page.
- **Production hardening.** The Docker image uses PHP's built-in web server, which is meant for development.
