<?php

namespace PardoX;

use PardoX\Core\FFI;
use RuntimeException;

/**
 * PardoX IO — static factory methods for reading data into DataFrames.
 *
 * Mirrors Python's pardox/io.py module.
 */
class IO
{
    /**
     * Default configuration passed to the Rust CSV reader.
     * delimiter=44 (comma), quote_char=34 (double-quote).
     */
    private const DEFAULT_CSV_CONFIG = [
        'delimiter'  => 44,
        'quote_char' => 34,
        'has_header' => true,
        'chunk_size' => 16 * 1024 * 1024,
    ];

    // Prevent instantiation
    private function __construct() {}

    // -------------------------------------------------------------------------
    // Public API
    // -------------------------------------------------------------------------

    /**
     * Read a CSV file into a PardoX DataFrame using the native Rust engine.
     *
     * @param string     $path    Absolute or relative path to the CSV file.
     * @param array|null $schema  Optional manual schema: ['col_name' => 'Int64', ...].
     *                            Pass null to trigger automatic type inference.
     * @return DataFrame
     */
    public static function read_csv(string $path, ?array $schema = null): DataFrame
    {
        if (!file_exists($path)) {
            throw new RuntimeException("File not found: $path");
        }

        return DataFrame::read_csv($path, $schema);
    }

    /**
     * Execute a SQL query via the Rust native driver and return the results.
     *
     * Bypasses PHP entirely: Rust connects to the database, executes the query,
     * and fills memory buffers directly before handing back a pointer.
     *
     * @param string $connectionString  PostgreSQL URL (e.g. "postgresql://user:pass@host:5432/db").
     * @param string $query             SQL query (e.g. "SELECT * FROM orders").
     * @return DataFrame
     */
    public static function read_sql(string $connectionString, string $query): DataFrame
    {
        return DataFrame::read_sql($connectionString, $query);
    }

    /**
     * Read from MySQL into a PardoX DataFrame using the native Rust driver.
     *
     * @param string $connectionString  MySQL URL (e.g. "mysql://user:pass@host:3306/db").
     * @param string $query             SQL query to execute.
     * @return DataFrame
     */
    public static function read_mysql(string $connectionString, string $query): DataFrame
    {
        return DataFrame::read_mysql($connectionString, $query);
    }

    /**
     * Execute arbitrary DDL or DML directly against MySQL via the Rust native driver.
     *
     * @param string $connectionString  MySQL URL.
     * @param string $query             SQL statement to execute.
     * @return int  Number of rows affected.
     */
    public static function executeMysql(string $connectionString, string $query): int
    {
        $ffi  = FFI::getInstance();
        $rows = $ffi->pardox_execute_mysql($connectionString, $query);
        if ($rows < 0) {
            throw new RuntimeException("executeMysql failed with error code: $rows");
        }
        return (int) $rows;
    }

    /**
     * Read from SQL Server into a PardoX DataFrame using the native Rust driver (tiberius).
     *
     * @param string $connectionString  ADO.NET connection string.
     * @param string $query             SQL query to execute.
     * @return DataFrame
     */
    public static function read_sqlserver(string $connectionString, string $query): DataFrame
    {
        return DataFrame::read_sqlserver($connectionString, $query);
    }

    /**
     * Execute arbitrary DDL or DML directly against SQL Server via the Rust native driver.
     *
     * @param string $connectionString  ADO.NET connection string.
     * @param string $query             SQL statement to execute.
     * @return int  Number of rows affected.
     */
    public static function executeSqlserver(string $connectionString, string $query): int
    {
        $ffi  = FFI::getInstance();
        $rows = $ffi->pardox_execute_sqlserver($connectionString, $query);
        if ($rows < 0) {
            throw new RuntimeException("executeSqlserver failed with error code: $rows");
        }
        return (int) $rows;
    }

    /**
     * Read a MongoDB collection into a PardoX DataFrame using the native Rust driver.
     *
     * @param string $connectionString   MongoDB URI (e.g. "mongodb://user:pass@host:27017").
     * @param string $dbDotCollection    Target as "database.collection" (e.g. "mydb.orders").
     * @return DataFrame
     */
    public static function read_mongodb(string $connectionString, string $dbDotCollection): DataFrame
    {
        return DataFrame::read_mongodb($connectionString, $dbDotCollection);
    }

    /**
     * Execute a MongoDB command via the Rust native driver.
     *
     * @param string $connectionString  MongoDB URI.
     * @param string $database          Target database name.
     * @param string $commandJson       JSON string of the MongoDB command document.
     *                                  e.g. '{"drop":"my_collection"}'
     * @return int  Value of the 'n' or 'ok' field from the result.
     */
    public static function executeMongodb(
        string $connectionString,
        string $database,
        string $commandJson
    ): int {
        $ffi    = FFI::getInstance();
        $result = $ffi->pardox_execute_mongodb($connectionString, $database, $commandJson);
        if ($result < 0) {
            throw new RuntimeException("executeMongodb failed with error code: $result");
        }
        return (int) $result;
    }

    /**
     * Execute arbitrary DDL or DML directly via the Rust native driver.
     *
     * Bypasses PHP entirely: Rust connects to the database and runs the statement.
     * Useful for CREATE TABLE, DROP TABLE, UPDATE, DELETE, etc.
     *
     * @param string $connectionString  PostgreSQL URL (e.g. "postgresql://user:pass@host:5432/db").
     * @param string $query             SQL statement to execute.
     * @return int  Number of rows affected (0 for DDL statements).
     * @throws RuntimeException On connection or execution failure.
     */
    public static function executeSql(string $connectionString, string $query): int
    {
        $ffi  = FFI::getInstance();
        $rows = $ffi->pardox_execute_sql($connectionString, $query);

        if ($rows < 0) {
            $errorMap = [
                -1   => 'Invalid connection string',
                -2   => 'Invalid query string',
                -100 => 'Execute operation failed (check connection and SQL syntax)',
            ];
            $msg = $errorMap[(int)$rows] ?? "Unknown error code: $rows";
            throw new RuntimeException("executeSql failed: $msg");
        }

        return (int) $rows;
    }

    /**
     * Read a native PardoX (.prdx) binary file and return a preview as a PHP array.
     *
     * Note: In v0.1 this uses the native head reader and returns a list of
     * associative arrays rather than a full DataFrame (mirrors Python's read_prdx).
     *
     * @param string $path   Path to the .prdx file.
     * @param int    $limit  Maximum number of rows to read.
     * @return array  List of associative arrays representing data rows.
     */
    public static function read_prdx(string $path, int $limit = 100): array
    {
        if (!file_exists($path)) {
            throw new RuntimeException("File not found: $path");
        }

        $ffi = FFI::getInstance();

        $jsonC = $ffi->pardox_read_head_json($path, $limit);

        if ($jsonC === null) {
            throw new RuntimeException("Failed to read PRDX file (Rust returned null): $path");
        }

        // pardox_read_head_json uses a thread-local buffer (not heap-allocated),
        // so pardox_free_string must NOT be called on this pointer.
        $json = \FFI::string($jsonC);

        $data = json_decode($json, true);

        if ($data === null) {
            throw new RuntimeException("Failed to decode PRDX data as JSON.");
        }

        return $data;
    }
}
