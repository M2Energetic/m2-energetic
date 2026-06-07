package overrides

import (
	"bytes"
	"compress/zlib"
	"context"
	"database/sql"
	"errors"
	"fmt"
	"io"
	"net/http"
	"os"
	"path/filepath"
	"sort"
	"strconv"
	"strings"

	schedulerdb "github.com/PCODE-pl/M2Energetic/scheduler/db"
	"github.com/PCODE-pl/M2Energetic/scheduler/magento"
	"github.com/elliotchance/phpserialize"
	"github.com/redis/go-redis/v9"
)

const (
	defaultSessionCookieName = "PHPSESSID"
	legacySessionCookieName  = "frontend"
	magentoSessionKeyPrefix  = "sess_"
)

type CurrentCustomerProvider struct {
	RedisClient      redis.Cmdable
	SessionDirectory string
	DB               *sql.DB
	TablePrefix      string
}

type CurrentCustomerProviderInput struct {
	SessionID                string
	CookieHeader             string
	SessionCookieName        string
	WebsiteCode              string
	CustomerSessionNamespace string
	TablePrefix              string
}

type CurrentCustomerData struct {
	EntityID        *int64
	CustomerGroupID *int64
	Email           *string
}

func (provider CurrentCustomerProvider) Provide(ctx context.Context, input CurrentCustomerProviderInput) (CurrentCustomerData, error) {
	if provider.RedisClient == nil && strings.TrimSpace(provider.SessionDirectory) == "" {
		return CurrentCustomerData{}, errors.New("redis client or session directory is required")
	}

	sessionID := strings.TrimSpace(input.SessionID)
	if sessionID == "" {
		sessionID = sessionIDFromCookieHeader(input.CookieHeader, input.SessionCookieName)
	}
	if sessionID == "" {
		return CurrentCustomerData{}, nil
	}
	if !isSafeMagentoSessionID(sessionID) {
		return CurrentCustomerData{}, fmt.Errorf("invalid magento session id")
	}

	sessionData, found, err := provider.readSessionData(ctx, sessionID)
	if err != nil {
		return CurrentCustomerData{}, err
	}
	if !found {
		return CurrentCustomerData{}, nil
	}

	if strings.TrimSpace(input.TablePrefix) == "" {
		input.TablePrefix = provider.TablePrefix
	}

	customerData, err := currentCustomerDataFromSessionBytes(sessionData, input, provider.DB)
	if err != nil {
		return CurrentCustomerData{}, err
	}

	return customerData, nil
}

func (data CurrentCustomerData) ToOverrides() map[string]interface{} {
	return map[string]interface{}{
		"any.current_customer_id":       nullableInt64(data.EntityID),
		"any.current_customer_group_id": nullableInt64(data.CustomerGroupID),
		"any.current_customer_email":    nullableString(data.Email),
	}
}

func ApplyCurrentCustomerOverrides(ctx context.Context, db *sql.DB, overrides map[string]interface{}, parsedPayload *ParsedPayload) error {
	overrides["any.current_customer_id"] = nil
	overrides["any.current_customer_group_id"] = nil
	overrides["any.current_customer_email"] = nil

	sessionConfig := parsedPayload.SessionConnection
	if sessionConfig == nil {
		return nil
	}

	provider := CurrentCustomerProvider{
		DB:          db,
		TablePrefix: parsedPayload.TablePrefix,
	}
	var sessionRedisClient *redis.Client
	switch sessionConfig.SaveHandler {
	case "redis":
		sessionRedisClient = redis.NewClient(&redis.Options{
			Addr:     sessionConfig.Addr,
			Password: sessionConfig.Password,
			DB:       sessionConfig.Database,
		})
		defer sessionRedisClient.Close()
		provider.RedisClient = sessionRedisClient
	case "files":
		provider.SessionDirectory = sessionConfig.SavePath
	default:
		return fmt.Errorf("unsupported php session save handler %q", sessionConfig.SaveHandler)
	}

	currentCustomerData, err := provider.Provide(ctx, CurrentCustomerProviderInput{
		CookieHeader: sessionConfig.CookieHeader,
	})
	if err != nil {
		return err
	}

	for key, value := range currentCustomerData.ToOverrides() {
		if value == nil {
			if key == "any.current_customer_email" {
				value = ""
			} else {
				value = 0
			}
		}
		overrides[key] = value
	}

	parsedPayload.IsGuest = currentCustomerData.EntityID == nil

	return nil
}

func (provider CurrentCustomerProvider) readSessionData(ctx context.Context, sessionID string) ([]byte, bool, error) {
	if provider.RedisClient != nil {
		sessionData, err := provider.RedisClient.HGet(ctx, magentoSessionKeyPrefix+sessionID, "data").Bytes()
		if err == nil {
			decodedSessionData, err := decodeMagentoRedisSessionData(sessionData)
			if err != nil {
				return nil, false, err
			}
			return decodedSessionData, true, nil
		}
		if !errors.Is(err, redis.Nil) {
			return nil, false, fmt.Errorf("failed to read magento session from redis: %w", err)
		}
	}

	sessionDirectory := strings.TrimSpace(provider.SessionDirectory)
	if sessionDirectory == "" {
		return nil, false, nil
	}

	sessionData, err := os.ReadFile(filepath.Join(sessionDirectory, magentoSessionKeyPrefix+sessionID))
	if errors.Is(err, os.ErrNotExist) {
		return nil, false, nil
	}
	if err != nil {
		return nil, false, fmt.Errorf("failed to read magento session from file: %w", err)
	}

	return sessionData, true, nil
}

func nullableInt64(value *int64) interface{} {
	if value == nil {
		return nil
	}
	return *value
}

func nullableString(value *string) interface{} {
	if value == nil {
		return nil
	}
	return *value
}

func sessionIDFromCookieHeader(cookieHeader, sessionCookieName string) string {
	cookieHeader = strings.TrimSpace(cookieHeader)
	if cookieHeader == "" {
		return ""
	}

	names := []string{}
	if strings.TrimSpace(sessionCookieName) != "" {
		names = append(names, strings.TrimSpace(sessionCookieName))
	} else {
		names = append(names, defaultSessionCookieName, legacySessionCookieName)
	}

	request := http.Request{Header: http.Header{"Cookie": []string{cookieHeader}}}
	for _, name := range names {
		cookie, err := request.Cookie(name)
		if err == nil {
			return strings.TrimSpace(cookie.Value)
		}
	}

	return ""
}

func isSafeMagentoSessionID(sessionID string) bool {
	if len(sessionID) < 16 || len(sessionID) > 128 {
		return false
	}
	for _, r := range sessionID {
		if r >= 'a' && r <= 'z' {
			continue
		}
		if r >= 'A' && r <= 'Z' {
			continue
		}
		if r >= '0' && r <= '9' {
			continue
		}
		if r == ',' || r == '-' {
			continue
		}
		return false
	}
	return true
}

func decodeMagentoRedisSessionData(data []byte) ([]byte, error) {
	if len(data) < 4 || data[0] != ':' {
		return data, nil
	}

	switch string(data[:4]) {
	case ":gz:":
		reader, err := zlib.NewReader(bytes.NewReader(data[4:]))
		if err != nil {
			return nil, fmt.Errorf("failed to create gzip session decoder: %w", err)
		}
		defer reader.Close()

		decoded, err := io.ReadAll(reader)
		if err != nil {
			return nil, fmt.Errorf("failed to decode gzip-compressed session data: %w", err)
		}
		return decoded, nil
	case ":sn:", ":lz:", ":l4:":
		return nil, fmt.Errorf("unsupported magento session compression prefix %q", string(data[:4]))
	default:
		return data, nil
	}
}

func currentCustomerDataFromSessionBytes(sessionData []byte, input CurrentCustomerProviderInput, db *sql.DB) (CurrentCustomerData, error) {
	values, err := magento.ParsePHPSessionValues(sessionData)
	if err != nil {
		return CurrentCustomerData{}, err
	}

	for _, namespace := range customerSessionNamespaceCandidates(values, input) {
		raw, ok := values[namespace]
		if !ok {
			continue
		}

		customerData, found, err := currentCustomerDataFromNamespaceValue(raw, db, input.TablePrefix)
		if err != nil {
			return CurrentCustomerData{}, fmt.Errorf("failed to parse customer session namespace %q: %w", namespace, err)
		}
		if found {
			return customerData, nil
		}
	}

	return CurrentCustomerData{}, nil
}

func customerSessionNamespaceCandidates(values map[string][]byte, input CurrentCustomerProviderInput) []string {
	seen := map[string]bool{}
	candidates := []string{}

	add := func(namespace string) {
		namespace = strings.TrimSpace(namespace)
		if namespace == "" || seen[namespace] {
			return
		}
		seen[namespace] = true
		candidates = append(candidates, namespace)
	}

	add(input.CustomerSessionNamespace)
	if strings.TrimSpace(input.WebsiteCode) != "" {
		add("customer_" + strings.TrimSpace(input.WebsiteCode))
	}
	add("customer")

	keys := make([]string, 0, len(values))
	for key := range values {
		keys = append(keys, key)
	}
	sort.Strings(keys)
	for _, key := range keys {
		if key == "customer" || strings.HasPrefix(key, "customer_") {
			add(key)
		}
	}

	return candidates
}

func currentCustomerDataFromNamespaceValue(raw []byte, db *sql.DB, tablePrefix string) (CurrentCustomerData, bool, error) {
	var namespaceData map[interface{}]interface{}
	if err := phpserialize.Unmarshal(raw, &namespaceData); err != nil {
		return CurrentCustomerData{}, false, err
	}

	if boolSessionValue(namespaceData["is_customer_emulated"]) {
		return CurrentCustomerData{}, true, nil
	}

	customerID, ok := int64SessionValue(namespaceData["customer_id"])
	if !ok || customerID <= 0 {
		return CurrentCustomerData{}, false, nil
	}

	customerGroupID, hasCustomerGroupID := int64SessionValue(namespaceData["customer_group_id"])
	customerEmail, hasCustomerEmail := stringSessionValue(namespaceData["customer_email"])
	if db != nil {
		dbCustomerData, exists, err := customerDataFromDB(db, customerID, tablePrefix)
		if err != nil {
			return CurrentCustomerData{}, false, err
		}
		if !exists {
			return CurrentCustomerData{}, true, nil
		}
		if !hasCustomerGroupID {
			customerGroupID = dbCustomerData.CustomerGroupID
			hasCustomerGroupID = true
		}
		if !hasCustomerEmail && dbCustomerData.Email != nil {
			customerEmail = *dbCustomerData.Email
			hasCustomerEmail = true
		}
	}

	if !hasCustomerGroupID {
		customerGroupID = 0
	}

	customerData := CurrentCustomerData{
		EntityID:        int64Ptr(customerID),
		CustomerGroupID: int64Ptr(customerGroupID),
	}
	if hasCustomerEmail {
		customerData.Email = stringPtr(customerEmail)
	}

	return customerData, true, nil
}

type dbCustomerData struct {
	CustomerGroupID int64
	Email           *string
}

func customerDataFromDB(db *sql.DB, customerID int64, tablePrefix string) (dbCustomerData, bool, error) {
	tableName, err := magento.MagentoTableName(tablePrefix, "customer_entity")
	if err != nil {
		return dbCustomerData{}, false, err
	}

	var groupID int64
	var email sql.NullString
	err = schedulerdb.QueryRowContext(
		context.Background(),
		db,
		fmt.Sprintf(
			`
				SELECT group_id, email
				FROM %s
				WHERE entity_id = ?
				-- initiator: M2Energetic scheduler
			`,
			tableName,
		),
		customerID,
	).Scan(&groupID, &email)
	if errors.Is(err, sql.ErrNoRows) {
		return dbCustomerData{}, false, nil
	}
	if err != nil {
		return dbCustomerData{}, false, err
	}

	data := dbCustomerData{CustomerGroupID: groupID}
	if email.Valid {
		data.Email = stringPtr(email.String)
	}
	return data, true, nil
}

func int64Ptr(value int64) *int64 {
	return &value
}

func stringPtr(value string) *string {
	return &value
}

func boolSessionValue(value interface{}) bool {
	switch v := value.(type) {
	case bool:
		return v
	case int:
		return v != 0
	case int64:
		return v != 0
	case string:
		parsed, err := strconv.ParseBool(strings.TrimSpace(v))
		return err == nil && parsed
	default:
		return false
	}
}

func stringSessionValue(value interface{}) (string, bool) {
	switch v := value.(type) {
	case string:
		trimmed := strings.TrimSpace(v)
		return trimmed, trimmed != ""
	default:
		return "", false
	}
}

func int64SessionValue(value interface{}) (int64, bool) {
	switch v := value.(type) {
	case int:
		return int64(v), true
	case int8:
		return int64(v), true
	case int16:
		return int64(v), true
	case int32:
		return int64(v), true
	case int64:
		return v, true
	case uint:
		if uint64(v) > uint64(1<<63-1) {
			return 0, false
		}
		return int64(v), true
	case uint8:
		return int64(v), true
	case uint16:
		return int64(v), true
	case uint32:
		return int64(v), true
	case uint64:
		if v > uint64(1<<63-1) {
			return 0, false
		}
		return int64(v), true
	case string:
		parsed, err := strconv.ParseInt(strings.TrimSpace(v), 10, 64)
		return parsed, err == nil
	default:
		return 0, false
	}
}
