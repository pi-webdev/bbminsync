<?php
/**
 * 2007-2025 Piunoff.eu
 *
 * NOTICE OF LICENSE
 *
 * Licensed under the Open Software License version 3.0
 *
 * @author    Deniss Piunoff <deniss@piunoff.eu>
 * @copyright 2007-2025 Piunoff.eu
 * @license   https://opensource.org/license/osl-3-0-php Licensed under the Open Software License version 3.0
 * @link      https://www.piunoff.eu
 */

namespace Bbminsync\Logger;

if (!defined('_PS_VERSION_')) {
    exit;
}

class FileLogger
{
    // Log levels
    const LOG_LEVEL_INFO = 'INFO';
    const LOG_LEVEL_WARNING = 'WARNING';
    const LOG_LEVEL_ERROR = 'ERROR';
    const LOG_LEVEL_DEBUG = 'DEBUG';

    // Log types
    const LOG_TYPE_SYNC = 'sync';
    const LOG_TYPE_API = 'api';
    const LOG_TYPE_CUSTOM = 'custom';

    private $logDirectory;
    private $defaultSyncLogFile = 'sync.log';
    private $defaultApiLogFile = 'api.log';
    private $customLogFilename = null;
    private $maxFileSize = 5 * 1024 * 1024; // 5MB
    private $maxLogFiles = 3;
    private $debugMode = false;
    private $isInitialized = false;

    /**
     * Constructor
     * 
     * @param string|null $directoryOrFilename Path to directory or filename
     * @param bool $debugMode Enable debug logging
     */
    public function __construct($directoryOrFilename = null, $debugMode = false)
    {
        $this->debugMode = $debugMode;
        try {
            $this->initializeLogger($directoryOrFilename);
        } catch (Exception $e) {
            error_log("FileLogger constructor failed: " . $e->getMessage());
        }
    }

    /**
     * Initialize logger configuration
     */
    private function initializeLogger($directoryOrFilename)
    {
        try {
            $defaultModuleLogDir = $this->getDefaultLogDirectory();
            
            if (empty($directoryOrFilename)) {
                $this->setDefaultConfiguration($defaultModuleLogDir);
            } else {
                $this->parseDirectoryOrFilename($directoryOrFilename, $defaultModuleLogDir);
            }
            
            $this->setupLogDirectory();
            $this->isInitialized = true;
            
            $this->writeDebugLog("Logger initialized successfully. Directory: {$this->logDirectory}");
            
        } catch (Exception $e) {
            $this->handleInitializationError($e);
        }
    }

    /**
     * Get default log directory
     */
    private function getDefaultLogDirectory()
    {
        return _PS_MODULE_DIR_ . 'bbminsync/logs/';
    }

    /**
     * Set default configuration
     */
    private function setDefaultConfiguration($defaultDir)
    {
        $this->logDirectory = $defaultDir;
        $this->customLogFilename = null;
        $this->writeDebugLog("Using default configuration. Directory: {$this->logDirectory}");
    }

    /**
     * Parse directory or filename parameter
     */
    private function parseDirectoryOrFilename($directoryOrFilename, $defaultDir)
    {
        $sanitizedPath = $this->sanitizePath($directoryOrFilename);
        
        if ($this->isDirectoryPath($sanitizedPath)) {
            $this->logDirectory = rtrim($sanitizedPath, DIRECTORY_SEPARATOR . '/') . DIRECTORY_SEPARATOR;
            $this->customLogFilename = null;
            $this->writeDebugLog("Parameter treated as directory: {$this->logDirectory}");
        } else {
            $this->logDirectory = $defaultDir;
            $this->customLogFilename = basename($sanitizedPath);
            $this->writeDebugLog("Parameter treated as filename. Directory: {$this->logDirectory}, Filename: {$this->customLogFilename}");
        }
    }

    /**
     * Check if path is a directory
     */
    private function isDirectoryPath($path)
    {
        return (substr($path, -1) === DIRECTORY_SEPARATOR || 
                substr($path, -1) === '/' || 
                is_dir($path));
    }

    /**
     * Sanitize file path to prevent security issues
     */
    private function sanitizePath($path)
    {
        // Remove directory traversal attempts
        $path = str_replace(['../', '..\\', '..'], '', $path);
        
        // Remove null bytes
        $path = str_replace("\0", '', $path);
        
        return trim($path);
    }

    /**
     * Setup log directory with security files
     */
    private function setupLogDirectory()
    {
        if (!$this->ensureDirectoryExists($this->logDirectory)) {
            throw new RuntimeException("Cannot create log directory: {$this->logDirectory}");
        }

        if (!is_writable($this->logDirectory)) {
            throw new RuntimeException("Log directory is not writable: {$this->logDirectory}");
        }

        $this->createSecurityFiles();
    }

    /**
     * Ensure directory exists
     */
    private function ensureDirectoryExists($directory)
    {
        if (is_dir($directory)) {
            return true;
        }

        if (!mkdir($directory, 0755, true) && !is_dir($directory)) {
            $this->writeDebugLog("Failed to create directory: {$directory}");
            return false;
        }

        $this->writeDebugLog("Created directory: {$directory}");
        return true;
    }

    /**
     * Create security files (.htaccess and index.php)
     */
    private function createSecurityFiles()
    {
        $htaccessPath = $this->logDirectory . '.htaccess';
        $indexPath = $this->logDirectory . 'index.php';

        if (!file_exists($htaccessPath)) {
            $htaccessContent = "Order deny,allow\nDeny from all\n";
            if (file_put_contents($htaccessPath, $htaccessContent) === false) {
                $this->writeDebugLog("Failed to create .htaccess");
            }
        }

        if (!file_exists($indexPath)) {
            $indexContent = $this->getIndexPhpContent();
            if (file_put_contents($indexPath, $indexContent) === false) {
                $this->writeDebugLog("Failed to create index.php");
            }
        }
    }

    /**
     * Get index.php content
     */
    private function getIndexPhpContent()
    {
        return "<?php\n" .
               "header('Expires: Mon, 26 Jul 1997 05:00:00 GMT');\n" .
               "header('Last-Modified: " . gmdate('D, d M Y H:i:s') . " GMT');\n" .
               "header('Cache-Control: no-store, no-cache, must-revalidate');\n" .
               "header('Cache-Control: post-check=0, pre-check=0', false);\n" .
               "header('Pragma: no-cache');\n" .
               "header('Location: ../');\n" .
               "exit;";
    }

    /**
     * Handle initialization errors
     */
    private function handleInitializationError($exception)
    {
        error_log("FileLogger initialization failed: " . $exception->getMessage());
        
        // Fallback to system temp directory
        $this->logDirectory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'prestashop_logs' . DIRECTORY_SEPARATOR;
        $this->customLogFilename = null;
        
        try {
            $this->ensureDirectoryExists($this->logDirectory);
            $this->isInitialized = true;
            $this->writeDebugLog("Fallback to temp directory: {$this->logDirectory}");
        } catch (Exception $e) {
            $this->isInitialized = false;
            error_log("FileLogger fallback also failed: " . $e->getMessage());
        }
    }

    /**
     * Main logging method
     */
    public function log($message, $level = self::LOG_LEVEL_DEBUG, $type = self::LOG_TYPE_SYNC)
    {
        if (!$this->isInitialized) {
            error_log("FileLogger not initialized, cannot log: " . $message);
            return false;
        }

        try {
            $this->validateLogLevel($level);
            $this->validateLogType($type);

            $filePath = $this->getLogFilePath($type);
            $formattedMessage = $this->formatLogMessage($message, $level, $type);

            $this->rotateLogFile($filePath);
            
            return $this->writeToFile($filePath, $formattedMessage);
            
        } catch (Exception $e) {
            error_log("FileLogger error: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Validate log level
     */
    private function validateLogLevel($level)
    {
        $validLevels = [
            self::LOG_LEVEL_INFO,
            self::LOG_LEVEL_WARNING,
            self::LOG_LEVEL_ERROR,
            self::LOG_LEVEL_DEBUG
        ];

        if (!in_array($level, $validLevels, true)) {
            throw new \InvalidArgumentException("Invalid log level: {$level}");
        }
    }

    /**
     * Validate log type
     */
    private function validateLogType($type)
    {
        $validTypes = [self::LOG_TYPE_API, self::LOG_TYPE_SYNC, self::LOG_TYPE_CUSTOM];
        
        if (!in_array($type, $validTypes, true)) {
            throw new \InvalidArgumentException("Invalid log type: {$type}");
        }
    }

    /**
     * Get log file path
     */
    private function getLogFilePath($type)
    {
        if ($this->customLogFilename !== null) {
            if (empty(trim($this->customLogFilename))) {
                throw new \InvalidArgumentException("Custom log filename cannot be empty");
            }
            $calculatedPath = $this->logDirectory . $this->customLogFilename;
        } else {
            $fileName = ($type === self::LOG_TYPE_API) ? $this->defaultApiLogFile : $this->defaultSyncLogFile;
            $calculatedPath = $this->logDirectory . $fileName;
        }

        $this->writeDebugLog("Log file path: {$calculatedPath} for type: {$type}");
        return $calculatedPath;
    }

    /**
     * Format log message
     */
    private function formatLogMessage($message, $level, $type)
    {
        return sprintf(
            "[%s] [%s] [%s] %s%s",
            date('Y-m-d H:i:s'),
            strtoupper($level),
            $type,
            $message,
            PHP_EOL
        );
    }

    /**
     * Write content to file with locking
     */
    private function writeToFile($filePath, $content)
    {
        // Ensure file exists and is writable
        if (!file_exists($filePath)) {
            if (!touch($filePath) || !chmod($filePath, 0644)) {
                throw new RuntimeException("Cannot create log file: {$filePath}");
            }
        }

        // Write with file locking
        $result = file_put_contents($filePath, $content, FILE_APPEND | LOCK_EX);
        
        if ($result === false) {
            throw new RuntimeException("Cannot write to log file: {$filePath}");
        }

        $this->writeDebugLog("Successfully wrote to: {$filePath}");
        return true;
    }

    /**
     * Rotate log file if necessary
     */
    private function rotateLogFile($filePath)
    {
        if (!file_exists($filePath)) {
            return;
        }

        clearstatcache(true, $filePath);
        $currentSize = filesize($filePath);

        if ($currentSize < $this->maxFileSize) {
            return;
        }

        $this->writeDebugLog("Starting rotation for: {$filePath} (size: {$currentSize})");

        try {
            // Remove oldest rotated file
            $oldestFile = $filePath . '.' . ($this->maxLogFiles - 1);
            if (file_exists($oldestFile)) {
                unlink($oldestFile);
            }

            // Shift existing rotated files
            for ($i = $this->maxLogFiles - 2; $i >= 0; --$i) {
                $currentFile = ($i === 0) ? $filePath : ($filePath . '.' . $i);
                $nextFile = $filePath . '.' . ($i + 1);

                if (file_exists($currentFile)) {
                    rename($currentFile, $nextFile);
                }
            }

            // Create new empty main file
            touch($filePath);
            chmod($filePath, 0644);

            $this->writeDebugLog("Rotation completed for: {$filePath}");

        } catch (Exception $e) {
            $this->writeDebugLog("Rotation failed: " . $e->getMessage());
        }
    }

    /**
     * Write debug log message
     */
    private function writeDebugLog($message)
    {
        if (!$this->debugMode) {
            return;
        }

        $debugFile = $this->logDirectory . 'debug.log';
        $debugMessage = date('[Y-m-d H:i:s] ') . "FileLogger DEBUG: {$message}" . PHP_EOL;
        
        @file_put_contents($debugFile, $debugMessage, FILE_APPEND | LOCK_EX);
    }

    // Convenience methods
    public function info($message, $type = self::LOG_TYPE_SYNC)
    {
        return $this->log($message, self::LOG_LEVEL_INFO, $type);
    }

    public function warning($message, $type = self::LOG_TYPE_SYNC)
    {
        return $this->log($message, self::LOG_LEVEL_WARNING, $type);
    }

    public function error($message, $type = self::LOG_TYPE_SYNC)
    {
        return $this->log($message, self::LOG_LEVEL_ERROR, $type);
    }

    public function debug($message, $type = self::LOG_TYPE_SYNC)
    {
        return $this->log($message, self::LOG_LEVEL_DEBUG, $type);
    }

    /**
     * Get log content
     */
    public function getLogContent($type = self::LOG_TYPE_SYNC, $lines = 50)
    {
        if (!$this->isInitialized) {
            return 'Logger not initialized';
        }

        try {
            $filePath = $this->getLogFilePath($type);

            if (!file_exists($filePath) || !is_readable($filePath)) {
                return 'Log file not found or not readable: ' . basename($filePath);
            }

            $fileContent = file($filePath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            
            if ($fileContent === false) {
                return 'Failed to read log file: ' . basename($filePath);
            }

            if (empty($fileContent)) {
                return 'Log is empty: ' . basename($filePath);
            }

            $contentArray = array_slice($fileContent, -$lines);
            return implode(PHP_EOL, $contentArray);

        } catch (Exception $e) {
            return 'Error reading log: ' . $e->getMessage();
        }
    }

    /**
     * Clear log file
     */
    public function clearLog($type = self::LOG_TYPE_SYNC)
    {
        if (!$this->isInitialized) {
            return false;
        }

        try {
            $filePath = $this->getLogFilePath($type);
            
            if (file_put_contents($filePath, '') !== false) {
                $this->log('Log file cleared: ' . basename($filePath), self::LOG_LEVEL_INFO, $type);
                return true;
            }
            
            return false;

        } catch (Exception $e) {
            $this->writeDebugLog("Failed to clear log: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Get logger statistics
     */
    public function getStats()
    {
        if (!$this->isInitialized) {
            return ['status' => 'not_initialized'];
        }

        $stats = [
            'status' => 'initialized',
            'log_directory' => $this->logDirectory,
            'custom_filename' => $this->customLogFilename,
            'max_file_size' => $this->maxFileSize,
            'max_log_files' => $this->maxLogFiles,
            'debug_mode' => $this->debugMode,
            'files' => []
        ];

        // Get info about log files
        $logFiles = [
            self::LOG_TYPE_SYNC => $this->defaultSyncLogFile,
            self::LOG_TYPE_API => $this->defaultApiLogFile
        ];

        foreach ($logFiles as $type => $filename) {
            $filePath = $this->logDirectory . $filename;
            $stats['files'][$type] = [
                'path' => $filePath,
                'exists' => file_exists($filePath),
                'size' => file_exists($filePath) ? filesize($filePath) : 0,
                'writable' => file_exists($filePath) ? is_writable($filePath) : is_writable($this->logDirectory)
            ];
        }

        return $stats;
    }

    /**
     * Set maximum file size for rotation
     */
    public function setMaxFileSize($size)
    {
        if ($size > 0) {
            $this->maxFileSize = $size;
        }
    }

    /**
     * Set maximum number of rotated files
     */
    public function setMaxLogFiles($count)
    {
        if ($count > 0) {
            $this->maxLogFiles = $count;
        }
    }

    /**
     * Enable or disable debug mode
     */
    public function setDebugMode($enabled)
    {
        $this->debugMode = (bool)$enabled;
    }
}