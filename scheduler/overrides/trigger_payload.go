package overrides

import (
	"encoding/json"
	"fmt"
	"path/filepath"
	"strconv"
	"strings"

	"github.com/PCODE-pl/M2Energetic/scheduler/consts"
	"github.com/PCODE-pl/M2Energetic/scheduler/helper"
	"github.com/PCODE-pl/M2Energetic/scheduler/magento"
)

type RedisConnectionConfig struct {
	Addr     string
	Password string
	Database int
}

type SessionConnectionConfig struct {
	SaveHandler  string
	Addr         string
	Password     string
	Database     int
	SavePath     string
	CookieHeader string
}

type ParsedPayload struct {
	ScheduleName             string
	SchemaType               string
	FullActionName           string
	ContextOverrides         map[string]interface{}
	MySQLConnection          string
	TablePrefix              string
	RedisConnection          *RedisConnectionConfig
	RedisCachePrefix         string
	CacheHashAlgorithm       string
	SessionConnection        *SessionConnectionConfig
	WebsiteID                *int64
	WebsiteCode              string
	StoreID                  *int64
	StoreCode                string
	CurrentProductID         *int64
	ProductType              string
	IsGuest                  bool
	IsColdRequest            bool
	IsHyva                   bool
	IsTablesBlacklistEnabled bool
}

func normalizeScheduleName(name string) string {
	trimmed := strings.TrimSpace(name)
	if trimmed == "" {
		return ""
	}

	ext := filepath.Ext(trimmed)
	if ext != "" {
		trimmed = strings.TrimSuffix(trimmed, ext)
	}

	return trimmed
}

const (
	SchemaTypeMagento = "magento"
	SchemaTypeMageOS  = "mageos"
	SchemaTypeEE      = "ee"
	SchemaTypeB2B     = "b2b"
	SchemaTypeAuto    = "__auto__"
)

func NormalizeSchemaType(schemaType string) (string, error) {
	normalized := strings.ToLower(strings.TrimSpace(schemaType))
	switch normalized {
	case SchemaTypeMagento, SchemaTypeMageOS, SchemaTypeEE, SchemaTypeB2B, SchemaTypeAuto:
		return normalized, nil
	default:
		return "", fmt.Errorf("unsupported schema_type %q", schemaType)
	}
}

func payloadStringValue(values map[string]interface{}, key, label string, required bool) (string, error) {
	raw, ok := values[key]
	if !ok || raw == nil {
		if required {
			return "", fmt.Errorf("%s required", label)
		}
		return "", nil
	}

	value, ok := raw.(string)
	if !ok {
		return "", fmt.Errorf("%s must be a string", label)
	}
	if required && strings.TrimSpace(value) == "" {
		return "", fmt.Errorf("%s must not be empty", label)
	}

	return value, nil
}

func payloadIntValue(values map[string]interface{}, key, label string, required bool) (int, error) {
	raw, ok := values[key]
	if !ok || raw == nil {
		if required {
			return 0, fmt.Errorf("%s required", label)
		}
		return 0, nil
	}

	value, err := PayloadInt64Value(raw, label)
	if err != nil {
		return 0, err
	}

	return int(value), nil
}

func PayloadInt64Value(raw interface{}, label string) (int64, error) {
	switch value := raw.(type) {
	case float64:
		parsed := int64(value)
		if value != float64(parsed) {
			return 0, fmt.Errorf("%s must be an integer", label)
		}
		return parsed, nil
	case int:
		return int64(value), nil
	case int64:
		return value, nil
	case string:
		parsed, err := strconv.ParseInt(strings.TrimSpace(value), 10, 64)
		if err != nil {
			return 0, fmt.Errorf("%s must be an integer", label)
		}
		return parsed, nil
	default:
		return 0, fmt.Errorf("%s must be an integer", label)
	}
}

func payloadCookieHeader(raw map[string]interface{}) (string, error) {
	for _, key := range []string{"cookie_header", "CookieHeader", "http_cookie"} {
		valueRaw, ok := raw[key]
		if !ok {
			continue
		}
		delete(raw, key)

		value, ok := valueRaw.(string)
		if !ok {
			return "", fmt.Errorf("%s must be a string", key)
		}

		return value, nil
	}

	return "", nil
}

func isSupportedFullActionName(fullActionName string) bool {
	for _, supportedFullActionName := range consts.SupportedFullActionNames {
		if fullActionName == supportedFullActionName {
			return true
		}
	}

	return false
}

func ParsePayload(payload string) (ParsedPayload, error) {
	result := ParsedPayload{CacheHashAlgorithm: helper.CacheHashAlgorithmMD5}
	payload = strings.TrimSpace(payload)
	if payload == "" {
		return result, fmt.Errorf("payload required")
	}

	var raw map[string]interface{}
	if err := json.Unmarshal([]byte(payload), &raw); err != nil {
		return result, fmt.Errorf("invalid override JSON: %w", err)
	}

	// session_id - required, string
	sessionIdRaw, ok := raw["session_id"]
	if !ok {
		return result, fmt.Errorf("session_id required in payload")
	}
	if _, ok := sessionIdRaw.(string); !ok {
		return result, fmt.Errorf("session_id must be a string")
	}

	// schedule_name - required, string
	scheduleNameRaw, ok := raw["schedule_name"]
	if !ok {
		return result, fmt.Errorf("schedule required in payload")
	}
	scheduleName, ok := scheduleNameRaw.(string)
	if !ok {
		return result, fmt.Errorf("schedule must be a string")
	}
	normalizedScheduleName := normalizeScheduleName(scheduleName)
	if normalizedScheduleName == "" {
		return result, fmt.Errorf("schedule required in payload")
	}
	result.ScheduleName = normalizedScheduleName
	delete(raw, "schedule_name")

	// mysql_connection - required
	mysqlConnectionRaw, ok := raw["mysql_connection"]
	if !ok {
		return result, fmt.Errorf("mysql_connection required in payload")
	}
	mysqlConnection, ok := mysqlConnectionRaw.(string)
	if !ok {
		return result, fmt.Errorf("mysql_connection must be a string")
	}
	mysqlConnection = strings.TrimSpace(mysqlConnection)
	if mysqlConnection == "" {
		return result, fmt.Errorf("mysql_connection must not be empty")
	}
	result.MySQLConnection = mysqlConnection
	delete(raw, "mysql_connection")

	// table_prefix - required, string
	tablePrefixRaw, ok := raw["table_prefix"]
	if !ok {
		return result, fmt.Errorf("table_prefix required in payload")
	}
	tablePrefixValue, ok := tablePrefixRaw.(string)
	if !ok {
		return result, fmt.Errorf("table_prefix must be a string")
	}
	var err error
	result.TablePrefix, err = magento.NormalizeMagentoTablePrefix(tablePrefixValue)
	if err != nil {
		return result, err
	}
	delete(raw, "table_prefix")

	// schema_type - required, string
	schemaTypeRaw, ok := raw["schema_type"]
	if !ok {
		return result, fmt.Errorf("schema_type required in payload")
	}
	schemaTypeValue, ok := schemaTypeRaw.(string)
	if !ok {
		return result, fmt.Errorf("schema_type must be a string")
	}
	result.SchemaType, err = NormalizeSchemaType(schemaTypeValue)
	if err != nil {
		return result, err
	}
	delete(raw, "schema_type")

	// redis_connection - required
	redisConnectionRaw, ok := raw["redis_connection"]
	if !ok {
		return result, fmt.Errorf("redis_connection required in payload")
	}
	redisConnectionMap, ok := redisConnectionRaw.(map[string]interface{})
	if !ok {
		return result, fmt.Errorf("redis_connection must be an object")
	}
	addr, err := payloadStringValue(redisConnectionMap, "addr", "redis_connection.addr", true)
	if err != nil {
		return result, err
	}
	addr = strings.TrimSpace(addr)
	password, err := payloadStringValue(redisConnectionMap, "password", "redis_connection.password", false)
	if err != nil {
		return result, err
	}
	database, err := payloadIntValue(redisConnectionMap, "database", "redis_connection.database", true)
	if err != nil {
		return result, err
	}
	redisCachePrefix, err := payloadStringValue(redisConnectionMap, "prefix", "redis_connection.prefix", true)
	if err != nil {
		return result, err
	}
	result.RedisConnection = &RedisConnectionConfig{
		Addr:     addr,
		Password: password,
		Database: database,
	}
	result.RedisCachePrefix = redisCachePrefix
	delete(raw, "redis_connection")

	// cookie_header - required
	cookieHeader, err := payloadCookieHeader(raw)
	if err != nil {
		return result, err
	}

	// php_session_config - required
	phpSessionRaw, ok := raw["php_session_config"]
	if ok {
		phpSessionMap, ok := phpSessionRaw.(map[string]interface{})
		if !ok {
			return result, fmt.Errorf("php_session_config must be an object")
		}

		saveHandler, err := payloadStringValue(phpSessionMap, "save_handler", "php_session_config.save_handler", true)
		if err != nil {
			return result, err
		}

		switch saveHandler {
		case "redis":
			sessionAddr, err := payloadStringValue(phpSessionMap, "addr", "php_session_config.addr", true)
			if err != nil {
				return result, err
			}
			sessionPassword, err := payloadStringValue(phpSessionMap, "password", "php_session_config.password", false)
			if err != nil {
				return result, err
			}
			sessionDatabase, err := payloadIntValue(phpSessionMap, "database", "php_session_config.database", true)
			if err != nil {
				return result, err
			}
			result.SessionConnection = &SessionConnectionConfig{
				SaveHandler:  "redis",
				Addr:         strings.TrimSpace(sessionAddr),
				Password:     sessionPassword,
				Database:     sessionDatabase,
				CookieHeader: cookieHeader,
			}
		case "files":
			savePath, err := payloadStringValue(phpSessionMap, "save_path", "php_session_config.save_path", true)
			if err != nil {
				return result, err
			}
			result.SessionConnection = &SessionConnectionConfig{
				SaveHandler:  "files",
				SavePath:     strings.TrimSpace(savePath),
				CookieHeader: cookieHeader,
			}
		default:
			return result, fmt.Errorf("unsupported php_session_config.save_handler %q", saveHandler)
		}
		delete(raw, "php_session_config")
	}

	// website_id - required, int
	websiteIDRaw, ok := raw["website_id"]
	if !ok {
		return result, fmt.Errorf("website_id required in payload")
	}
	parsedWebsiteID, err := PayloadInt64Value(websiteIDRaw, "website_id")
	if err != nil {
		return result, err
	}
	if parsedWebsiteID < 0 {
		return result, fmt.Errorf("website_id must be greater than or equal to 0")
	}
	result.WebsiteID = &parsedWebsiteID
	delete(raw, "website_id")

	// website_code - required, string
	websiteCodeRaw, ok := raw["website_code"]
	if !ok {
		return result, fmt.Errorf("website_code required in payload")
	}
	websiteCodeValue, ok := websiteCodeRaw.(string)
	if !ok {
		return result, fmt.Errorf("website_code must be a string")
	}
	result.WebsiteCode = websiteCodeValue
	delete(raw, "website_code")

	// store_id - required, int
	storeIDRaw, ok := raw["store_id"]
	if !ok {
		return result, fmt.Errorf("store_id required in payload")
	}
	parsedStoreID, err := PayloadInt64Value(storeIDRaw, "store_id")
	if err != nil {
		return result, err
	}
	if parsedStoreID < 0 {
		return result, fmt.Errorf("store_id must be greater than or equal to 0")
	}
	result.StoreID = &parsedStoreID
	delete(raw, "store_id")

	// store_code - required, string
	storeCodeRaw, ok := raw["store_code"]
	if !ok {
		return result, fmt.Errorf("store_code required in payload")
	}
	storeCodeValue, ok := storeCodeRaw.(string)
	if !ok {
		return result, fmt.Errorf("store_code must be a string")
	}
	result.StoreCode = storeCodeValue
	delete(raw, "store_code")

	// full_action_name - required, string
	fullActionNameRaw, ok := raw["full_action_name"]
	if !ok {
		return result, fmt.Errorf("full_action_name required in payload")
	}
	fullActionNameValue, ok := fullActionNameRaw.(string)
	if !ok {
		return result, fmt.Errorf("full_action_name must be a string")
	}
	if !isSupportedFullActionName(fullActionNameValue) {
		return result, fmt.Errorf("unsupported full_action_name %q", fullActionNameValue)
	}
	result.FullActionName = fullActionNameValue
	delete(raw, "full_action_name")

	// current_product_id - optional, int
	currentProductIdRaw, ok := raw["current_product_id"]
	if ok {
		parsedCurrentProductID, err := PayloadInt64Value(currentProductIdRaw, "current_product_id")
		if err != nil {
			return result, err
		}
		if parsedCurrentProductID <= 0 {
			return result, fmt.Errorf("current_product_id must be greater than 0")
		}
		result.CurrentProductID = &parsedCurrentProductID
		delete(raw, "current_product_id")
	}

	// cache_hash_algorithm - required, string
	cacheHashAlgorithmRaw, ok := raw["cache_hash_algorithm"]
	if !ok {
		return result, fmt.Errorf("cache_hash_algorithm required in payload")
	}
	cacheHashAlgorithm, ok := cacheHashAlgorithmRaw.(string)
	if !ok {
		return result, fmt.Errorf("cache_hash_algorithm must be a string")
	}
	normalizedCacheHashAlgorithm, err := helper.NormalizeCacheHashAlgorithm(cacheHashAlgorithm)
	if err != nil {
		return result, err
	}
	result.CacheHashAlgorithm = normalizedCacheHashAlgorithm
	delete(raw, "cache_hash_algorithm")

	// is_cold_request - required, bool
	isColdRequestRaw, ok := raw["is_cold_request"]
	if !ok {
		return result, fmt.Errorf("is_cold_request required in payload")
	}
	isColdRequest, ok := isColdRequestRaw.(bool)
	if !ok {
		return result, fmt.Errorf("is_cold_request must be a boolean")
	}
	result.IsColdRequest = isColdRequest
	delete(raw, "is_cold_request")

	// is_tables_blacklist_enabled - required, bool
	isTablesBlacklistEnabledRaw, ok := raw["is_tables_blacklist_enabled"]
	if !ok {
		return result, fmt.Errorf("is_tables_blacklist_enabled required in payload")
	}
	isTablesBlacklistEnabled, ok := isTablesBlacklistEnabledRaw.(bool)
	if !ok {
		return result, fmt.Errorf("is_tables_blacklist_enabled must be a boolean")
	}
	result.IsTablesBlacklistEnabled = isTablesBlacklistEnabled
	delete(raw, "is_tables_blacklist_enabled")

	result.ContextOverrides = raw
	return result, nil
}
