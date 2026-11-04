1.3.0 – November 04, 2026
=============
* Added shared license guard (Mavenbird\Core\Model\LicenseGuard): a Mavenbird module is switched off in frontend, admin, REST/GraphQL API, cron and CLI when its license is blocked or invalid.
* Blocked module cannot be enabled: its "Enable" settings show No, are saved as No, and are set to No by the license cron.
* Tamper-resistant license state (signed record kept in config, database table and cache; all must match).
* 7-day grace period if the license server is unreachable; Magento never breaks when the server is down.
* Admin-only red notice and a detailed message on the module configuration page; nothing is shown on the storefront.
* License keys setting and signed license requests/responses.
