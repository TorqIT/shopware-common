
# shopware-common
This repository (plugin) provides a centralized location for commonly reused code across multiple Torq Shopware projects, ensuring a single point of truth for shared functionality and enabling easier maintenance.

---

## Package Versions
**Shopware 6.6.x** use branch v3.x

**Shopware 6.7.x** use branch v4.x

## Requirements
The plugin needs Shopware Commercial with B2B Employee Management.

`Utilities\DownloadFile` needs the packages listed under `suggest` in `composer.json`. Require them in the shop that uses it.

---

## Adding a Submodule to an existing repository
Run the following command to create the shopwarecommon submodule in an existing Torq Showpare repo, then perform the steps in **Submodule Installation**.

`git submodule add -f https://github.com/TorqIT/shopware-common src/custom/plugins/TorqShopwareCommon`


## Updating Submodule 
After cloning your Git repository for the first time, pull down the submodule code by executing the following commands.

```bash
git submodule init
git submodule update
```

> **Note**: This ensures the submodule is initialized and its content is fetched.

---

## Submodule Installation
To install the submodule and set up the container, follow these steps:

1. **Build and start the container**:
   ```bash
   docker compose up --build
   ```

2. **Access the container**:
   Connect to the container as the **www-data** user by running:
   ```bash
   docker compose exec -it -u www-data php bash
   ```

3. **Install the `shopwarecommon` plugin**:
   Inside the container, add the **shopwarecommon** plugin to your Shopware project using Composer:
   ```bash
   composer require torq/shopwarecommon <version_number_here>
   ```

> **Note**: The `composer require` command will add the **shopwarecommon** plugin as a dependency and update the `composer.json` and `composer.lock` files accordingly.  It will also add the necessary files and folders to the **vendor** directory.



### Restrict Admin by IP

When **Restrict Admin by IP** is enabled in the plugin settings, requests from addresses that are not on the list get a 404 for:

- the administration (`/admin`)
- the Admin API (`/api/...`), including logins at `/api/oauth/token`, the sync API and the Admin API proxy

The storefront and the Store API (`/store-api/...`) stay open, and so do Admin API routes that Shopware serves without a login, such as the health checks under `/api/_info/`, `/api/app-system/shop/verify` and payment webhooks.

- List one IP address or CIDR range (such as `203.0.113.0/24`) per line. While the list is empty, nothing is blocked. An entry that is not an address or range (such as `203.0.113.7:443`) matches nothing.
- Add the servers of everything that uses Admin API credentials: ERP or PIM syncs, middleware, apps and Shopware's own services. That includes the shop itself if any of its code calls its Admin API through the public hostname. Their requests are blocked otherwise.
- The check uses the client address as Symfony resolves it. Behind a load balancer, ingress or CDN, set `trusted_proxies` (the `TRUSTED_PROXIES` variable) to the proxies in front of the shop, or every request appears to come from the proxy. Trust only those proxies: if the shop can be reached without going through them, trusting `REMOTE_ADDR` or a catch-all range lets a client choose its own address with `X-Forwarded-For`.
- This is an application-level check. Where you can, also restrict `/admin` and `/api` at the ingress or firewall.
- If you lock yourself out, turn the restriction off from the shop's console: `bin/console system:config:set TorqShopwareCommon.config.restrictAdminByIP false`.

### Encryption

Presently we're using the `defuse/php-encryption` library for handling encryption, and our wrapper class is `TorqShopwareCommon/src/Security/Encryption/EncryptionHandler.php`.

In order to use this plugin successfully your project will need to have an environment variable called `TORQ_SHOPWARE_COMMON_ENCRYPTION_SECRET`. The value of this can be generated using the included key generation tool available inside of all PHP containers at `vendor/bin/generate-defuse-key`.

**YOU MUST FOLLOW THESE RULES WHEN MANAGING KEYS:**

1. NEVER PUT THE ENCRYPTION KEY DIRECTLY INSIDE THE CONFIG FILE

2. NEVER COMMIT AN ENCRYPTION KEY TO A REPOSITORY

3. NEVER USE THE SAME ENCRYPTION KEY IN DEV, TEST or PROD ENVIRONMENTS.
