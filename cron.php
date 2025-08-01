<?php
/**
* 2007-2025 Piunoff.eu
*
* NOTICE OF LICENSE
*
*
*
*Licensed under the Open Software License version 3.0
*
*
*
*
*  @author    Deniss Piunoff <deniss@piunoff.eu>
*  @copyright 2007-2025 Piunoff.eu
*  @license   https://opensource.org/license/osl-3-0-php Licensed under the Open Software License version 3.0
*  @link      https://www.piunoff.eu
*/

// --- Безопасность и начальная загрузка ---
// Это для прямого вызова файла. PrestaShop обычно определяет _PS_ADMIN_DIR_.
// Если запускается из CLI, путь к config/config.inc.php может быть другим.
// Мы пойдем по пути инициализации PrestaShop, как это делают многие модули.

// Устанавливаем текущую директорию в корень PrestaShop для корректной загрузки config.inc.php
// Путь к config.inc.php относителен корня сайта PrestaShop.
// Скрипт cron.php находится в /modules/bbminsync/
// Значит, нам нужно подняться на 2 уровня выше до /config/
chdir(dirname(__FILE__) . '/../../'); // Переходим в корень PrestaShop

// Проверяем, не был ли config.inc.php уже подключен
if (!defined('_PS_VERSION_')) {
    if (file_exists(dirname(__FILE__) . '/../../config/config.inc.php')) {
        require_once dirname(__FILE__) . '/../../config/config.inc.php';
    } elseif (file_exists(getcwd() . '/config/config.inc.php')) { // Если chdir сработал
        require_once getcwd() . '/config/config.inc.php';
    } else {
        die('[BBMINSYNC CRON ERROR] PrestaShop config.inc.php not found.');
    }
}

// Убедимся, что Context инициализирован
if (!Context::getContext()->shop->id) {
    Context::getContext()->shop = new Shop((int)Configuration::get('PS_SHOP_DEFAULT'));
}
// Установка текущего сотрудника (если нужно для логов или контекста)
// Context::getContext()->employee = new Employee(1); // ID первого администратора, например


// Проверка секретного токена
$cronTokenConfigKey = 'BBMINSYNC_CRON_TOKEN'; // Эта константа должна быть в основном классе модуля
$cronTokenInConfig = Configuration::get($cronTokenConfigKey);
$cronTokenFromRequest = Tools::getValue('token');

if (!$cronTokenInConfig || !$cronTokenFromRequest || $cronTokenFromRequest !== $cronTokenInConfig) {
    header('HTTP/1.1 401 Unauthorized');
    die('[BBMINSYNC CRON ERROR] Unauthorized: Invalid or missing token.');
}

// --- Подключение классов модуля ---
// Если используется Composer autoloader, он должен быть подключен в config.inc.php или bbminsync.php
// Если нет, то подключаем вручную:
$modulePath = _PS_MODULE_DIR_ . 'bbminsync/';
require_once $modulePath . 'bbminsync.php'; // Для доступа к константам модуля
require_once $modulePath . 'src/Logger/FileLogger.php';
require_once $modulePath . 'src/Repository/MappingRepository.php';
require_once $modulePath . 'src/Service/BigBuyApiService.php';
require_once $modulePath . 'src/Service/CategorySyncService.php';
require_once $modulePath . 'src/Service/ProductSyncService.php';

use Bbminsync\Logger\FileLogger;
use Bbminsync\Repository\MappingRepository;
use Bbminsync\Service\BigBuyApiService;
use Bbminsync\Service\CategorySyncService;
use Bbminsync\Service\ProductSyncService;

// --- Механизм блокировки ---
$lockFilePath = $modulePath . 'logs/cron.lock';
$lockFileFp = fopen($lockFilePath, 'c+'); // 'c+' - создать, если нет, и открыть для чтения/записи

if (!$lockFileFp || !flock($lockFileFp, LOCK_EX | LOCK_NB)) { // LOCK_NB - неблокирующая блокировка
    if ($lockFileFp) fclose($lockFileFp); // Закрыть файл, если он был открыт, но блокировка не удалась
    $message = '[BBMINSYNC CRON INFO] Another CRON process is already running. Exiting.';
    // Логгер еще не инициализирован, можно записать напрямую или использовать error_log
    error_log($message); // Стандартный PHP лог ошибок
    // Если логгер модуля уже был бы инициализирован, то через него.
    // Но лучше не инициализировать все, если уже запущен другой процесс.
    die($message);
}
// Записываем PID текущего процесса в lock-файл (опционально, для отладки)
ftruncate($lockFileFp, 0); // Очищаем файл
fwrite($lockFileFp, (string)getmypid());
fflush($lockFileFp); // Сбрасываем буфер


// --- Инициализация сервисов ---
$logger = new FileLogger($modulePath . 'logs/');
$logger->info('CRON job started.', FileLogger::LOG_TYPE_SYNC);

// Получаем настройки модуля
$apiKey = Configuration::get(Bbminsync::CONFIG_API_KEY);
$environment = Configuration::get(Bbminsync::CONFIG_ENVIRONMENT, Bbminsync::ENV_SANDBOX);
$defaultLangId = (int)Configuration::get(Bbminsync::CONFIG_LANG_ID, Configuration::get('PS_LANG_DEFAULT'));
$defaultLangIso = Language::getIsoById($defaultLangId);

if (empty($apiKey) || empty($environment) || empty($defaultLangIso)) {
    $logger->error('CRON Error: Module not fully configured (API Key, Environment, or Language missing). Exiting.', FileLogger::LOG_TYPE_SYNC);
    // Снимаем блокировку перед выходом
    flock($lockFileFp, LOCK_UN);
    fclose($lockFileFp);
    @unlink($lockFilePath); // Можно удалить lock-файл
    die('[BBMINSYNC CRON ERROR] Module not configured.');
}

$dbInstance = Db::getInstance(); // Получаем экземпляр DB
$context = Context::getContext(); // Получаем контекст

try {
    $moduleName = 'bbminsync'; // Техническое имя модуля
    $moduleInstance = Module::getInstanceByName($moduleName);
    $mappingRepository = new MappingRepository($dbInstance);
    $bigBuyApiService = new BigBuyApiService($apiKey, $environment, $defaultLangIso, $logger);

    // --- Синхронизация категорий ---
    $logger->info('CRON: Starting Category Synchronization.', FileLogger::LOG_TYPE_SYNC);
    $categorySyncService = new CategorySyncService(
  $bigBuyApiService,
 $mappingRepository,
            $logger,
           $context);

    $categorySyncResults = $categorySyncService->synchronizeSelectedCategories();
    $logger->info(
        sprintf(
            'CRON: Category Synchronization finished. Created: %d, Updated: %d, Failed: %d, Skipped: %d. Message: %s',
            $categorySyncResults['created'] ?? 0,
            $categorySyncResults['updated'] ?? 0,
            $categorySyncResults['failed'] ?? 0,
            $categorySyncResults['skipped'] ?? 0,
            $categorySyncResults['message'] ?? ''
        ),
        FileLogger::LOG_TYPE_SYNC
    );

    // --- Синхронизация товаров ---
    // (Только если категории были успешно получены из API на предыдущем шаге,
    // или если нет критических ошибок после синхронизации категорий)
    if (!isset($categorySyncResults['message']) || strpos($categorySyncResults['message'], 'API error') === false) {
        $logger->info('CRON: Starting Product Synchronization.', FileLogger::LOG_TYPE_SYNC);
        $productSyncService = new ProductSyncService(
         $bigBuyApiService,
        $mappingRepository,
                   $logger,
                  $context,
           $moduleInstance
                );

        $productSyncResults = $productSyncService->synchronizeSelectedProducts();
        $logger->info(
            sprintf(
                'CRON: Product Synchronization finished. Created: %d, Updated: %d, Failed: %d, Skipped: %d. Message: %s',
        $productSyncResults['created'] ?? 0,
                $productSyncResults['updated'] ?? 0,
                $productSyncResults['failed'] ?? 0,
                $productSyncResults['skipped'] ?? 0,
                $productSyncResults['message'] ?? ''
            ),
            FileLogger::LOG_TYPE_SYNC
        );
    } else {
        $logger->warning('CRON: Product Synchronization skipped due to issues in category synchronization.', FileLogger::LOG_TYPE_SYNC);
    }

    $logger->info('CRON job finished successfully.', FileLogger::LOG_TYPE_SYNC);

} catch (Exception $e) {
    $logger->error('CRON Error: Unhandled exception: ' . $e->getMessage() . ' Trace: ' . $e->getTraceAsString(), FileLogger::LOG_TYPE_SYNC);
    // Вывод ошибки, чтобы CRON мог ее зафиксировать, если настроено логирование вывода
    echo '[BBMINSYNC CRON EXCEPTION] ' . $e->getMessage() . PHP_EOL;
} finally {
    // --- Снятие блокировки ---
    if ($lockFileFp) {
        flock($lockFileFp, LOCK_UN); // Снимаем блокировку
        fclose($lockFileFp);       // Закрываем файл
        @unlink($lockFilePath);     // Удаляем lock-файл, чтобы он не мешал следующему запуску, если процесс "упал"
    }
}

echo '[BBMINSYNC CRON] Execution completed.' . PHP_EOL;