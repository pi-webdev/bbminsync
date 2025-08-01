# PrestaBuy MinimalSync Module Installation Guide

## Requirements

* PrestaShop version 1.7.x - 8.x.x (testing on your specific version is recommended).
* PHP version 7.2 or higher (PHP 7.4+ or 8.0+ recommended).
* Enabled PHP extensions:
    * `cURL`
    * `json`
    * `mbstring`
* Ability to set up and configure CRON jobs on your server (for automatic synchronization).
* Sufficient PHP limits (`memory_limit`, `max_execution_time`) for processing large amounts of data. A `memory_limit` of at least 256M (512M+ recommended) and `max_execution_time` of at least 300 seconds (600+ or 0 for CLI recommended) are advisable.

## Installation Methods

### 1. Via PrestaShop Admin Panel (Recommended)

1.  **Download the Module:**
    * Obtain the module's ZIP archive (`bbminsync.zip`).
2.  **Upload and Install:**
    * Log in to your PrestaShop Admin Panel.
    * Navigate to "Modules" -> "Module Catalog" (or "Module Manager").
    * In the top right corner, click the "Upload a module" button.
    * Select the downloaded `bbminsync.zip` archive and click "Open" or "Upload".
    * PrestaShop will automatically unpack and install the module.
    * After successful installation, find "PrestaBuy MinimalSync" in the module list (usually under "Migration Tools" or "Others") and click "Configure".

### 2. Manual Installation (If the first method fails)

1.  **Unzip the Module:**
    * Extract the `bbminsync.zip` archive. You should get a folder named `bbminsync`.
2.  **Upload via FTP/SFTP:**
    * Copy the `bbminsync` folder to the `modules/` directory of your PrestaShop installation on your server.
3.  **Install from Admin Panel:**
    * Log in to your PrestaShop Admin Panel.
    * Navigate to "Modules" -> "Module Catalog" (or "Module Manager").
    * Find "PrestaBuy MinimalSync" in the list (it should now appear).
    * Click the "Install" button next to it.
    * After installation, click "Configure".

## Initial Configuration

Once the module is installed and you have navigated to its configuration page, follow these initial setup steps:

1.  **Navigate to the "Module Settings" Tab:**
    * **BigBuy API Key:** Enter your valid API key provided by BigBuy.
    * **BigBuy Environment:** Choose the API environment:
        * `Sandbox`: For testing and debugging purposes. Use your Sandbox API key.
        * `Production`: For live catalog and order processing. Use your Production API key.
    * **Default Language for BigBuy Data:** Select the language in which the module will primarily request data (names, descriptions) from BigBuy. Ensure this language is also active in your PrestaShop store.
    * **Default Parent PS Category ID for Categories:** Enter the ID of the PrestaShop category under which top-level BigBuy categories will be placed if no specific parent is determined (e.g., the "Home" category ID, often `2`).
    * **Default Parent PS Category ID for Products:** (Currently less critical with the simplified product import logic, but can be set) The ID of a default PrestaShop category for products if their intended category cannot be determined.
    * **Order Status for Sending to BigBuy:** Select the PrestaShop order status that, when an order reaches it, should trigger the automatic sending of that order to BigBuy.
    * **Save Settings.**

2.  **Test API Connection:**
    * Go to the "Actions and Logs" tab.
    * Click the "Test API Connection" button. You should see a success message or an error indicating connection issues.

3.  **Log Directory Creation:**
    * The module will attempt to create a `logs/` directory inside the module's folder (`/modules/bbminsync/logs/`). Ensure your web server has write permissions for the `bbminsync` module folder to allow this directory's creation. If not created automatically, create it manually and set write permissions (e.g., `775` or `777` for testing, then restrict as needed).

## Next Steps

After initial configuration:
1.  Navigate to the **"Category Settings"** tab.
2.  Select the BigBuy categories you wish to import.
3.  Click **"Sync Categories Now"**.
4.  Once category synchronization is complete, go to the **"Products Management & Filters"** tab.
5.  In the **"Category selection for product import"** selector, choose the PrestaShop categories (created in the previous step) into which you want to import products.
6.  In the **"Products filter,"** select the product fields to import/update.
7.  Click **"Save Product Import Config"**.
8.  Click **"Sync Products Now"**.

## Uninstalling the Module

1.  Go to "Modules" -> "Module Manager".
2.  Find "PrestaBuy MinimalSync".
3.  Click "Uninstall".
    * **Caution:** Uninstalling will remove all database tables created by the module (including mappings) and all its configuration settings. Data for categories and products already imported into PrestaShop's standard tables **will not be deleted** from those standard tables.

## Troubleshooting

* **"API Key not valid" error:** Double-check your API key and the selected environment (Sandbox/Production).
* **Timeouts during synchronization:** For large catalogs, increase `max_execution_time` and `memory_limit` in your server's PHP configuration.
* **Categories/Products not importing:** Check the module logs on the "Actions and Logs" tab and the log files in the `/modules/bbminsync/logs/` directory (`api.log`, `sync.log`) for detailed error messages.
* **Permission issues:** Ensure the `img/p/` and `modules/bbminsync/logs/` folders are writable by the web server.

---
