<?php

namespace PardoX;

use PardoX\Core\FFI;
use RuntimeException;
use FFI\CData;

/**
 * PardoX DataFrame — columnar in-memory table backed by the Rust engine.
 *
 * Implements ArrayAccess so columns can be selected and assigned with
 * the familiar $df['col'] syntax.
 */
class DataFrame implements \ArrayAccess
{
    /** @var \FFI */
    private $ffi;

    /** @var CData|null  Opaque pointer to the Rust HyperBlockManager */
    private ?CData $ptr = null;

    // -------------------------------------------------------------------------
    // Construction & Destruction
    // -------------------------------------------------------------------------

    /**
     * @param array|CData|null $data  Array of assoc arrays, an existing CData
     *                                pointer (internal use), or null for empty.
     */
    public function __construct($data = null)
    {
        $this->ffi = FFI::getInstance();

        if ($data === null) {
            return;
        }

        if (is_array($data)) {
            $this->ingestArray($data);
            return;
        }

        // Internal: wrap an existing Rust pointer
        if ($data instanceof CData) {
            $this->ptr = $data;
            return;
        }

        throw new \InvalidArgumentException("DataFrame expects an array, CData pointer, or null.");
    }

    public function __destruct()
    {
        if ($this->ptr !== null) {
            $this->ffi->pardox_free_manager($this->ptr);
            $this->ptr = null;
        }
    }

    // -------------------------------------------------------------------------
    // Magic properties: shape, columns, dtypes
    // -------------------------------------------------------------------------

    public function __get(string $name)
    {
        switch ($name) {
            case 'shape':   return $this->getShape();
            case 'columns': return $this->getColumns();
            case 'dtypes':  return $this->getDtypes();
            default:
                throw new \BadMethodCallException("Undefined property: DataFrame::\$$name");
        }
    }

    // -------------------------------------------------------------------------
    // Factory Methods
    // -------------------------------------------------------------------------

    /**
     * Load a CSV file into a DataFrame using the Rust engine.
     *
     * @param string     $path   Path to the CSV file.
     * @param array|null $schema Associative array ['col' => 'Int64', ...] (optional).
     */
    public static function read_csv(string $path, ?array $schema = null): self
    {
        if (!file_exists($path)) {
            throw new RuntimeException("CSV file not found: $path");
        }

        $ffi = FFI::getInstance();

        $config = json_encode([
            'delimiter'  => 44,
            'quote_char' => 34,
            'has_header' => true,
            'chunk_size' => 16 * 1024 * 1024,
        ]);

        if ($schema !== null) {
            $cols = [];
            foreach ($schema as $colName => $colType) {
                $cols[] = ['name' => $colName, 'type' => $colType];
            }
            $schemaJson = json_encode(['columns' => $cols]);
        } else {
            $schemaJson = '{}';
        }

        $ptr = $ffi->pardox_load_manager_csv($path, $schemaJson, $config);

        if ($ptr === null) {
            throw new RuntimeException("Failed to load CSV: $path");
        }

        $df = new self();
        $df->ptr = $ptr;
        return $df;
    }

    /**
     * Run a SQL query via the Rust native driver and return the result as a DataFrame.
     *
     * @param string $connectionString  PostgreSQL connection URL.
     * @param string $query             SQL query to execute.
     */
    public static function read_sql(string $connectionString, string $query): self
    {
        $ffi = FFI::getInstance();

        $ptr = $ffi->pardox_scan_sql($connectionString, $query);

        if ($ptr === null) {
            throw new RuntimeException("SQL query failed. Check connection string and query.");
        }

        $df = new self();
        $df->ptr = $ptr;
        return $df;
    }

    // -------------------------------------------------------------------------
    // Inspection
    // -------------------------------------------------------------------------

    /** Returns [rows, cols]. */
    private function getShape(): array
    {
        if ($this->ptr === null) {
            return [0, 0];
        }
        $rows = (int) $this->ffi->pardox_get_row_count($this->ptr);
        $cols = count($this->getColumns());
        return [$rows, $cols];
    }

    /** Returns an ordered list of column names. */
    private function getColumns(): array
    {
        $schema = $this->fetchSchema();
        return array_column($schema['columns'] ?? [], 'name');
    }

    /** Returns ['col_name' => 'dtype', ...]. */
    private function getDtypes(): array
    {
        $schema = $this->fetchSchema();
        $result = [];
        foreach ($schema['columns'] ?? [] as $col) {
            $result[$col['name']] = $col['type'];
        }
        return $result;
    }

    // -------------------------------------------------------------------------
    // Visualization
    // -------------------------------------------------------------------------

    /**
     * Print the first N rows as an ASCII table.
     */
    public function head(int $n = 5): self
    {
        if ($this->ptr === null) {
            return $this;
        }
        return $this->slice(0, $n);
    }

    /**
     * Return a new DataFrame containing the last N rows.
     */
    public function tail(int $n = 5): self
    {
        if ($this->ptr === null) {
            return $this;
        }

        $newPtr = $this->ffi->pardox_tail_manager($this->ptr, $n);
        if ($newPtr === null) {
            throw new RuntimeException("tail() failed (Rust returned null).");
        }

        $df = new self();
        $df->ptr = $newPtr;
        return $df;
    }

    /**
     * Print N rows to stdout via Rust's ASCII formatter.
     */
    public function show(int $n = 10): void
    {
        if ($this->ptr === null) {
            echo "<Empty PardoX DataFrame>\n";
            return;
        }

        $asciiC = $this->ffi->pardox_manager_to_ascii($this->ptr, $n);
        if ($asciiC !== null) {
            echo "\n" . \FFI::string($asciiC) . "\n";
            // Note: pardox_manager_to_ascii uses a thread-local buffer (not heap-allocated),
            // so pardox_free_string must NOT be called on this pointer.
        }
    }

    /**
     * Serialize ALL rows to a JSON string (records format, no row limit).
     * Unlike the preview helpers (show/head), this exports the full DataFrame.
     *
     * @return string  JSON array string "[{...}, ...]".
     */
    public function to_json(): string
    {
        if ($this->ptr === null) {
            return '[]';
        }

        $jsonC = $this->ffi->pardox_to_json_records($this->ptr);
        if ($jsonC === null) {
            return '[]';
        }

        $json = \FFI::string($jsonC);
        $this->ffi->pardox_free_string($jsonC);
        return $json;
    }

    /**
     * Returns ALL rows as an array of associative arrays (records format).
     * Equivalent to Pandas' df.to_dict('records').
     *
     * @return array  [['col' => val, ...], ...]
     */
    public function to_dict(): array
    {
        $json = $this->to_json();
        return json_decode($json, true) ?? [];
    }

    /**
     * Returns ALL rows as an array of arrays (values format).
     * Equivalent to Pandas' df.values.tolist().
     *
     * @return array  [[val, val, ...], ...]
     */
    public function tolist(): array
    {
        if ($this->ptr === null) {
            return [];
        }

        $jsonC = $this->ffi->pardox_to_json_arrays($this->ptr);
        if ($jsonC === null) {
            return [];
        }

        $json = \FFI::string($jsonC);
        $this->ffi->pardox_free_string($jsonC);
        return json_decode($json, true) ?? [];
    }

    /**
     * Returns the frequency of each unique value in the given column.
     *
     * @param string $col  Column name.
     * @return array  Associative array ['value' => count, ...] sorted by count desc.
     */
    public function value_counts(string $col): array
    {
        if ($this->ptr === null) {
            return [];
        }

        $jsonC = $this->ffi->pardox_value_counts($this->ptr, $col);
        if ($jsonC === null) {
            return [];
        }

        $json = \FFI::string($jsonC);
        $this->ffi->pardox_free_string($jsonC);
        return json_decode($json, true) ?? [];
    }

    /**
     * Returns the unique values of the given column in insertion order.
     *
     * @param string $col  Column name.
     * @return array  Flat array of unique values.
     */
    public function unique(string $col): array
    {
        if ($this->ptr === null) {
            return [];
        }

        $jsonC = $this->ffi->pardox_unique($this->ptr, $col);
        if ($jsonC === null) {
            return [];
        }

        $json = \FFI::string($jsonC);
        $this->ffi->pardox_free_string($jsonC);
        return json_decode($json, true) ?? [];
    }

    /**
     * Return a slice (new DataFrame) by row positions.
     */
    public function iloc(int $start, int $end): self
    {
        if ($this->ptr === null) {
            return $this;
        }
        return $this->slice($start, $end - $start);
    }

    // -------------------------------------------------------------------------
    // Mutation & Transformation
    // -------------------------------------------------------------------------

    /**
     * Cast a column to a new type in-place.
     *
     * @param string $col        Column name.
     * @param string $targetType Target type string (e.g. 'Int64', 'Float64', 'Utf8').
     */
    public function cast(string $col, string $targetType): self
    {
        if ($this->ptr === null) {
            return $this;
        }

        $res = $this->ffi->pardox_cast_column($this->ptr, $col, $targetType);

        if ($res !== 1) {
            throw new RuntimeException("Failed to cast column '$col' to '$targetType'.");
        }

        return $this;
    }

    /**
     * Hash-join with another DataFrame.
     *
     * @param DataFrame   $other    Right-hand DataFrame.
     * @param string|null $on       Key column name (same on both sides).
     * @param string|null $leftOn   Left key column (when keys differ).
     * @param string|null $rightOn  Right key column (when keys differ).
     */
    public function join(DataFrame $other, ?string $on = null, ?string $leftOn = null, ?string $rightOn = null): self
    {
        $lCol = $on ?? $leftOn;
        $rCol = $on ?? $rightOn;

        if ($lCol === null || $rCol === null) {
            throw new \InvalidArgumentException("Specify 'on' or both 'leftOn' and 'rightOn'.");
        }

        $resPtr = $this->ffi->pardox_hash_join($this->ptr, $other->ptr, $lCol, $rCol);

        if ($resPtr === null) {
            throw new RuntimeException("Join failed (Rust returned null).");
        }

        $df = new self();
        $df->ptr = $resPtr;
        return $df;
    }

    /**
     * Apply a boolean Series as a row filter, returning a new DataFrame.
     */
    public function filter(Series $mask): self
    {
        if (strpos($mask->dtype, 'Boolean') === false) {
            throw new \InvalidArgumentException("Filter mask must be a Boolean Series. Got: {$mask->dtype}");
        }

        $resPtr = $this->ffi->pardox_apply_filter($this->ptr, $mask->_dfPtr(), $mask->name);

        if ($resPtr === null) {
            throw new RuntimeException("Filter operation returned null.");
        }

        $df = new self();
        $df->ptr = $resPtr;
        return $df;
    }

    /**
     * Fill null/NaN values in all numeric columns with a scalar.
     */
    public function fillna(float $val): self
    {
        if ($this->ptr === null) {
            return $this;
        }

        foreach ($this->getDtypes() as $col => $dtype) {
            if (in_array($dtype, ['Float64', 'Int64'], true)) {
                $this->ffi->pardox_fill_na($this->ptr, $col, $val);
            }
        }

        return $this;
    }

    /**
     * Round all numeric columns to N decimal places.
     */
    public function round(int $decimals = 0): self
    {
        if ($this->ptr === null) {
            return $this;
        }

        foreach ($this->getColumns() as $col) {
            // Rust kernel ignores non-numeric columns safely
            $this->ffi->pardox_round($this->ptr, $col, $decimals);
        }

        return $this;
    }

    // -------------------------------------------------------------------------
    // Writers
    // -------------------------------------------------------------------------

    /**
     * Export to a CSV file.
     */
    public function to_csv(string $path): bool
    {
        if ($this->ptr === null) {
            return false;
        }

        $res = $this->ffi->pardox_to_csv($this->ptr, $path);

        if ($res !== 1) {
            $errors = [
                -1 => 'Invalid Manager Pointer',
                -2 => 'Invalid Path String',
                -3 => 'Failed to initialize CSV Writer (check permissions)',
                -4 => 'Failed to write header',
                -5 => 'Failed to write data block',
                -6 => 'Failed to flush buffer to disk',
            ];
            $msg = $errors[(int)$res] ?? "Unknown error code: $res";
            throw new RuntimeException("to_csv failed: $msg");
        }

        return true;
    }

    /**
     * Export to native PardoX binary format (.prdx).
     */
    public function to_prdx(string $path): bool
    {
        if ($this->ptr === null) {
            return false;
        }

        $res = $this->ffi->pardox_to_prdx($this->ptr, $path);

        if ($res !== 1) {
            throw new RuntimeException("to_prdx failed with code: $res");
        }

        return true;
    }

    /**
     * Write the DataFrame to a PostgreSQL table.
     *
     * @param string $connectionString  PostgreSQL connection URL.
     * @param string $tableName         Target table.
     * @param string $mode              'append' (default) or 'upsert'.
     * @param array  $conflictCols      Columns for ON CONFLICT clause (upsert only).
     * @return int Number of rows written.
     */
    public function to_sql(
        string $connectionString,
        string $tableName,
        string $mode = 'append',
        array  $conflictCols = []
    ): int {
        if (!in_array($mode, ['append', 'upsert'], true)) {
            throw new \InvalidArgumentException("mode must be 'append' or 'upsert'.");
        }

        if ($this->ptr === null) {
            return 0;
        }

        $colsJson = json_encode($conflictCols);

        $rows = $this->ffi->pardox_write_sql(
            $this->ptr,
            $connectionString,
            $tableName,
            $mode,
            $colsJson
        );

        if ($rows < 0) {
            $errors = [
                -1   => 'Invalid Manager Pointer',
                -2   => 'Invalid connection string',
                -3   => 'Invalid table name',
                -4   => 'Invalid mode string',
                -5   => 'Invalid conflict_cols JSON',
                -100 => 'Write operation failed (check connection and table schema)',
            ];
            $msg = $errors[(int)$rows] ?? "Unknown error code: $rows";
            throw new RuntimeException("to_sql failed: $msg");
        }

        return (int) $rows;
    }

    // -------------------------------------------------------------------------
    // Static read factories for MySQL / SQL Server / MongoDB
    // -------------------------------------------------------------------------

    public static function read_mysql(string $connectionString, string $query): self
    {
        $ffi = FFI::getInstance();
        $ptr = $ffi->pardox_read_mysql($connectionString, $query);
        if ($ptr === null) {
            throw new RuntimeException("MySQL query failed. Check connection string and query.");
        }
        return new self($ptr);
    }

    public static function read_sqlserver(string $connectionString, string $query): self
    {
        $ffi = FFI::getInstance();
        $ptr = $ffi->pardox_read_sqlserver($connectionString, $query);
        if ($ptr === null) {
            throw new RuntimeException("SQL Server query failed. Check connection string and query.");
        }
        return new self($ptr);
    }

    public static function read_mongodb(string $connectionString, string $dbDotCollection): self
    {
        $ffi = FFI::getInstance();
        $ptr = $ffi->pardox_read_mongodb($connectionString, $dbDotCollection);
        if ($ptr === null) {
            throw new RuntimeException("MongoDB read failed. Check connection string and collection.");
        }
        return new self($ptr);
    }

    // -------------------------------------------------------------------------
    // Write methods for MySQL / SQL Server / MongoDB
    // -------------------------------------------------------------------------

    public function to_mysql(
        string $connectionString,
        string $tableName,
        string $mode = 'append',
        array  $conflictCols = []
    ): int {
        if ($this->ptr === null) { return 0; }
        $colsJson = json_encode($conflictCols);
        $rows = $this->ffi->pardox_write_mysql($this->ptr, $connectionString, $tableName, $mode, $colsJson);
        if ($rows < 0) {
            throw new RuntimeException("to_mysql failed with error code: $rows");
        }
        return (int) $rows;
    }

    public function to_sqlserver(
        string $connectionString,
        string $tableName,
        string $mode = 'append',
        array  $conflictCols = []
    ): int {
        if ($this->ptr === null) { return 0; }
        $colsJson = json_encode($conflictCols);
        $rows = $this->ffi->pardox_write_sqlserver($this->ptr, $connectionString, $tableName, $mode, $colsJson);
        if ($rows < 0) {
            throw new RuntimeException("to_sqlserver failed with error code: $rows");
        }
        return (int) $rows;
    }

    public function to_mongodb(
        string $connectionString,
        string $dbDotCollection,
        string $mode = 'append'
    ): int {
        if ($this->ptr === null) { return 0; }
        $rows = $this->ffi->pardox_write_mongodb($this->ptr, $connectionString, $dbDotCollection, $mode);
        if ($rows < 0) {
            throw new RuntimeException("to_mongodb failed with error code: $rows");
        }
        return (int) $rows;
    }

    // -------------------------------------------------------------------------
    // ArrayAccess — $df['col'] and $df['col'] = $series
    // -------------------------------------------------------------------------

    public function offsetExists($offset): bool
    {
        return in_array($offset, $this->getColumns(), true);
    }

    /** @return Series */
    public function offsetGet($offset): Series
    {
        if (!is_string($offset)) {
            throw new \InvalidArgumentException("Column key must be a string.");
        }
        return new Series($this, $offset);
    }

    /** Assign a computed Series back as a new (or replaced) column. */
    public function offsetSet($offset, $value): void
    {
        if (!is_string($offset)) {
            throw new \InvalidArgumentException("Column key must be a string.");
        }

        if (!($value instanceof Series)) {
            throw new \InvalidArgumentException("Value must be a PardoX Series.");
        }

        $res = $this->ffi->pardox_add_column($this->ptr, $value->_dfPtr(), $offset);

        if ($res !== 1) {
            $errors = [
                -1 => 'Invalid Pointers',
                -2 => 'Invalid Column Name',
                -3 => 'Engine Logic Error (row mismatch or duplicate name)',
            ];
            $msg = $errors[(int)$res] ?? "Unknown error: $res";
            throw new RuntimeException("Column assignment failed: $msg");
        }
    }

    public function offsetUnset($offset): void
    {
        throw new \BadMethodCallException("Column deletion is not supported.");
    }

    // -------------------------------------------------------------------------
    // Native Math Foundation (v0.3.1)
    // -------------------------------------------------------------------------

    /**
     * Columnar addition: col_a + col_b → new DataFrame with "result_math_add".
     */
    public function add(string $colA, string $colB): self
    {
        $ptr = $this->ffi->pardox_math_add($this->ptr, $colA, $colB);
        if ($ptr === null) throw new \RuntimeException("pardox_math_add returned null.");
        return new self($ptr);
    }

    /**
     * Columnar subtraction: col_a - col_b → new DataFrame with "result_math_sub".
     */
    public function sub(string $colA, string $colB): self
    {
        $ptr = $this->ffi->pardox_math_sub($this->ptr, $colA, $colB);
        if ($ptr === null) throw new \RuntimeException("pardox_math_sub returned null.");
        return new self($ptr);
    }

    /**
     * Native arithmetic mean of a column. Returns float.
     */
    public function mean(string $col): float
    {
        return (float) $this->ffi->pardox_agg_mean($this->ptr, $col);
    }

    /**
     * Native sample standard deviation of a column. Returns float.
     */
    public function std(string $col): float
    {
        return (float) $this->ffi->pardox_math_stddev($this->ptr, $col);
    }

    /**
     * Min-Max Scaler: normalizes column values to [0, 1].
     * Returns new DataFrame with column "result_minmax".
     */
    public function min_max_scale(string $col): self
    {
        $ptr = $this->ffi->pardox_math_minmax($this->ptr, $col);
        if ($ptr === null) throw new \RuntimeException("pardox_math_minmax returned null.");
        return new self($ptr);
    }

    /**
     * Sort rows by the named column.
     *
     * @param string $by        Column name to sort by.
     * @param bool   $ascending Sort order (default true = ascending).
     * @param bool   $gpu       Use GPU Bitonic sort pipeline (falls back to CPU if unavailable).
     * @return self  New sorted DataFrame.
     */
    public function sort_values(string $by, bool $ascending = true, bool $gpu = false): self
    {
        if ($gpu) {
            $ptr = $this->ffi->pardox_gpu_sort($this->ptr, $by);
        } else {
            $descending = $ascending ? 0 : 1;
            $ptr = $this->ffi->pardox_sort_values($this->ptr, $by, $descending);
        }
        if ($ptr === null) throw new \RuntimeException("Sort returned null.");
        return new self($ptr);
    }

    // -------------------------------------------------------------------------
    // Internal helpers (also used by Series)
    // -------------------------------------------------------------------------

    /**
     * Internal: expose the raw Rust pointer so Series can pass it to FFI calls.
     * @internal
     */
    public function _ptr(): ?CData
    {
        return $this->ptr;
    }

    // -------------------------------------------------------------------------
    // Private helpers
    // -------------------------------------------------------------------------

    private function ingestArray(array $data): void
    {
        if (empty($data)) {
            throw new \InvalidArgumentException("Cannot create DataFrame from empty array.");
        }

        $ndjson = '';
        foreach ($data as $row) {
            $ndjson .= json_encode($row) . "\n";
        }

        $len = strlen($ndjson);
        $ptr = $this->ffi->pardox_read_json_bytes($ndjson, $len);

        if ($ptr === null) {
            throw new RuntimeException("Rust engine failed to ingest JSON data.");
        }

        $this->ptr = $ptr;
    }

    private function slice(int $start, int $length): self
    {
        $newPtr = $this->ffi->pardox_slice_manager($this->ptr, $start, $length);

        if ($newPtr === null) {
            throw new RuntimeException("Slice operation returned null.");
        }

        $df = new self();
        $df->ptr = $newPtr;
        return $df;
    }

    private function fetchSchema(): array
    {
        if ($this->ptr === null) {
            return [];
        }

        $jsonC = $this->ffi->pardox_get_schema_json($this->ptr);
        if ($jsonC === null) {
            return [];
        }

        // pardox_get_schema_json uses a thread-local buffer (not heap-allocated),
        // so pardox_free_string must NOT be called on this pointer.
        $json = \FFI::string($jsonC);

        return json_decode($json, true) ?? [];
    }
}
