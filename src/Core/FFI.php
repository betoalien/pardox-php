<?php

namespace PardoX\Core;

use FFI as PhpFFI;
use RuntimeException;

class FFI
{
    private static ?PhpFFI $instance = null;

    /**
     * Singleton: Loads the PardoX Engine via FFI.
     *
     * @return PhpFFI The raw FFI instance.
     * @throws RuntimeException If FFI extension is missing or loading fails.
     */
    public static function getInstance(): PhpFFI
    {
        if (self::$instance !== null) {
            return self::$instance;
        }

        if (!extension_loaded('ffi')) {
            throw new RuntimeException("PardoX requires the 'ffi' extension in php.ini (ffi.enable=true).");
        }

        $libPath = Lib::getLibraryPath();

        // Complete C-ABI Header — must match all exported Rust functions
        $cHeader = <<<C_HEADER
            typedef void HyperBlockManager;

            // --- Engine Initialization ---
            void pardox_init_engine();

            // --- Memory Management ---
            void pardox_free_manager(HyperBlockManager* mgr);
            void pardox_free_string(char* ptr);

            // --- Ingestion ---
            HyperBlockManager* pardox_read_json_bytes(const char* bytes, size_t len);
            HyperBlockManager* pardox_load_manager_csv(const char* path, const char* schema, const char* config);

            // --- Native SQL Read ---
            HyperBlockManager* pardox_scan_sql(const char* conn_str, const char* query);

            // --- Joins ---
            HyperBlockManager* pardox_hash_join(HyperBlockManager* left, HyperBlockManager* right, const char* left_key, const char* right_key);

            // --- Slicing & Navigation ---
            HyperBlockManager* pardox_slice_manager(HyperBlockManager* mgr, size_t start, size_t len);
            HyperBlockManager* pardox_tail_manager(HyperBlockManager* mgr, size_t n);

            // --- Inspection ---
            long long pardox_get_row_count(HyperBlockManager* mgr);
            char* pardox_get_schema_json(HyperBlockManager* mgr);
            char* pardox_manager_to_json(HyperBlockManager* mgr, size_t limit);
            char* pardox_manager_to_ascii(HyperBlockManager* mgr, size_t limit);
            char* pardox_manager_to_json_range(HyperBlockManager* mgr, size_t start, size_t limit);

            // --- Casting & Column Mutation ---
            int pardox_cast_column(HyperBlockManager* mgr, const char* col_name, const char* target_type);
            long long pardox_add_column(HyperBlockManager* target, HyperBlockManager* source, const char* col_name);

            // --- Cleaning ---
            long long pardox_fill_na(HyperBlockManager* mgr, const char* col, double val);
            long long pardox_round(HyperBlockManager* mgr, const char* col, int decimals);

            // --- Writers ---
            long long pardox_to_csv(HyperBlockManager* mgr, const char* path);
            long long pardox_to_prdx(HyperBlockManager* mgr, const char* path);
            long long pardox_write_sql(HyperBlockManager* mgr, const char* conn_str, const char* table, const char* mode, const char* conflict_cols_json);
            long long pardox_execute_sql(const char* conn_str, const char* query);

            // --- Arithmetic (Series) ---
            HyperBlockManager* pardox_series_add(HyperBlockManager* left, const char* left_col, HyperBlockManager* right, const char* right_col);
            HyperBlockManager* pardox_series_sub(HyperBlockManager* left, const char* left_col, HyperBlockManager* right, const char* right_col);
            HyperBlockManager* pardox_series_mul(HyperBlockManager* left, const char* left_col, HyperBlockManager* right, const char* right_col);
            HyperBlockManager* pardox_series_div(HyperBlockManager* left, const char* left_col, HyperBlockManager* right, const char* right_col);
            HyperBlockManager* pardox_series_mod(HyperBlockManager* left, const char* left_col, HyperBlockManager* right, const char* right_col);

            // --- Filter Predicates ---
            HyperBlockManager* pardox_filter_compare(HyperBlockManager* left, const char* left_col, HyperBlockManager* right, const char* right_col, int op_code);
            HyperBlockManager* pardox_filter_compare_scalar(HyperBlockManager* mgr, const char* col, double val_f64, long long val_i64, int is_float, int op_code);
            HyperBlockManager* pardox_apply_filter(HyperBlockManager* data, HyperBlockManager* mask, const char* mask_col);

            // --- Aggregations ---
            double pardox_agg_sum(HyperBlockManager* mgr, const char* col);
            double pardox_agg_mean(HyperBlockManager* mgr, const char* col);
            double pardox_agg_min(HyperBlockManager* mgr, const char* col);
            double pardox_agg_max(HyperBlockManager* mgr, const char* col);
            double pardox_agg_count(HyperBlockManager* mgr, const char* col);
            double pardox_agg_std(HyperBlockManager* mgr, const char* col);

            // --- MySQL ---
            HyperBlockManager* pardox_read_mysql(const char* conn_str, const char* query);
            long long pardox_write_mysql(HyperBlockManager* mgr, const char* conn_str, const char* table, const char* mode, const char* conflict_cols_json);
            long long pardox_execute_mysql(const char* conn_str, const char* query);

            // --- SQL Server ---
            HyperBlockManager* pardox_read_sqlserver(const char* conn_str, const char* query);
            long long pardox_write_sqlserver(HyperBlockManager* mgr, const char* conn_str, const char* table, const char* mode, const char* conflict_cols_json);
            long long pardox_execute_sqlserver(const char* conn_str, const char* query);

            // --- MongoDB ---
            HyperBlockManager* pardox_read_mongodb(const char* conn_str, const char* db_dot_collection);
            long long pardox_write_mongodb(HyperBlockManager* mgr, const char* conn_str, const char* db_dot_collection, const char* mode);
            long long pardox_execute_mongodb(const char* conn_str, const char* database, const char* command_json);

            // --- Native Readers ---
            char* pardox_read_head_json(const char* path, size_t limit);
            double pardox_column_sum(const char* path, const char* col);

            // --- Observer v0.3.1: Native Universal Export ---
            char* pardox_to_json_records(HyperBlockManager* mgr);
            char* pardox_to_json_arrays(HyperBlockManager* mgr);

            // --- Observer v0.3.1: Vectorized Inspection (EDA) ---
            char* pardox_value_counts(HyperBlockManager* mgr, const char* col_name);
            char* pardox_unique(HyperBlockManager* mgr, const char* col_name);

            // --- Native Math Foundation (v0.3.1) ---
            HyperBlockManager* pardox_math_add(HyperBlockManager* mgr, const char* col_a, const char* col_b);
            HyperBlockManager* pardox_math_sub(HyperBlockManager* mgr, const char* col_a, const char* col_b);
            double pardox_math_stddev(HyperBlockManager* mgr, const char* col_name);
            HyperBlockManager* pardox_math_minmax(HyperBlockManager* mgr, const char* col_name);

            // --- Sort (v0.3.1) ---
            HyperBlockManager* pardox_sort_values(HyperBlockManager* mgr, const char* col_name, int descending);
            HyperBlockManager* pardox_gpu_sort(HyperBlockManager* mgr, const char* col_name);
        C_HEADER;

        try {
            self::$instance = PhpFFI::cdef($cHeader, $libPath);
        } catch (\Exception $e) {
            throw new RuntimeException("Fatal Error loading PardoX: " . $e->getMessage());
        }

        // Warmup handshake — mirrors pardox_init_engine() call in wrapper.py
        try {
            self::$instance->pardox_init_engine();
        } catch (\Throwable $e) {
            // Non-fatal: older builds may not export this symbol
        }

        return self::$instance;
    }
}
