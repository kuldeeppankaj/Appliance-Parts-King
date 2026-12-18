<?php 
class EncompassWpData {
    private $username;
    private $password;
    private $customer_number;
    private $customer_password;
    private $brandslist;
    private $search_url;
    private $modelpartlist;
    private $assemblies_url;
    private $assembliesdata_details_url;
    private $partsinfomation;

    public function __construct() {
        $this->username   = ENCOMPASS_USERNAME;
        $this->password   = ENCOMPASS_PASSWORD;
        $this->customer_number   = 307510;
        $this->customer_password = "King123!";
        $this->brandslist = API_ROOT_URL . '/restfulservice/brandList';
        $this->search_url = API_ROOT_URL . '/restfulservice/search';
        $this->modelpartlist   = API_ROOT_URL . '/restfulservice/modelPartList';
        $this->assemblies_url = API_ROOT_URL . '/restfulservice/explodedView/listAssemblies';
        $this->assembliesdata_details_url = API_ROOT_URL . '/restfulservice/explodedView/viewAssembly';
        $this->partsinfomation = API_ROOT_URL . '/restfulservice/partsInformation';
        
    }


    private function log_counter($function_name) {

        $logDir = dirname(__FILE__) . '/logs';
        $file   = $logDir . '/api_counter.log';

        if (!file_exists($logDir)) {
            mkdir($logDir, 0755, true);
        }

        // FULL backtrace (important)
        $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS);

        $callerFile = 'unknown_file';
        $callerLine = 'unknown_line';

        // Find first external caller
        foreach ($trace as $item) {
            if (isset($item['file']) && $item['file'] !== __FILE__) {
                $callerFile = $item['file'];
                $callerLine = $item['line'] ?? 'n/a';
                break;
            }
        }

        $callerKey = $callerFile . ':' . $callerLine;

        // Read old data safely
        $counts = [];
        if (file_exists($file)) {
            $json = file_get_contents($file);
            $counts = json_decode($json, true);
            if (!is_array($counts)) {
                $counts = [];
            }
        }

        // Init function block
        if (!isset($counts[$function_name])) {
            $counts[$function_name] = [
                'total'   => 0,
                'callers' => []
            ];
        }

        // Increment
        $counts[$function_name]['total']++;

        if (!isset($counts[$function_name]['callers'][$callerKey])) {
            $counts[$function_name]['callers'][$callerKey] = 1;
        } else {
            $counts[$function_name]['callers'][$callerKey]++;
        }

        // Atomic write (IMPORTANT)
        file_put_contents(
            $file,
            json_encode($counts, JSON_PRETTY_PRINT),
            LOCK_EX
        );
    }

    /**
     * Public function to get the brands
     */
    public function fetch_encompass_brands(){  

        $cache_dir  = __DIR__ . '/db';
        $cache_file = $cache_dir . '/brands.json';
        $cache_time = 12 * 3600; // 12 hours

        // Ensure cache directory exists
        if (!file_exists($cache_dir)) {
            mkdir($cache_dir, 0755, true);
        }

        // If cache exists & not expired → return cached data
        if (file_exists($cache_file)) {
            $file_modified_time = filemtime($cache_file);

            if ((time() - $file_modified_time) < $cache_time) {
                $cached_data = file_get_contents($cache_file);
                error_log('Brands loaded from CACHE (brands.json)');
                return json_decode($cached_data, true) ?? [];
            }
        }

        //  Cache missing or expired → call API
        try {
            
            $api_response = $this->api_request('JSON.MFG.LIST', [], $this->brandslist);
            $this->log_counter(__FUNCTION__);
            if (!empty($api_response['status']) &&
                $api_response['status']['errorCode'] == 100 &&
                $api_response['status']['errorMessage'] === 'success') {

                $brands = $api_response['data']['manufacturers'] ?? [];

                // Store fresh data in cache
                file_put_contents($cache_file, json_encode($brands));

                return $brands;
            } else {
                $error_msg = $api_response['status']['errorMessage'] ?? 'Unknown error';
                error_log('API Error fetching brands: ' . $error_msg);
            }

        } catch (Exception $e) {
            error_log('Exception fetching brands: ' . $e->getMessage());
        }

        return [];
    }

    /**
     * Public function to get data using search API
     */
    
    public function get_encompass_search_data($search_key, $nonce) {
        if (empty($nonce) || !wp_verify_nonce($nonce, 'searchapi_nonce')) {
            return [];
        }
        // Empty search = no API call
        if (empty($search_key)) {
            return null;
        }

        $search_key = sanitize_text_field($search_key);

        // Generate cache key
        $cache_key = 'encompass_search_' . md5(strtolower($search_key));

        // Cache path
        $cache_dir  = __DIR__ . '/db/encompass_search/';
        $cache_file = $cache_dir . $cache_key . '.json';

        $cache_lifetime = 12 * 3600; // 12 hours

        try {
            // Ensure cache directory exists
            if (!file_exists($cache_dir)) {
                wp_mkdir_p($cache_dir);
            }

            // Cache exists
            if (file_exists($cache_file)) {

                // If cache expired → delete it
                if ((time() - filemtime($cache_file)) >= $cache_lifetime) {
                    unlink($cache_file);
                } else {
                    // Cache valid → return cached data
                    $cached_data = file_get_contents($cache_file);
                    return json_decode($cached_data, true);
                }
            }

        } catch (\Exception $e) {
            // Cache read/delete issues should not block API
            error_log('Cache error: ' . $e->getMessage());
        }

        // ---------- API CALL (cache miss or expired) ----------

        $params = [
            'searchTerm' => $search_key
        ];

        $this->log_counter(__FUNCTION__);

        $api_data = $this->api_request(
            'JSON.SEARCH',
            $params,
            $this->search_url
        );

        // Save fresh API response to cache
        try {
            if (!empty($api_data)) {
                file_put_contents($cache_file, wp_json_encode($api_data));
            }
        } catch (\Exception $e) {
            error_log('Cache write error: ' . $e->getMessage());
        }

        return $api_data;
    }

    
    /**
     * Get model detail by ID (cached + API try-catch)
     */
    public function get_model_detail_bymodelId($model_id, $modelVariation, $nonce) {
        
        // ----------------------------
        // 1. Validate input
        // ----------------------------
        
        if (empty($nonce) || !wp_verify_nonce($nonce, 'model_detail_nonce')) {
            return [];
        }
        
        if (empty($model_id)) {
            return null;
        }
        $model_id = sanitize_text_field(trim((string) $model_id));

        // Normalize modelVariation
        $modelVariation = is_string($modelVariation) ? trim($modelVariation) : '';
        $modelVariation = sanitize_text_field($modelVariation);
        
        // Treat empty, '0', null as default
        if ($modelVariation === '' || $modelVariation === '0' || $modelVariation === null) {
            $modelVariationForApi = null; // send null to API
            $modelVariationForCache = 'default'; // cache key
        } else {
            $modelVariationForApi = $modelVariation;
            $modelVariationForCache = $modelVariation;
        }
        
        // ----------------------------
        // 2. Request-level cache (VERY IMPORTANT)
        // ----------------------------
        static $memory_cache = [];
        $memory_key = md5(strtolower($model_id . '|' . $modelVariationForCache));

        if (isset($memory_cache[$memory_key])) {
            return $memory_cache[$memory_key];
        }

        // ----------------------------
        // 3. File cache setup
        // ----------------------------
        $cache_dir  = __DIR__ . '/db/model-details/';
        $cache_file = $cache_dir . 'model_' . $memory_key . '.json';
        $cache_lifetime = 12 * 3600;

        if (!file_exists($cache_dir)) {
            wp_mkdir_p($cache_dir);
        }

        // ----------------------------
        // 4. Read from file cache
        // ----------------------------
        if (file_exists($cache_file)) {
            if ((time() - filemtime($cache_file)) < $cache_lifetime) {
                $cached = json_decode(file_get_contents($cache_file), true);
                if (!empty($cached)) {
                    $memory_cache[$memory_key] = $cached;
                    return $cached;
                }
            } else {
                @unlink($cache_file);
            }
        }

        // ----------------------------
        // 5. API CALL (only once)
        // ----------------------------
        $this->log_counter(__FUNCTION__);

        try {
            $payload = [
                'modelID'        => $model_id,
                'modelVariation' => $modelVariationForApi
            ];

            $result = $this->api_request(
                'JSON.MODEL.INFORMATION',
                $payload,
                $this->modelpartlist
            );
            
            // ----------------------------
            // 6. Save cache safely
            // ----------------------------
            if (!empty($result) && is_array($result)) {
                $tmp_file = $cache_file . '.tmp';
                file_put_contents($tmp_file, wp_json_encode($result));
                rename($tmp_file, $cache_file);

                $memory_cache[$memory_key] = $result;
                return $result;
            }

        } catch (Throwable $e) {
            error_log('Model API Error: ' . $e->getMessage());
        }

        // ----------------------------
        // 7. Fail-safe cache
        // ----------------------------
        $memory_cache[$memory_key] = [];

        return [];
    }

    public function get_model_exploded_brand_for_assemblylist_bymodelId($model_id) {  
              
        if (empty($model_id)) {
            return null;
        }
        $brandCode   = substr($model_id, 0, 3);
        $exploded_brnad_id_data = array(
            'modelID' => $model_id
        );        
        $this->log_counter(__FUNCTION__); 
        $modedetail = $this->api_request('JSON.MODEL.INFORMATION', $exploded_brnad_id_data, $this->modelpartlist); 

        if (is_string($modedetail)) {
            $modedetail = json_decode($modedetail, true);
        }

        

        if (!empty($modedetail['data']['explodedViewID'])) {
            $explodedView_id = $modedetail['data']['explodedViewID'];
            return [
                'brandCode'      => $brandCode,
                'explodedViewID' => $explodedView_id,
            ];
        }

        return null;
    }

    public function get_assemblylistviewby($brandCode, $explodedView_id)
    {
        if (empty($brandCode) || empty($explodedView_id)) {
            return null;
        }

        // ==============================
        // CACHE CONFIG
        // ==============================
        $cache_dir      = __DIR__ . '/db/assemblies/';
        $cache_lifetime = 12 * 3600; // 12 hours

        // Create cache directory if not exists
        if (!file_exists($cache_dir)) {
            wp_mkdir_p($cache_dir);
        }

        // ==============================
        // AUTO CLEAN EXPIRED CACHE FILES
        // (runs occasionally for performance)
        // ==============================
        if (mt_rand(1, 100) === 1) { // 1% chance
            foreach (glob($cache_dir . 'assembly_*.json') as $file) {
                if ((time() - filemtime($file)) > $cache_lifetime) {
                    @unlink($file);
                }
            }
        }

        // ==============================
        // UNIQUE CACHE FILE
        // ==============================
        $memory_key = md5($brandCode . '_' . $explodedView_id);
        $cache_file = $cache_dir . 'assembly_' . $memory_key . '.json';

        try {

            // ==============================
            // RETURN CACHE IF VALID
            // ==============================
            if (file_exists($cache_file)) {
                if ((time() - filemtime($cache_file)) < $cache_lifetime) {
                    $cached_data = file_get_contents($cache_file);
                    return json_decode($cached_data, true);
                } else {
                    // Expired → delete
                    @unlink($cache_file);
                }
            }

        } catch (\Exception $e) {
            error_log('Assembly cache error: ' . $e->getMessage());
        }

        // ==============================
        // API CALL (CACHE MISS)
        // ==============================
        $this->log_counter(__FUNCTION__);

        $response = $this->api_request(
            'JSON.MODEL.INFORMATION',
            [
                'mfgCode'  => sanitize_text_field($brandCode),
                'parentID' => sanitize_text_field($explodedView_id),
                'action'   => 'listAssemblies'
            ],
            $this->assemblies_url
        );

        // ==============================
        // SAVE CACHE
        // ==============================
        try {
            if (!empty($response['data'])) {
                file_put_contents(
                    $cache_file,
                    wp_json_encode($response['data'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)
                );
            }
        } catch (\Exception $e) {
            error_log('Assembly cache write error: ' . $e->getMessage());
        }

        return $response['data'] ?? null;
    }



    public function get_assembliesviewsdetails($brand_id, $explodedView_id, $assemblyId) {

        if (empty($brand_id) || empty($explodedView_id) || empty($assemblyId)) {
            return null;
        }

        try {

            // Sanitize inputs
            $brand_id        = sanitize_text_field($brand_id);
            $explodedView_id = sanitize_text_field($explodedView_id);
            $assemblyId      = sanitize_text_field($assemblyId);

            // Unique cache key
            $memory_key = md5($brand_id . '_' . $explodedView_id . '_' . $assemblyId);

            // Cache directory & file
            $cache_dir  = __DIR__ . '/db/assemblies-details/';
            $cache_file = $cache_dir . 'assembly_view_' . $memory_key . '.json';

            $cache_lifetime = 12 * 3600; // 12 hours

            // Create cache directory if not exists
            if (!file_exists($cache_dir)) {
                wp_mkdir_p($cache_dir);
            }

            /** ---------------------------
             * 1. RETURN CACHE IF VALID
             * -------------------------- */
            if (file_exists($cache_file)) {
                if ((time() - filemtime($cache_file)) < $cache_lifetime) {
                    $cached_data = file_get_contents($cache_file);
                    return json_decode($cached_data, true);
                } else {
                    // Expired cache → delete
                    unlink($cache_file);
                }
            }

        } catch (\Exception $e) {
            // Cache errors should not block API
            error_log('Assembly details cache error: ' . $e->getMessage());
        }

        /** ---------------------------
         * 2. API CALL (cache miss)
         * -------------------------- */
        $this->log_counter(__FUNCTION__);

        $response = $this->api_request(
            'JSON.MODEL.INFORMATION',
            [
                'mfgCode'    => $brand_id,
                'parentID'   => $explodedView_id,
                'assemblyID' => $assemblyId,
                'zoomLevel'  => 5,
                'action'     => 'viewAssembly'
            ],
            $this->assembliesdata_details_url
        );

        /** ---------------------------
         * 3. SAVE CACHE
         * -------------------------- */
        try {
            if (!empty($response['data'])) {
                file_put_contents(
                    $cache_file,
                    wp_json_encode($response['data'], JSON_PRETTY_PRINT)
                );
            }
        } catch (\Exception $e) {
            error_log('Assembly details cache write error: ' . $e->getMessage());
        }

        return $response['data'] ?? null;
    }


    public function get_part_details_from_assembly($brand_id, $explodedView_id, $assemblyId) {
          $this->log_counter(__FUNCTION__);
        $assembly = $this->get_assembliesviewsdetails($brand_id, $explodedView_id, $assemblyId);

        if (!$assembly || empty($assembly[0]['Parts'])) {
            return null; 
        }

        $parts = $assembly[0]['Parts'];

        $part_details = [];
        foreach ($parts as $part) {
            $sku = $part['Sku'] ?? '';
            $basePN = $part['PartId'] ?? '';
            if ($sku) {
                $info = $this->get_enccompass_part_info($basePN,$brand_id, $sku);

                $part_details[] = [
                    'Sku'        => $sku,
                    'Description'=> $part['Description'] ?? '',
                    'Info'       => $info 
                ];
            }
        }
        
        return $part_details;
    }

    public function get_enccompass_part_info($basePN, $brand_id, $part_number, $partnonce) {

        if (empty($partnonce) || !wp_verify_nonce($partnonce, 'part_detail_nonce')) {
            return [];
        }    

        if (empty($brand_id) || empty($part_number)) {
            return null;
        }


        try {

            // Create unique memory key
            $memory_key = md5($basePN . '_' . $brand_id . '_' . $part_number);

            // Cache directory & file
            $cache_dir  = __DIR__ . '/db/partsinformation/';
            $cache_file = $cache_dir . 'part_' . $memory_key . '.json';
            $cache_lifetime = 12 * 3600; // 12 hours

            // Create cache directory if not exists
            if (!file_exists($cache_dir)) {
                wp_mkdir_p($cache_dir);
            }

            /** ---------------------------
             * 1. RETURN CACHE IF VALID
             * -------------------------- */
            if (file_exists($cache_file)) {
                $file_time = filemtime($cache_file);

                if ((time() - $file_time) < $cache_lifetime) {
                    $cached_data = file_get_contents($cache_file);
                    return json_decode($cached_data, true);
                }
            }

            /** ---------------------------
             * 2. CACHE MISS → API CALL
             * -------------------------- */
            $this->log_counter(__FUNCTION__);

            $response = $this->api_request(
                'JSON.ITEM.INFORMATION',
                [
                    'basePN'           => sanitize_text_field($basePN),
                    'searchMfgCode'    => sanitize_text_field($brand_id),
                    'searchPartNumber' => sanitize_text_field($part_number)
                ],
                $this->partsinfomation
            );

            if (empty($response) || !isset($response['data'])) {
                throw new Exception('Invalid API response');
            }

            /** ---------------------------
             * 3. SAVE CACHE FILE
             * -------------------------- */
            file_put_contents(
                $cache_file,
                wp_json_encode($response['data'], JSON_PRETTY_PRINT)
            );

            return $response['data'];

        } catch (Exception $e) {

            // Optional logging
            error_log(
                'Enccompass File Cache Error: ' . $e->getMessage() .
                ' | BasePN: ' . $basePN .
                ' | Brand: ' . $brand_id .
                ' | Part: ' . $part_number
            );

            return null;
        }
    }

    /**
     * Middleware to get final part details, including subPart if main part out of stock
     */
    public function get_final_part_details($basePN, $mfgCode, $partNumber, $partnonce) {

        // 1. Get main part info
        $mainPartData = $this->get_enccompass_part_info($basePN, $mfgCode, $partNumber, $partnonce);
        $part = $mainPartData['parts'][0] ?? [];

        // 2. If main part has availability > 0, return it regardless of subPart
        $availability = $part['availability'] ?? 0;
        if (!empty($availability) && (int)$availability > 0) {
            return $part;
        }

        // 3. Check for subPart only if main part is out of stock
        $subPartFull = $part['subPart'] ?? '';
        if (empty($subPartFull)) {
            // No subPart, return main part (even if out of stock)
            return $part;
        }

        // 4. Extract brand code and sub part number
        $subMfgCode = substr($subPartFull, 0, 3);
        $subPartNumber = substr($subPartFull, 3);

        // 5. Search API using subPart number (optional if needed)
        $searchResponse = $this->get_encompass_search_data($subPartNumber, $partnonce);
        if (!empty($searchResponse['data']['parts'][0])) {
            $subBasePN = $searchResponse['data']['parts'][0]['basePN'] ?? '';
        } else {
            $subBasePN = ''; // fallback
        }

        // 6. Get part info for the subPart
        $subPartData = $this->get_enccompass_part_info($subBasePN, $subMfgCode, $subPartNumber, $partnonce);
        $subPart = $subPartData['parts'][0] ?? [];

        // 7. Return subPart if found, else main part
        return !empty($subPart) ? $subPart : $part;
    }

    /**
     * Get real-time stock for a part (NO CACHE)
     */

    public function get_enccompass_part_stock_live($basePN, $brand_id, $part_number) {

        if (empty($brand_id) || empty($part_number)) {
            return 0;
        }

        try {

            $this->log_counter(__FUNCTION__);

            $response = $this->api_request(
                'JSON.ITEM.INFORMATION',
                [
                    'basePN'           => sanitize_text_field($basePN),
                    'searchMfgCode'    => sanitize_text_field($brand_id),
                    'searchPartNumber' => sanitize_text_field($part_number),
                ],
                $this->partsinfomation
            );

            if (empty($response['data']['parts'][0])) {
                return 0;
            }

            $part = $response['data']['parts'][0];

            //  Adjust key if API differs
            return isset($part['availability'])
                ? (int) $part['availability']
                : 0;

        } catch (Exception $e) {
            error_log('LIVE STOCK ERROR: ' . $e->getMessage());
            return 0;
        }
    }


    private function api_request($program_name, $data, $url) {

        static $request_cache = [];

        // Unique key per API call
        $cache_key = md5($program_name . '|' . wp_json_encode($data) . '|' . $url);

        // Return from memory if already called in this request
        if (isset($request_cache[$cache_key])) {
            return $request_cache[$cache_key];
        }

        $body = wp_json_encode([
            'settings' => [
                'jsonUser'          => $this->username,
                'jsonPassword'      => $this->password,                
                "customerNumber"    => $this->customer_number,
                "customerPassword"  => $this->customer_password,
                'programName'  => $program_name
            ],
            'data' => $data
        ]);

        $response = wp_remote_post($url, [
            'headers' => ['Content-Type' => 'application/json'],
            'body'    => $body,
            'timeout' => 60 
        ]);

        if (is_wp_error($response)) {
            error_log("API error ($program_name): " . $response->get_error_message());
            $request_cache[$cache_key] = [];
            return [];
        }

        $result = json_decode(wp_remote_retrieve_body($response), true);

        // Save in request cache
        $request_cache[$cache_key] = $result;

        return $result;
    }

}