> **Current runtime guide:** [Audit completion and configuration handoff](AUDIT-COMPLETION.md), with setup in [README-XAMPP.md](../README-XAMPP.md). The material below records an earlier implementation snapshot; current runtime files and the new guide take precedence. Do not reinstall historical snippets or replacement archives over the current project.

# Free PHP hosting deployment guide

Use a PHP/MySQL host for this project. A static-only host cannot execute api.php, PHP sessions, or PDO queries.

For a school or personal demonstration, alwaysdata currently offers a free personal plan with 1 GB SSD space and an alwaysdata.net site address. Its PHP hosting supports selecting the PHP version. Confirm the personal-use terms suit your project; a live commercial store needs a suitable commercial plan. [Current plans](https://www.alwaysdata.com/en/offers/), [PHP configuration](https://help.alwaysdata.com/en/docs/web-hosting/languages/php/configuration/).

InfinityFree can host browser-based PHP demos, but its free browser security blocks inbound automated requests, including webhooks. That prevents this guide's card confirmation flow from working there. [InfinityFree's API restriction](https://forum.infinityfree.com/t/why-isnt-api-access-working-on-my-website/115198).

## Deployment steps

1. Create your hosting account and PHP site. Select PHP 8.2 or newer and confirm pdo_mysql, curl, OpenSSL, fileinfo, and sessions work. Configure the document root to the uploaded app directory.
2. Create the host database and a dedicated database user. Record the host, port, username, and database name supplied by its panel. They differ from your local 127.0.0.1:3307, root user, and wbdv_db. alwaysdata documents a host of the form mysql-ACCOUNT.alwaysdata.net; use your account's exact values. [Connection information](https://help.alwaysdata.com/en/docs/technical-specifications/login-details/).
3. Export a sanitized demonstration copy of your database using phpMyAdmin or mysqldump --result-file from the main guide. Use fictitious customer data for a public class demo. Import through the host's database panel. Remove/change local-database CREATE DATABASE and USE wbdv_db statements when the hosting panel requires a prefixed database name. Do not import seed data over real existing orders.
4. Upload the app using SFTP or the host file manager. Preserve relative paths and case: Windows is case-insensitive while Linux hosting usually is not. Do not upload local database backups or implementation-guide/, .git, .agents, or .codex. Keep bin/, database/, and backup files outside public access or deny HTTP access.
5. Create the host's own config.local.php on the server. Keep your local configuration unchanged. Replace every REPLACE_ value; the port below is an example only:

   ~~~php
   <?php
   return [
       'db_host' => 'REPLACE_HOST_DATABASE_SERVER',
       'db_port' => '3306', // Use the hosting panel's actual port.
       'db_name' => 'REPLACE_HOST_DATABASE_NAME',
       'db_user' => 'REPLACE_HOST_DATABASE_USER',
       'db_pass' => 'REPLACE_HOST_DATABASE_PASSWORD',
       'app_key' => 'REPLACE_WITH_A_NEW_RANDOM_SERVER_SECRET',
       'app_base_url' => 'https://REPLACE_ACCOUNT.alwaysdata.net',
       'paymongo_secret_key' => getenv('WBDV_PAYMONGO_SECRET_KEY') ?: '',
       'paymongo_webhook_secret' => getenv('WBDV_PAYMONGO_WEBHOOK_SECRET') ?: '',
       'paymongo_live' => false,
   ];
   ~~~

6. Enable HTTPS and redirect HTTP to HTTPS in the hosting panel. Ensure PHP sees secure requests so the existing bootstrap sets secure session cookies. Configure PHP date.timezone=Asia/Manila; coordinate the MySQL session timezone with your existing timestamp convention.
7. Confirm storage/ and uploads/ are writable by the PHP account. Use the host's normal account ownership and restrictive directory permissions rather than granting everyone write access. Preserve every .htaccess, including the storage/private deny rules. Test direct access to a known private test file and expect denial.
8. For Apache 2.4, this project-root .htaccess example blocks project internals while letting PHP read them. Merge with an existing file; preserve unrelated routing rules. For another server, configure equivalent rules:

   ~~~apache
   Options -Indexes
   <FilesMatch "^(config(?:\..+)?\.php|.*\.(?:sql|bak|log|ini|env))$">
       Require all denied
   </FilesMatch>
   RewriteEngine On
   RewriteRule ^(?:database|bin|implementation-guide|\.git|\.agents|\.codex)(?:/|$) - [F,L,NC]
   ~~~

9. Configure provider test keys and a webhook for the final HTTPS domain, as described in ../README-XAMPP.md under Configure hosted card payment. Test an incoming signature-verified POST; opening the webhook URL in a browser does not test delivery. The host must allow outbound HTTPS requests to PayMongo and incoming provider POSTs without a JavaScript challenge.
10. Verify registration/login, guest/account carts, checkout prices/stock, direct permission denials, tracking estimates, audit filters, weekly/monthly reports, receipts and PDF printing. Confirm that transit/delivery only change through authorized staff updates; automatic delivery timers are disabled. Test provider confirmation and redelivery before presenting card checkout as complete.

Free hosting is a deployment option for a demonstration, not a promise of unlimited resources or commercial eligibility. Provider activation and transaction fees remain separate from web-hosting cost.
