<?php
/**
 * @package MSCE
 */

namespace MSCE\Database;

defined( 'ABSPATH' ) || exit;

final class Schema {

    /** Logical table keys → unprefixed names. */
    const TABLES = [
        'parts',
        'import_logs',
        'api_logs',
        'failed_records',
        'sync_queue',
        'inventory_logs',
        'inventory_cache',
        'shipping_methods',
        'order_logs',
        'zoho_logs',
        'cat_categories',
        'cat_brands',
        'cat_products',
        'cat_product_category',
        'part_meta',
    ];

    /**
     * Tables that existed in older versions and must be dropped during upgrade.
     *  - inventory / prices : superseded by `parts` in 1.0
     *  - products           : never populated; product staging is the `parts` table
     *  - order_logs         : reserved for an order-sync module that was never built
     *  - product_image_logs : only used by the slow WooSync image-download path,
     *                         removed when we switched to CDN-URL rendering
     *  - brand_logs / category_logs : written by the WooCommerce brand / category sync, removed with
     *                         the custom catalogue (the catalogue tables replace them)
     */
    const DEPRECATED_TABLES = [ 'inventory', 'prices', 'products', 'order_logs', 'product_image_logs', 'brand_logs', 'category_logs' ];

    public static function table_name( $key ) {
        global $wpdb;
        return $wpdb->prefix . MSCE_TABLE_PREFIX . $key;
    }

    /**
     * dbDelta-compatible CREATE TABLE statements.
     *
     * @return array<string,string>
     */
    public static function definitions() {
        global $wpdb;
        $p       = $wpdb->prefix . MSCE_TABLE_PREFIX;
        $collate = $wpdb->get_charset_collate();

        return [
            'parts' => "CREATE TABLE {$p}parts (
                id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                `part` VARCHAR(100) NOT NULL,
                `make` VARCHAR(150) DEFAULT NULL,
                `alternate_make` VARCHAR(150) DEFAULT NULL,
                `alternate_part` VARCHAR(100) DEFAULT NULL,
                `onhand` INT(11) DEFAULT NULL,
                `description` TEXT NULL,
                `list` DECIMAL(15,4) DEFAULT NULL,
                `price` DECIMAL(15,4) DEFAULT NULL,
                `uom` VARCHAR(50) DEFAULT NULL,
                `uom_qty` VARCHAR(50) DEFAULT NULL,
                `url` VARCHAR(500) DEFAULT NULL,
                `in_stock` VARCHAR(10) DEFAULT NULL,
                `vertical` VARCHAR(150) DEFAULT NULL,
                `category` VARCHAR(150) DEFAULT NULL,
                `subcategory` VARCHAR(150) DEFAULT NULL,
                `shipmode` VARCHAR(50) DEFAULT NULL,
                `returnable` VARCHAR(10) DEFAULT NULL,
                `hazmat` VARCHAR(10) DEFAULT NULL,
                `oversize` VARCHAR(10) DEFAULT NULL,
                supplier_id VARCHAR(64) DEFAULT NULL,
                source_file VARCHAR(255) DEFAULT NULL,
                woo_product_id BIGINT(20) UNSIGNED DEFAULT NULL,
                last_synced_at DATETIME DEFAULT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY  (id),
                UNIQUE KEY uk_part (`part`),
                KEY idx_make (`make`),
                KEY idx_vertical (`vertical`),
                KEY idx_category (`category`),
                KEY idx_supplier (supplier_id),
                KEY idx_synced (last_synced_at),
                KEY idx_woo_product (woo_product_id)
            ) {$collate};",

            'import_logs' => "CREATE TABLE {$p}import_logs (
                id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                import_uid CHAR(36) NOT NULL,
                import_type VARCHAR(50) NOT NULL,
                source VARCHAR(100) DEFAULT NULL,
                file_name VARCHAR(255) DEFAULT NULL,
                file_size BIGINT(20) DEFAULT NULL,
                total_records INT(11) NOT NULL DEFAULT 0,
                processed_records INT(11) NOT NULL DEFAULT 0,
                created_records INT(11) NOT NULL DEFAULT 0,
                updated_records INT(11) NOT NULL DEFAULT 0,
                skipped_records INT(11) NOT NULL DEFAULT 0,
                failed_records INT(11) NOT NULL DEFAULT 0,
                status VARCHAR(20) NOT NULL DEFAULT 'queued',
                started_by BIGINT(20) UNSIGNED DEFAULT NULL,
                started_at DATETIME DEFAULT NULL,
                completed_at DATETIME DEFAULT NULL,
                duration_ms INT(11) DEFAULT NULL,
                error_summary TEXT NULL,
                meta LONGTEXT NULL,
                PRIMARY KEY  (id),
                UNIQUE KEY uk_import_uid (import_uid),
                KEY idx_type_status (import_type, status),
                KEY idx_started (started_at),
                KEY idx_status (status)
            ) {$collate};",

            'api_logs' => "CREATE TABLE {$p}api_logs (
                id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                request_uid CHAR(36) DEFAULT NULL,
                endpoint VARCHAR(255) NOT NULL,
                method VARCHAR(10) NOT NULL DEFAULT 'GET',
                request_headers LONGTEXT NULL,
                request_payload LONGTEXT NULL,
                response_code SMALLINT(5) UNSIGNED DEFAULT NULL,
                response_payload LONGTEXT NULL,
                duration_ms INT(11) DEFAULT NULL,
                error_message TEXT NULL,
                context VARCHAR(100) DEFAULT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY  (id),
                KEY idx_endpoint (endpoint(150)),
                KEY idx_response (response_code),
                KEY idx_context (context),
                KEY idx_created (created_at)
            ) {$collate};",

            'failed_records' => "CREATE TABLE {$p}failed_records (
                id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                import_uid CHAR(36) DEFAULT NULL,
                record_type VARCHAR(50) NOT NULL,
                source_identifier VARCHAR(150) DEFAULT NULL,
                record_data LONGTEXT NULL,
                error_code VARCHAR(50) DEFAULT NULL,
                error_message TEXT NULL,
                retry_count SMALLINT(5) UNSIGNED NOT NULL DEFAULT 0,
                status VARCHAR(20) NOT NULL DEFAULT 'failed',
                resolved_at DATETIME DEFAULT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY  (id),
                KEY idx_import_uid (import_uid),
                KEY idx_type_status (record_type, status),
                KEY idx_source (source_identifier),
                KEY idx_created (created_at)
            ) {$collate};",

            'sync_queue' => "CREATE TABLE {$p}sync_queue (
                id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                task_type VARCHAR(50) NOT NULL,
                task_group VARCHAR(50) DEFAULT NULL,
                reference_key VARCHAR(150) DEFAULT NULL,
                payload LONGTEXT NULL,
                priority TINYINT(3) UNSIGNED NOT NULL DEFAULT 10,
                status VARCHAR(20) NOT NULL DEFAULT 'pending',
                attempts SMALLINT(5) UNSIGNED NOT NULL DEFAULT 0,
                max_attempts SMALLINT(5) UNSIGNED NOT NULL DEFAULT 3,
                available_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                locked_at DATETIME DEFAULT NULL,
                locked_by VARCHAR(64) DEFAULT NULL,
                processed_at DATETIME DEFAULT NULL,
                last_error TEXT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY  (id),
                KEY idx_dispatch (status, priority, available_at),
                KEY idx_task_type (task_type, status),
                KEY idx_group (task_group),
                KEY idx_reference (reference_key)
            ) {$collate};",

            'inventory_cache' => "CREATE TABLE {$p}inventory_cache (
                id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                part_number VARCHAR(100) NOT NULL,
                make VARCHAR(150) NOT NULL DEFAULT '',
                description TEXT NULL,
                total_warehouse_qty INT(11) NOT NULL DEFAULT 0,
                is_discontinued TINYINT(1) NOT NULL DEFAULT 0,
                is_drop_ship_only TINYINT(1) NOT NULL DEFAULT 0,
                is_hazmat TINYINT(1) NOT NULL DEFAULT 0,
                is_oversize TINYINT(1) NOT NULL DEFAULT 0,
                is_refrigerant TINYINT(1) NOT NULL DEFAULT 0,
                is_ltl_only TINYINT(1) NOT NULL DEFAULT 0,
                price DECIMAL(15,4) DEFAULT NULL,
                dealer_price DECIMAL(15,4) DEFAULT NULL,
                list_price DECIMAL(15,4) DEFAULT NULL,
                retail_price DECIMAL(15,4) DEFAULT NULL,
                core_cost DECIMAL(15,4) DEFAULT NULL,
                length DECIMAL(15,4) DEFAULT NULL,
                width DECIMAL(15,4) DEFAULT NULL,
                height DECIMAL(15,4) DEFAULT NULL,
                weight DECIMAL(15,4) DEFAULT NULL,
                api_response_json LONGTEXT NULL,
                last_synced DATETIME NOT NULL,
                expires_at DATETIME NOT NULL,
                PRIMARY KEY  (id),
                UNIQUE KEY uk_part_make (part_number, make),
                KEY idx_part (part_number),
                KEY idx_expires (expires_at),
                KEY idx_discontinued (is_discontinued)
            ) {$collate};",

            'shipping_methods' => "CREATE TABLE {$p}shipping_methods (
                id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                method_id INT(11) NOT NULL,
                carrier VARCHAR(64) NOT NULL DEFAULT '',
                service_name VARCHAR(255) NOT NULL DEFAULT '',
                service_code VARCHAR(64) NOT NULL DEFAULT '',
                enabled TINYINT(1) NOT NULL DEFAULT 0,
                display_order INT(11) NOT NULL DEFAULT 0,
                raw_response_json LONGTEXT NULL,
                last_synced DATETIME NOT NULL,
                PRIMARY KEY  (id),
                UNIQUE KEY uk_method_id (method_id),
                KEY idx_enabled (enabled),
                KEY idx_carrier (carrier)
            ) {$collate};",

            'zoho_logs' => "CREATE TABLE {$p}zoho_logs (
                id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                entity_type VARCHAR(32) NOT NULL,
                wc_id BIGINT(20) UNSIGNED DEFAULT NULL,
                zoho_id VARCHAR(64) DEFAULT NULL,
                action VARCHAR(32) NOT NULL,
                status VARCHAR(20) NOT NULL,
                request_payload LONGTEXT NULL,
                response_payload LONGTEXT NULL,
                error_message TEXT NULL,
                duration_ms INT(11) DEFAULT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY  (id),
                KEY idx_entity (entity_type, wc_id),
                KEY idx_zoho (zoho_id),
                KEY idx_status (status, created_at),
                KEY idx_created (created_at)
            ) {$collate};",

            'order_logs' => "CREATE TABLE {$p}order_logs (
                id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                wc_order_id BIGINT(20) UNSIGNED DEFAULT NULL,
                session_key VARCHAR(64) DEFAULT NULL,
                customer_id BIGINT(20) UNSIGNED DEFAULT NULL,
                step VARCHAR(32) NOT NULL,
                status VARCHAR(20) NOT NULL,
                msupply_cart_id BIGINT(20) DEFAULT NULL,
                msupply_order_number VARCHAR(64) DEFAULT NULL,
                transaction_id VARCHAR(64) DEFAULT NULL,
                request_payload LONGTEXT NULL,
                response_payload LONGTEXT NULL,
                error_message TEXT NULL,
                duration_ms INT(11) DEFAULT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY  (id),
                KEY idx_wc_order (wc_order_id),
                KEY idx_session (session_key),
                KEY idx_step_status (step, status),
                KEY idx_cart (msupply_cart_id),
                KEY idx_order_num (msupply_order_number),
                KEY idx_created (created_at)
            ) {$collate};",

            'inventory_logs' => "CREATE TABLE {$p}inventory_logs (
                id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                order_id BIGINT(20) UNSIGNED DEFAULT NULL,
                customer_id BIGINT(20) UNSIGNED DEFAULT NULL,
                session_id VARCHAR(64) DEFAULT NULL,
                context VARCHAR(50) NOT NULL DEFAULT 'checkout',
                product_sku VARCHAR(100) NOT NULL,
                product_part VARCHAR(100) DEFAULT NULL,
                product_make VARCHAR(150) DEFAULT NULL,
                requested_qty INT(11) NOT NULL DEFAULT 0,
                supplier_qty INT(11) DEFAULT NULL,
                validation_result VARCHAR(20) NOT NULL DEFAULT 'pass',
                api_response_ms INT(11) DEFAULT NULL,
                cache_hit TINYINT(1) NOT NULL DEFAULT 0,
                error_message TEXT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY  (id),
                KEY idx_order (order_id),
                KEY idx_session (session_id),
                KEY idx_sku (product_sku),
                KEY idx_result (validation_result),
                KEY idx_context (context),
                KEY idx_created (created_at)
            ) {$collate};",

            // ---- Catalogue read tables (built from msce_parts; the storefront reads these,
            // never WooCommerce posts/postmeta). Rebuildable at any time.
            'cat_categories' => "CREATE TABLE {$p}cat_categories (
                id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                parent_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
                slug VARCHAR(191) NOT NULL,
                name VARCHAR(191) NOT NULL,
                path VARCHAR(400) NOT NULL,
                depth TINYINT(3) UNSIGNED NOT NULL DEFAULT 0,
                product_count INT(10) UNSIGNED NOT NULL DEFAULT 0,
                sort_order INT(11) NOT NULL DEFAULT 0,
                updated_at DATETIME DEFAULT NULL,
                PRIMARY KEY  (id),
                UNIQUE KEY uk_slug (slug),
                KEY idx_parent (parent_id)
            ) {$collate};",

            'cat_brands' => "CREATE TABLE {$p}cat_brands (
                id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
                slug VARCHAR(191) NOT NULL,
                name VARCHAR(191) NOT NULL,
                logo_url VARCHAR(500) NOT NULL DEFAULT '',
                product_count INT(10) UNSIGNED NOT NULL DEFAULT 0,
                updated_at DATETIME DEFAULT NULL,
                PRIMARY KEY  (id),
                UNIQUE KEY uk_slug (slug),
                KEY idx_name (name)
            ) {$collate};",

            'cat_products' => "CREATE TABLE {$p}cat_products (
                id BIGINT(20) UNSIGNED NOT NULL,
                sku VARCHAR(100) NOT NULL,
                slug VARCHAR(191) NOT NULL,
                title VARCHAR(255) NOT NULL,
                title_key VARCHAR(60) NOT NULL DEFAULT '',
                make VARCHAR(150) NOT NULL DEFAULT '',
                brand_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
                category_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
                regular_price DECIMAL(15,4) DEFAULT NULL,
                cost_price DECIMAL(15,4) DEFAULT NULL,
                onhand INT(11) DEFAULT NULL,
                stock_status VARCHAR(12) NOT NULL DEFAULT 'instock',
                stock_bucket TINYINT(3) UNSIGNED NOT NULL DEFAULT 0,
                image_url VARCHAR(500) NOT NULL DEFAULT '',
                status VARCHAR(20) NOT NULL DEFAULT 'publish',
                built_at DATETIME NOT NULL,
                build_id INT(10) UNSIGNED NOT NULL DEFAULT 0,
                PRIMARY KEY  (id),
                UNIQUE KEY uk_slug (slug),
                KEY idx_sku (sku),
                KEY idx_category (category_id),
                KEY idx_list (stock_bucket, title_key, id),
                KEY idx_price (regular_price, id),
                KEY idx_brand_list (brand_id, stock_bucket, title_key, id),
                KEY idx_brand_price (brand_id, regular_price, id)
            ) {$collate};",

            'cat_product_category' => "CREATE TABLE {$p}cat_product_category (
                category_id BIGINT(20) UNSIGNED NOT NULL,
                product_id BIGINT(20) UNSIGNED NOT NULL,
                is_primary TINYINT(1) NOT NULL DEFAULT 0,
                stock_bucket TINYINT(3) UNSIGNED NOT NULL DEFAULT 0,
                title_key VARCHAR(60) NOT NULL DEFAULT '',
                price DECIMAL(15,4) DEFAULT NULL,
                PRIMARY KEY  (category_id, product_id),
                KEY idx_product (product_id),
                KEY idx_cat_list (category_id, stock_bucket, title_key, product_id),
                KEY idx_cat_price (category_id, price, product_id)
            ) {$collate};",

            // Small per-part key/value store that survives catalogue rebuilds (e.g. the Zoho product id
            // of a part that was ordered). The catalogue tables are rebuilt with REPLACE and must not hold it.
            'part_meta' => "CREATE TABLE {$p}part_meta (
                part_id BIGINT(20) UNSIGNED NOT NULL,
                meta_key VARCHAR(64) NOT NULL,
                meta_value TEXT NULL,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY  (part_id, meta_key)
            ) {$collate};",
        ];
    }
}
