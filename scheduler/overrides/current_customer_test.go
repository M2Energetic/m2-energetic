package overrides

import (
	"bytes"
	"compress/zlib"
	"context"
	"database/sql/driver"
	"fmt"
	"path/filepath"
	"reflect"
	"strings"
	"testing"

	schedulerdb "github.com/PCODE-pl/M2Energetic/scheduler/db"
	"github.com/PCODE-pl/M2Energetic/scheduler/helper"
	"github.com/PCODE-pl/M2Energetic/scheduler/magento"
)

func TestCurrentCustomerDataFromSessionBytes(t *testing.T) {
	sessionData := []byte(
		`_session_validator_data|a:0:{}` +
			`customer_cz|a:2:{s:11:"customer_id";i:123;s:17:"customer_group_id";i:4;}` +
			`message|O:36:"Magento\Framework\Message\Collection":2:{s:11:"` + "\x00" + `*` + "\x00" + `messages";a:0:{}s:19:"` + "\x00" + `*` + "\x00" + `lastAddedMessage";N;}`,
	)

	result, err := currentCustomerDataFromSessionBytes(sessionData, CurrentCustomerProviderInput{
		WebsiteCode: "cz",
	}, nil)
	if err != nil {
		t.Fatalf("unexpected error: %v", err)
	}

	if result.EntityID == nil || *result.EntityID != 123 {
		t.Fatalf("unexpected customer id: %v", result.EntityID)
	}
	if result.CustomerGroupID == nil || *result.CustomerGroupID != 4 {
		t.Fatalf("unexpected customer group id: %v", result.CustomerGroupID)
	}
}

func TestParsePHPSessionValuesAllowsTrailingWhitespace(t *testing.T) {
	values, err := magento.ParsePHPSessionValues([]byte(`customer_cz|a:0:{}` + "\n\t\r "))
	if err != nil {
		t.Fatalf("unexpected error: %v", err)
	}

	if _, ok := values["customer_cz"]; !ok {
		t.Fatalf("expected customer_cz session namespace, got %#v", values)
	}
}

func TestCurrentCustomerDataFromSessionBytesLoadsCustomerEmailFromDB(t *testing.T) {
	db, _ := helper.OpenQuerySequenceTestDB(t, []helper.QuerySequenceTestQuery{
		{
			Query:   currentCustomerDBQuery("mage_"),
			Args:    []driver.Value{int64(123)},
			Columns: []string{"group_id", "email"},
			Rows: [][]driver.Value{
				{int64(7), "customer@example.com"},
			},
		},
	})
	defer db.Close()

	sessionData := []byte(`customer_cz|a:1:{s:11:"customer_id";i:123;}`)

	result, err := currentCustomerDataFromSessionBytes(sessionData, CurrentCustomerProviderInput{
		WebsiteCode: "cz",
		TablePrefix: "mage_",
	}, db)
	if err != nil {
		t.Fatalf("unexpected error: %v", err)
	}

	if result.EntityID == nil || *result.EntityID != 123 {
		t.Fatalf("unexpected customer id: %v", result.EntityID)
	}
	if result.CustomerGroupID == nil || *result.CustomerGroupID != 7 {
		t.Fatalf("unexpected customer group id: %v", result.CustomerGroupID)
	}
	if result.Email == nil || *result.Email != "customer@example.com" {
		t.Fatalf("unexpected customer email: %v", result.Email)
	}
}

func currentCustomerDBQuery(tablePrefix string) string {
	customerEntityTable := fmt.Sprintf("`%scustomer_entity`", tablePrefix)

	return schedulerdb.OneLineSQL(fmt.Sprintf(
		`
			SELECT group_id, email
			FROM %s
			WHERE entity_id = ?
			-- initiator: M2Energetic scheduler
		`,
		customerEntityTable,
	))
}

func TestCurrentCustomerDataToOverridesIncludesEmail(t *testing.T) {
	customerID := int64(123)
	customerGroupID := int64(7)
	customerEmail := "customer@example.com"

	overrides := (CurrentCustomerData{
		EntityID:        &customerID,
		CustomerGroupID: &customerGroupID,
		Email:           &customerEmail,
	}).ToOverrides()

	if overrides["any.current_customer_id"] != int64(123) {
		t.Fatalf("unexpected customer id override: %#v", overrides["any.current_customer_id"])
	}
	if overrides["any.current_customer_group_id"] != int64(7) {
		t.Fatalf("unexpected customer group id override: %#v", overrides["any.current_customer_group_id"])
	}
	if overrides["any.current_customer_email"] != "customer@example.com" {
		t.Fatalf("unexpected customer email override: %#v", overrides["any.current_customer_email"])
	}
}

func TestCurrentCustomerDataFromSessionBytesReturnsAnonymousWhenLoggedOut(t *testing.T) {
	sessionData := []byte(`customer_cz|a:0:{}`)

	result, err := currentCustomerDataFromSessionBytes(sessionData, CurrentCustomerProviderInput{
		WebsiteCode: "cz",
	}, nil)
	if err != nil {
		t.Fatalf("unexpected error: %v", err)
	}

	if result.EntityID != nil || result.CustomerGroupID != nil {
		t.Fatalf("expected anonymous customer, got %+v", result)
	}
}

func TestCurrentCustomerDataFromSessionBytesReturnsAnonymousWhenCustomerIsEmulated(t *testing.T) {
	sessionData := []byte(`customer_cz|a:3:{s:11:"customer_id";i:123;s:17:"customer_group_id";i:4;s:20:"is_customer_emulated";b:1;}`)

	result, err := currentCustomerDataFromSessionBytes(sessionData, CurrentCustomerProviderInput{
		WebsiteCode: "cz",
	}, nil)
	if err != nil {
		t.Fatalf("unexpected error: %v", err)
	}

	if result.EntityID != nil || result.CustomerGroupID != nil {
		t.Fatalf("expected anonymous customer, got %+v", result)
	}
}

func TestDecodeMagentoSessionDataGzipPrefix(t *testing.T) {
	var compressed bytes.Buffer
	writer := zlib.NewWriter(&compressed)
	if _, err := writer.Write([]byte(`customer_cz|a:0:{}`)); err != nil {
		t.Fatalf("failed to write compressed data: %v", err)
	}
	if err := writer.Close(); err != nil {
		t.Fatalf("failed to close compressed writer: %v", err)
	}

	encoded := append([]byte(":gz:"), compressed.Bytes()...)
	decoded, err := decodeMagentoRedisSessionData(encoded)
	if err != nil {
		t.Fatalf("unexpected error: %v", err)
	}

	if string(decoded) != `customer_cz|a:0:{}` {
		t.Fatalf("unexpected decoded data: %q", decoded)
	}
}

func TestSessionIDFromCookieHeader(t *testing.T) {
	sessionID := sessionIDFromCookieHeader("store=cz; PHPSESSID=abc1234567890def; private_content_version=1", "")
	if sessionID != "abc1234567890def" {
		t.Fatalf("unexpected session id: %q", sessionID)
	}
}

func TestParsePayloadParsesSessionRedisAndCookieHeader(t *testing.T) {
	payload := `{
		"session_id": "abc1234567890def",
		"schedule_name": "output.yaml",
		"full_action_name": "catalog_product_view",
		"cache_hash_algorithm": "xxh3",
		"mysql_connection": "magento:magento@tcp(db:3306)/magento",
		"table_prefix": "mage_",
		"schema_type": "magento",
		"redis_connection": {
			"addr": "redis:6379",
			"password": "cachepass",
			"database": 0,
			"prefix": "69l_"
		},
		"php_session_config": {
			"save_handler": "redis",
			"addr": "redis:6379",
			"password": "sessionpass",
			"database": 2
		},
		"cookie_header": "PHPSESSID=abc1234567890def",
		"current_product_id": 1234,
		"website_id": 1,
		"website_code": "base",
		"store_id": 1,
		"store_code": "default",
		"is_cold_request": false,
		"is_tables_blacklist_enabled": false
	}`

	parsedPayload, err := ParsePayload(payload)
	if err != nil {
		t.Fatalf("unexpected error: %v", err)
	}

	if parsedPayload.ScheduleName != "output" {
		t.Fatalf("unexpected schedule name: %q", parsedPayload.ScheduleName)
	}
	if parsedPayload.MySQLConnection != "magento:magento@tcp(db:3306)/magento" {
		t.Fatalf("unexpected mysql connection: %q", parsedPayload.MySQLConnection)
	}
	if parsedPayload.TablePrefix != "mage_" {
		t.Fatalf("unexpected table prefix: %q", parsedPayload.TablePrefix)
	}
	if parsedPayload.SchemaType != SchemaTypeMagento {
		t.Fatalf("unexpected schema type: %q", parsedPayload.SchemaType)
	}
	if parsedPayload.RedisConnection.Addr != "redis:6379" || parsedPayload.RedisConnection.Password != "cachepass" || parsedPayload.RedisConnection.Database != 0 {
		t.Fatalf("unexpected redis connection: %+v", parsedPayload.RedisConnection)
	}
	if parsedPayload.RedisCachePrefix != "69l_" {
		t.Fatalf("unexpected redis cache prefix: %q", parsedPayload.RedisCachePrefix)
	}
	if parsedPayload.CacheHashAlgorithm != helper.CacheHashAlgorithmXXH3 {
		t.Fatalf("unexpected cache hash algorithm: %q", parsedPayload.CacheHashAlgorithm)
	}
	if parsedPayload.SessionConnection == nil {
		t.Fatal("expected session connection")
	}
	if parsedPayload.SessionConnection.SaveHandler != "redis" || parsedPayload.SessionConnection.Addr != "redis:6379" || parsedPayload.SessionConnection.Password != "sessionpass" || parsedPayload.SessionConnection.Database != 2 {
		t.Fatalf("unexpected session connection: %+v", parsedPayload.SessionConnection)
	}
	if parsedPayload.SessionConnection.CookieHeader != "PHPSESSID=abc1234567890def" {
		t.Fatalf("unexpected cookie header: %q", parsedPayload.SessionConnection.CookieHeader)
	}
	if _, ok := parsedPayload.ContextOverrides["php_session_config"]; ok {
		t.Fatal("php_session_config should not remain in overrides")
	}
	if _, ok := parsedPayload.ContextOverrides["cookie_header"]; ok {
		t.Fatal("cookie_header should not remain in overrides")
	}
	if _, ok := parsedPayload.ContextOverrides["cache_hash_algorithm"]; ok {
		t.Fatal("cache_hash_algorithm should not remain in overrides")
	}
	if _, ok := parsedPayload.ContextOverrides["table_prefix"]; ok {
		t.Fatal("table_prefix should not remain in overrides")
	}
	if _, ok := parsedPayload.ContextOverrides["schema_type"]; ok {
		t.Fatal("schema_type should not remain in overrides")
	}
	if _, ok := parsedPayload.ContextOverrides["current_product_id"]; ok {
		t.Fatal("current_product_id should not remain in overrides")
	}
	if _, ok := parsedPayload.ContextOverrides["store_id"]; ok {
		t.Fatal("store_id should not remain in overrides")
	}
	if _, ok := parsedPayload.ContextOverrides["store_code"]; ok {
		t.Fatal("store_code should not remain in overrides")
	}
	if _, ok := parsedPayload.ContextOverrides["website_id"]; ok {
		t.Fatal("website_id should not remain in overrides")
	}
	if _, ok := parsedPayload.ContextOverrides["website_code"]; ok {
		t.Fatal("website_code should not remain in overrides")
	}
	if _, ok := parsedPayload.ContextOverrides["full_action_name"]; ok {
		t.Fatal("full_action_name should not remain in overrides")
	}
	if _, ok := parsedPayload.ContextOverrides["is_tables_blacklist_enabled"]; ok {
		t.Fatal("is_tables_blacklist_enabled should not remain in overrides")
	}
	if parsedPayload.IsTablesBlacklistEnabled {
		t.Fatal("unexpected enabled tables blacklist flag")
	}
	if _, ok := parsedPayload.ContextOverrides["any.current_store_id"]; ok {
		t.Fatal("any.current_store_id should be added later by ApplyCurrentStoreOverrides")
	}
	if parsedPayload.CurrentProductID == nil || *parsedPayload.CurrentProductID != int64(1234) {
		t.Fatalf("unexpected current product id value: %#v", parsedPayload.CurrentProductID)
	}
	if parsedPayload.StoreID == nil || *parsedPayload.StoreID != int64(1) {
		t.Fatalf("unexpected current store id value: %#v", parsedPayload.StoreID)
	}
	if parsedPayload.WebsiteCode != "base" {
		t.Fatalf("unexpected current website code value: %#v", parsedPayload.WebsiteCode)
	}
	if parsedPayload.StoreCode != "default" {
		t.Fatalf("unexpected current store code value: %#v", parsedPayload.StoreCode)
	}
	if err := ApplyCurrentWebsiteOverrides(parsedPayload.ContextOverrides, &parsedPayload); err != nil {
		t.Fatalf("unexpected current website override error: %v", err)
	}
	if parsedPayload.ContextOverrides["any.current_website_id"] != int64(1) {
		t.Fatalf("unexpected current website override value: %#v", parsedPayload.ContextOverrides["any.current_website_id"])
	}
	if parsedPayload.ContextOverrides["any.current_website_code"] != "base" {
		t.Fatalf("unexpected current website code override value: %#v", parsedPayload.ContextOverrides["any.current_website_code"])
	}
	if err := ApplyCurrentStoreOverrides(parsedPayload.ContextOverrides, &parsedPayload); err != nil {
		t.Fatalf("unexpected current store override error: %v", err)
	}
	if parsedPayload.ContextOverrides["any.current_store_id"] != int64(1) {
		t.Fatalf("unexpected current store override value: %#v", parsedPayload.ContextOverrides["any.current_store_id"])
	}
	if parsedPayload.ContextOverrides["any.current_store_code"] != "default" {
		t.Fatalf("unexpected current store code override value: %#v", parsedPayload.ContextOverrides["any.current_store_code"])
	}
	if !reflect.DeepEqual(parsedPayload.ContextOverrides["store.store_ids.0_and_current"], []int64{0, 1}) {
		t.Fatalf("unexpected 0 and current store ids override value: %#v", parsedPayload.ContextOverrides["store.store_ids.0_and_current"])
	}
	if !reflect.DeepEqual(parsedPayload.ContextOverrides["store.store_ids.current_and_0"], []int64{1, 0}) {
		t.Fatalf("unexpected current and 0 store ids override value: %#v", parsedPayload.ContextOverrides["store.store_ids.current_and_0"])
	}
}

func TestParsePayloadParsesSessionFilesAndCookieHeaderAlias(t *testing.T) {
	payload := `{
		"session_id": "abc1234567890def",
		"schedule_name": "output",
		"full_action_name": "catalog_product_view",
		"cache_hash_algorithm": "md5",
		"mysql_connection": "magento:magento@tcp(db:3306)/magento",
		"table_prefix": "mage_",
		"schema_type": "ee",
		"redis_connection": {
			"addr": "redis:6379",
			"database": "0",
			"prefix": "69l_"
		},
		"php_session_config": {
			"save_handler": "files",
			"save_path": "/var/www/html/var/session"
		},
		"CookieHeader": "frontend=abc1234567890def",
		"website_id": 1,
		"website_code": "base",
		"store_id": 1,
		"store_code": "default",
		"is_cold_request": false,
		"is_tables_blacklist_enabled": true
	}`

	parsedPayload, err := ParsePayload(payload)
	if err != nil {
		t.Fatalf("unexpected error: %v", err)
	}
	if parsedPayload.RedisConnection.Database != 0 {
		t.Fatalf("unexpected redis database: %d", parsedPayload.RedisConnection.Database)
	}
	if parsedPayload.CacheHashAlgorithm != helper.CacheHashAlgorithmMD5 {
		t.Fatalf("unexpected default cache hash algorithm: %q", parsedPayload.CacheHashAlgorithm)
	}
	if parsedPayload.SchemaType != SchemaTypeEE {
		t.Fatalf("unexpected schema type: %q", parsedPayload.SchemaType)
	}
	if !parsedPayload.IsTablesBlacklistEnabled {
		t.Fatal("expected enabled tables blacklist flag")
	}
	if parsedPayload.SessionConnection == nil {
		t.Fatal("expected session connection")
	}
	if parsedPayload.SessionConnection.SaveHandler != "files" || parsedPayload.SessionConnection.SavePath != "/var/www/html/var/session" {
		t.Fatalf("unexpected session connection: %+v", parsedPayload.SessionConnection)
	}
	if parsedPayload.SessionConnection.CookieHeader != "frontend=abc1234567890def" {
		t.Fatalf("unexpected cookie header: %q", parsedPayload.SessionConnection.CookieHeader)
	}
}

func TestCurrentCustomerProviderProvideFromSessionFiles(t *testing.T) {
	sessionDirectory := filepath.Join("..", "testdata", "session")
	sessionFiles, err := filepath.Glob(filepath.Join(sessionDirectory, "sess_*"))
	if err != nil {
		t.Fatalf("failed to list session files: %v", err)
	}
	if len(sessionFiles) == 0 {
		t.Fatal("expected session file fixtures")
	}

	provider := CurrentCustomerProvider{
		SessionDirectory: sessionDirectory,
	}

	for _, sessionFile := range sessionFiles {
		sessionFile := sessionFile
		sessionID := strings.TrimPrefix(filepath.Base(sessionFile), magentoSessionKeyPrefix)

		t.Run(filepath.Base(sessionFile), func(t *testing.T) {
			result, err := provider.Provide(context.Background(), CurrentCustomerProviderInput{
				SessionID:                sessionID,
				CustomerSessionNamespace: "customer_base",
			})
			if err != nil {
				t.Fatalf("unexpected error: %v", err)
			}

			if result.EntityID == nil || *result.EntityID != 2 {
				t.Fatalf("unexpected customer id: %v", result.EntityID)
			}
			if result.CustomerGroupID == nil || *result.CustomerGroupID != 1 {
				t.Fatalf("unexpected customer group id: %v", result.CustomerGroupID)
			}
		})
	}
}
