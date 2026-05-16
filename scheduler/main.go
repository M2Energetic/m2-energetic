package main

import (
	"context"
	"crypto/md5"
	"database/sql"
	"encoding/json"
	"fmt"
	"log"
	"net"
	"runtime/trace"

	"os"
	"path/filepath"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"sync"
	"time"

	_ "github.com/go-sql-driver/mysql"
	"github.com/redis/go-redis/v9"

	"github.com/elliotchance/phpserialize"
	"gopkg.in/yaml.v3"
)

const CONCURRENCY = 4
const MAX_EXECUTION_TIME = 5 * time.Second

const REDIS_CACHE_TAG = "m2nrgtc"
const REDIS_CACHE_LIFETIME_SEC = 100

const PART_DATA_KEY_SUFFIX = "part_data"
const PART_DATA_VERSION_KEY_SUFFIX = "part_data_version"
const NO_MORE_DATA_KEY = "__no_more_data__"

// setting this too high may cause 'is_scheduler_off'
// detection to be too sensitive
const PART_CACHE_SAVE_INTERVAL = 20 * time.Millisecond

const UDP_BUFFER_SIZE = 65507
const MYSQL_MAX_OPEN_CONNS = 10
const MYSQL_MAX_IDLE_CONNS = 1
const MYSQL_CONN_MAX_IDLE_TIME = 5 * time.Second
const CACHED_FALSE = "__CACHED_FALSE__"
const CONTEXT_DEADLINE = 2 * time.Minute

const LOG_PRINT = false
const DEBUG_TRACE = false
const DEBUG_EXIT_AFTER_PIPELINE = false
const DEBUG_EXIT_AFTER_TIME = 0 * time.Second // 20 * time.Second // set 0 to disable
const DEBUG_SKIP_SAVE_PART_CACHE = false
const DEBUG_OUTPUT_QUERIES_YAMLS = false

var FilterScheduleQueriesIndexes = []int{}

type Schedule struct {
	Inputs                  []ScheduleInput         `yaml:"inputs"`
	Queries                 []ScheduleQuery         `yaml:"queries"`
	QueriesPeriodsTemplates []QueriesPeriodTemplate `yaml:"queries_periods_templates"`
}

type ScheduleInput struct {
	Name  string      `yaml:"name"`
	Value interface{} `yaml:"value"`
}

type ScheduleQuery struct {
	Index         *int                         `yaml:"index"`
	ParentIndexes []int                        `yaml:"parent_indexes"`
	HasChildren   bool                         `yaml:"has_children"`
	SQLTemplate   string                       `yaml:"sql_template"`
	BindTemplate  map[string]BindTemplateEntry `yaml:"bind_template"`
	Placeholders  []PlaceholderData            `yaml:"placeholders"`
	AllTables     []string                     `yaml:"all_tables"`
	AllColumns    []string                     `yaml:"all_columns"`
	ResultType    string                       `yaml:"result_type"`
}

type QueriesPeriodTemplate struct {
	Period      int   `yaml:"period"`
	Indexes     []int `yaml:"indexes"`
	DriverIndex int   `yaml:"driver_index"`
}

type PlaceholderData struct {
	Placeholder   string      `yaml:"placeholder"`
	Type          string      `yaml:"type"`
	Name          string      `yaml:"name"`
	Index         int         `yaml:"index"`
	Row           int         `yaml:"row"`
	Column        string      `yaml:"column"`
	SegmentColumn string      `yaml:"segment_column"`
	SegmentValue  interface{} `yaml:"segment_value"`
}

type BindTemplateEntry struct {
	Type  string      `yaml:"type"`
	Value interface{} `yaml:"value"`
}

type SQLBuilderArgs struct {
	SQLTemplate  string
	BindTemplate map[string]BindTemplateEntry
	Placeholders []PlaceholderData
}

type Overrides map[string]interface{}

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
	ScheduleName      string
	Overrides         Overrides
	MySQLConnection   string
	TablePrefix       string
	RedisConnection   *RedisConnectionConfig
	RedisCachePrefix  string
	SessionConnection *SessionConnectionConfig
	StoreID           *int64
	ProductID         *int64
}

type MySQLPoolRegistry struct {
	mu              sync.Mutex
	pools           map[string]*sql.DB
	maxOpenConns    int
	maxIdleConns    int
	connMaxIdleTime time.Duration
}

func newMySQLPoolRegistry(maxOpenConns int, maxIdleConns int, ConnMaxIdleTime time.Duration) *MySQLPoolRegistry {
	return &MySQLPoolRegistry{
		pools:           map[string]*sql.DB{},
		maxOpenConns:    maxOpenConns,
		maxIdleConns:    maxIdleConns,
		connMaxIdleTime: ConnMaxIdleTime,
	}
}

func (r *MySQLPoolRegistry) Get(dsn string) (*sql.DB, error) {
	r.mu.Lock()
	defer r.mu.Unlock()

	if db, ok := r.pools[dsn]; ok {
		return db, nil
	}

	db, err := sql.Open("mysql", dsn)
	if err != nil {
		return nil, err
	}
	db.SetMaxOpenConns(r.maxOpenConns)
	db.SetMaxIdleConns(r.maxIdleConns)
	db.SetConnMaxIdleTime(r.connMaxIdleTime)

	r.pools[dsn] = db
	return db, nil
}

func (r *MySQLPoolRegistry) CloseAll() {
	r.mu.Lock()
	pools := make([]*sql.DB, 0, len(r.pools))
	for dsn, db := range r.pools {
		pools = append(pools, db)
		delete(r.pools, dsn)
	}
	r.mu.Unlock()

	for _, db := range pools {
		if err := db.Close(); err != nil && LOG_PRINT {
			log.Printf("failed to close shared MySQL connection pool: %v", err)
		}
	}
}

func logMySQLPoolStats(clientAddr string, db *sql.DB) {
	stats := db.Stats()
	log.Printf(
		"mysql pool stats for %s: open=%d in_use=%d idle=%d wait_count=%d wait_duration=%s max_open=%d max_idle_closed=%d max_idle_time_closed=%d max_lifetime_closed=%d",
		clientAddr,
		stats.OpenConnections,
		stats.InUse,
		stats.Idle,
		stats.WaitCount,
		stats.WaitDuration,
		stats.MaxOpenConnections,
		stats.MaxIdleClosed,
		stats.MaxIdleTimeClosed,
		stats.MaxLifetimeClosed,
	)
}

type CacheIdParts struct {
	SessionId string
	CacheId   string
	BindJson  string
}

type QueryData struct {
	Index        int
	SQLTemplate  string
	SQL          string
	Bind         map[string]interface{}
	AllTables    []string
	AllColumns   []string
	ResultType   string
	HasChildren  bool
	CacheId      string
	CacheIdParts CacheIdParts
}

type TemplateQueryData struct {
	Index          int
	MissingIndexes []int
	SQLBuilderArgs SQLBuilderArgs
	AllTables      []string
	AllColumns     []string
	ResultType     string
	HasChildren    bool
}

type Dependant struct {
	IsPeriod             bool
	Index                int
	MissingIndexes       []int
	SQLBuilderArgs       SQLBuilderArgs
	AllTables            []string
	AllColumns           []string
	ResultType           string
	HasChildren          bool
	Period               int
	DriverIndex          int
	PeriodQueriesIndexes []int
	TemplateQueriesData  []TemplateQueryData
}

type PipelineBlueprint struct {
	Queries            []*QueryData
	Dependants         []Dependant
	GlobalInputs       map[string]interface{}
	RedisCachePrefix   string
	BaseLastQueryIndex int
}

type QueryOutput struct {
	Index              int                    `yaml:"index"`
	SQLTemplate        string                 `yaml:"sql_template"`
	SQL                string                 `yaml:"sql"`
	Bind               map[string]interface{} `yaml:"bind"`
	ResultType         string                 `yaml:"result_type"`
	CacheId            string                 `yaml:"cache_id"`
	CacheIdParts       CacheIdParts           `yaml:"cache_id_parts"`
	CacheValue         interface{}            `yaml:"cache_value"`
	ResultColumnValues *ResultColumnValues    `yaml:"result_column_values"`
}

type QueryResult struct {
	QueryData  *QueryData
	Rows       []map[string]interface{}
	Columns    []string
	RealSQL    string
	IsSyntetic bool
	Err        error
}

type ResultColumnValues map[string]FlowList

type FlowList []interface{}

type SQLBuilder struct {
	sqlTemplateParts  []interface{}
	bindTemplateParts map[string]interface{}
}

func newSQLBuilder(sqlTemplate string, bindTemplate map[string]BindTemplateEntry, placeholders []PlaceholderData, inputs map[string]interface{}, results map[int][]map[string]interface{}) (*SQLBuilder, error) {
	// do not use this
	// strip single quotes from '%[xxx]'
	// sqlTemplate = regexp.MustCompile("'(%\\[[^]]+\\])'").ReplaceAllString(sqlTemplate, "$1")

	sqlTemplateParts := []interface{}{}
	lastOffset := 0
	for lastOffset < len(sqlTemplate) {
		minPos := -1
		var selected PlaceholderData
		for _, ph := range placeholders {
			pos := strings.Index(sqlTemplate[lastOffset:], ph.Placeholder)
			if pos >= 0 {
				abs := lastOffset + pos
				if minPos == -1 || abs < minPos {
					minPos = abs
					selected = ph
				}
			}
		}

		if minPos != -1 {
			sqlTemplateParts = append(sqlTemplateParts, sqlTemplate[lastOffset:minPos])

			switch selected.Type {
			case "input":
				fnResult, err := inputPlaceholderValue(inputs, selected)
				if err != nil {
					return nil, err
				}
				sqlTemplateParts = append(sqlTemplateParts, func() (string, error) { return fnResult, nil })
			case "row":
				index := selected.Index
				row := selected.Row
				column := selected.Column
				sqlTemplateParts = append(sqlTemplateParts, func() (string, error) {
					return rowPlaceholderFunction(index, row, column, results)
				})
			case "rows":
				index := selected.Index
				column := selected.Column
				sqlTemplateParts = append(sqlTemplateParts, func() (string, error) {
					return rowsPlaceholderFunction(index, column, results)
				})
			case "segment":
				index := selected.Index
				column := selected.Column
				segmentColumn := selected.SegmentColumn
				segmentValue := selected.SegmentValue
				sqlTemplateParts = append(sqlTemplateParts, func() (string, error) {
					return segmentPlaceholderFunction(index, column, segmentColumn, segmentValue, results)
				})
			case "driver":
				return nil, fmt.Errorf("invalid placeholder type: driver")
			default:
				return nil, fmt.Errorf("unknown placeholder type: %s", selected.Type)
			}
			lastOffset = minPos + len(selected.Placeholder)
		} else {
			sqlTemplateParts = append(sqlTemplateParts, sqlTemplate[lastOffset:])
			lastOffset = len(sqlTemplate)
		}
	}

	bindTemplateParts := map[string]interface{}{}
	for bindKey, bindData := range bindTemplate {
		switch bindData.Type {
		case "constant":
			bindTemplateParts[bindKey] = bindData.Value
		case "input":
			index, err := findBindPlaceholderIndex(placeholders, bindData)
			if err != nil {
				return nil, err
			}
			ph := placeholders[index]
			fnResult, err := inputPlaceholderValue(inputs, ph)
			if err != nil {
				return nil, err
			}
			bindTemplateParts[bindKey] = func() (string, error) { return fnResult, nil }
		case "row":
			index, err := findBindPlaceholderIndex(placeholders, bindData)
			if err != nil {
				return nil, err
			}
			ph := placeholders[index]
			bindTemplateParts[bindKey] = func() (string, error) {
				return rowPlaceholderFunction(ph.Index, ph.Row, ph.Column, results)
			}
		case "segment", "driver", "rows":
			return nil, fmt.Errorf("invalid bind placeholder type: %s", bindData.Type)
		default:
			return nil, fmt.Errorf("unknown bind placeholder type: %s", bindData.Type)
		}
	}

	return &SQLBuilder{
		sqlTemplateParts:  sqlTemplateParts,
		bindTemplateParts: bindTemplateParts,
	}, nil
}

func (b *SQLBuilder) RenderSQL() (string, error) {
	var sb strings.Builder
	for _, part := range b.sqlTemplateParts {
		switch v := part.(type) {
		case string:
			sb.WriteString(v)
		case func() (string, error):
			val, err := v()
			if err != nil {
				return "", err
			}
			sb.WriteString(val)
		default:
			return "", fmt.Errorf("unknown sqlTemplate part type %T", v)
		}
	}
	return sb.String(), nil
}

func (b *SQLBuilder) RenderBind() (map[string]interface{}, error) {
	result := map[string]interface{}{}
	for bindKey, part := range b.bindTemplateParts {
		switch v := part.(type) {
		case string, int, int64, float64, bool:
			result[bindKey] = v
		case func() (string, error):
			val, err := v()
			if err != nil {
				return nil, err
			}
			result[bindKey] = val
		default:
			return nil, fmt.Errorf("unknown bindTemplate part type %T", v)
		}
	}
	return result, nil
}

func inputPlaceholderValue(inputs map[string]interface{}, placeholderData PlaceholderData) (string, error) {
	value, ok := inputs[placeholderData.Name]
	if !ok {
		return "", fmt.Errorf("input %s not found", placeholderData.Name)
	}

	switch v := value.(type) {
	case []interface{}:
		parts := []string{}
		for _, sub := range v {
			parts = append(parts, quoteValue(sub))
		}
		return strings.Join(parts, ", "), nil
	case []string:
		parts := []string{}
		for _, sub := range v {
			parts = append(parts, quoteValue(sub))
		}
		return strings.Join(parts, ", "), nil
	case []int64:
		parts := []string{}
		for _, sub := range v {
			parts = append(parts, quoteValue(sub))
		}
		return strings.Join(parts, ", "), nil
	default:
		return quoteValue(v), nil
	}
}

func rowPlaceholderFunction(index int, row int, column string, results map[int][]map[string]interface{}) (string, error) {
	res, ok := results[index]
	if !ok {
		return "", fmt.Errorf("index %d not found in results", index)
	}
	if row < 0 || row >= len(res) {
		return "", fmt.Errorf("row %d not found in results[%d]", row, index)
	}
	rowData := res[row]
	val, ok := rowData[column]
	if !ok {
		return "", fmt.Errorf("column %s not found in results[%d][%d]", column, index, row)
	}
	return quoteValue(val), nil
}

func rowsPlaceholderFunction(index int, column string, results map[int][]map[string]interface{}) (string, error) {
	res, ok := results[index]
	if !ok {
		return "", fmt.Errorf("index %d not found in results", index)
	}
	values := []string{}
	for _, row := range res {
		val, ok := row[column]
		if !ok {
			return "", fmt.Errorf("column %s not found in results[%d][]", column, index)
		}
		values = append(values, quoteValue(val))
	}
	return strings.Join(values, ", "), nil
}

func segmentPlaceholderFunction(index int, column, segmentColumn string, segmentValue interface{}, results map[int][]map[string]interface{}) (string, error) {
	res, ok := results[index]
	if !ok {
		return "", fmt.Errorf("index %d not found in results", index)
	}
	values := []string{}
	for _, row := range res {
		segmentVal, ok := row[segmentColumn]
		if !ok {
			return "", fmt.Errorf("column %s not found in results[%d][]", segmentColumn, index)
		}
		if fmt.Sprint(segmentValue) == fmt.Sprint(segmentVal) {
			val, ok := row[column]
			if !ok {
				return "", fmt.Errorf("column %s not found in results[%d][]", column, index)
			}
			values = append(values, quoteValue(val))
		}
	}
	return strings.Join(values, ", "), nil
}

func findBindPlaceholderIndex(placeholders []PlaceholderData, bindData BindTemplateEntry) (int, error) {
	for idx, ph := range placeholders {
		if fmt.Sprint(bindData.Value) == ph.Placeholder {
			return idx, nil
		}
	}
	return -1, fmt.Errorf("placeholder not found for bind %v", bindData.Value)
}

func quoteValue(v interface{}) string {
	switch val := v.(type) {
	case nil:
		return "NULL"
	case int, int64, float64, uint64:
		return fmt.Sprint(val)
	case bool:
		if val {
			return "1"
		}
		return "0"
	case json.Number:
		return val.String()
	case string:
		if (strings.HasPrefix(val, "'") && strings.HasSuffix(val, "'")) || strings.HasPrefix(val, "(") {
			return val
		}
		return fmt.Sprintf("'%s'", val)
	case []byte:
		s := string(val)
		if strings.HasPrefix(s, "'") && strings.HasSuffix(s, "'") {
			return s
		}
		return fmt.Sprintf("'%s'", s)
	default:
		return fmt.Sprintf("'%v'", val)
	}
}

func applyBindValues(sql string, bind map[string]interface{}) string {
	result := sql
	for key, value := range bind {
		placeholder := ":" + key
		result = strings.ReplaceAll(result, placeholder, quoteValue(value))
	}
	return result
}

func fetchRows(ctx context.Context, db *sql.DB, query string, index int) ([]map[string]interface{}, []string, error) {
	if LOG_PRINT {
		// log.Printf("Running query: %s\n", query)
		log.Printf("Running query: %d\n", index)
	}

	rows, err := db.QueryContext(ctx, query)
	if err != nil {
		return nil, nil, err
	}
	defer rows.Close()

	columns, err := rows.Columns()
	if err != nil {
		return nil, nil, err
	}

	if LOG_PRINT {
		log.Printf("Done query: %d\n", index)
	}

	// TODO: check if we still have problems with weee_min_price / remove
	// debug START
	// pos := strings.Index(query, "weee_min_price")
	// if pos != -1 {
	// fmt.Println("DEBUG QUERY:", query)
	// output for debug columns
	// fmt.Println("DEBUG COLUMNS:", columns)
	// }
	// debug END

	var result []map[string]interface{}
	for rows.Next() {
		values := make([]interface{}, len(columns))
		scanTargets := make([]interface{}, len(columns))
		for i := range values {
			scanTargets[i] = &values[i]
		}
		if err := rows.Scan(scanTargets...); err != nil {
			return nil, nil, err
		}
		rowMap := map[string]interface{}{}

		// TODO: check if we still have problems with weee_min_price / remove
		// debug START
		// pos := strings.Index(query, "weee_min_price")
		// if pos != -1 {
		// 	fmt.Println("DEBUG QUERY:", query)
		// 	// output for debug columns
		// 	fmt.Println("DEBUG COLUMNS:", columns)
		// 	// output values for debug
		// 	for i, val := range values {
		// 		fmt.Printf("DEBUG VALUES[%d]: %v\n", i, val)
		// 	}
		// }
		// debug END

		for i, col := range columns {
			// if rowMap already has this column then skip
			if _, ok := rowMap[col]; ok {
				continue
			}
			rowMap[col] = normalizeValue(values[i])
		}
		result = append(result, rowMap)
	}

	return result, columns, rows.Err()
}

func normalizeValue(v interface{}) interface{} {
	switch val := v.(type) {
	case nil:
		return nil
	case []byte:
		return string(val)
	default:
		return val
	}
}

func (l FlowList) MarshalYAML() (interface{}, error) {
	node := &yaml.Node{}
	if err := node.Encode([]interface{}(l)); err != nil {
		return nil, err
	}
	node.Style = yaml.FlowStyle
	return node, nil
}

func buildResultColumnValues(columns []string, result []map[string]interface{}) ResultColumnValues {
	columnValues := ResultColumnValues{}
	for _, column := range uniqueStrings(columns) {
		values := make([]interface{}, 0, len(result))
		for _, row := range result {
			value, ok := row[column]
			if !ok {
				value = nil
			}
			values = append(values, value)
		}
		columnValues[column] = FlowList(normalizeIntList(values))
	}
	return columnValues
}

func normalizeIntList(values []interface{}) []interface{} {
	if len(values) == 0 {
		return values
	}

	normalized := make([]interface{}, len(values))
	for i, value := range values {
		intValue, ok := intValue(value)
		if !ok {
			return values
		}
		normalized[i] = intValue
	}
	return normalized
}

func intValue(value interface{}) (int64, bool) {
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
	case json.Number:
		return parseIntString(v.String())
	case string:
		return parseIntString(v)
	case []byte:
		return parseIntString(string(v))
	default:
		return 0, false
	}
}

func parseIntString(value string) (int64, bool) {
	trimmed := strings.TrimSpace(value)
	if trimmed == "" {
		return 0, false
	}
	parsed, err := strconv.ParseInt(trimmed, 10, 64)
	if err != nil {
		return 0, false
	}
	return parsed, true
}

func saveRedisCacheValue(ctx context.Context, redisClient *redis.Client, key string, lifetimeSec int, value interface{}) error {
	normalized := normalizeCacheValue(value)

	// TODO: check if json.Marshal() would be faster
	// serialized, err := json.Marshal(normalized)
	serialized, err := phpserialize.Marshal(normalized, nil)
	if err != nil {
		return err
	}

	if LOG_PRINT {
		log.Printf("Saving redis cache at %s\n", key)
	}

	expiration := time.Duration(0)
	if lifetimeSec > 0 {
		expiration = time.Duration(lifetimeSec) * time.Second
	}
	if err := redisClient.Set(ctx, key, string(serialized), expiration).Err(); err != nil {
		return err
	}

	if LOG_PRINT {
		log.Printf("Saved redis cache at %s\n", key)
	}

	return nil
}

func buildCacheID(queryData *QueryData, sessionId string) (string, CacheIdParts, error) {
	cacheId := strings.ToLower(queryData.SQL)
	cacheId = regexp.MustCompile(`not\s+(.+?)\s+is\s+null`).ReplaceAllString(cacheId, `$1 is not null`)
	cacheId = regexp.MustCompile(`\s+|'|\\`).ReplaceAllString(cacheId, "")

	// replace duplicated IN parts
	inParts := regexp.MustCompile(`in\((.*?)\)`)
	matches := inParts.FindAllStringSubmatch(cacheId, -1)
	for _, match := range matches {
		if len(match) < 2 {
			continue
		}
		inPart := match[1]

		rawParts := strings.Split(inPart, ",")
		filteredParts := make([]string, 0, len(rawParts))
		for _, part := range rawParts {
			trimmed := strings.TrimSpace(part)
			if trimmed == "" {
				continue
			}
			filteredParts = append(filteredParts, trimmed)
		}

		if len(filteredParts) < 2 {
			continue
		}
		// if _, err := strconv.ParseFloat(filteredParts[0], 64); err == nil {
		// 	continue
		// }

		// remove duplicates
		seen := map[string]bool{}
		dedup := make([]string, 0, len(filteredParts))
		for _, part := range filteredParts {
			if seen[part] {
				continue
			}
			seen[part] = true
			dedup = append(dedup, part)
		}

		// sort as strings
		sort.Strings(dedup)

		originalInExpr := match[0]
		newInExpr := "in(" + strings.Join(dedup, ",") + ")"
		cacheId = strings.ReplaceAll(cacheId, originalInExpr, newInExpr)
	}

	bindKeys := make([]string, 0, len(queryData.Bind))
	for k := range queryData.Bind {
		bindKeys = append(bindKeys, k)
	}
	sort.Strings(bindKeys)
	cacheBind := make([]string, 0, len(bindKeys))
	for _, k := range bindKeys {
		cacheK := k
		if strings.HasPrefix(k, ":") {
			cacheK = k[1:]
		}
		bindValue := queryData.Bind[k]
		// s, ok := bindValue.(string)
		// if ok && isIntegerString(s) {
		// 	// convert to int
		// 	if i, err := strconv.Atoi(s); err == nil {
		// 		bindValue = i
		// 	}
		// }
		cacheBind = append(cacheBind, fmt.Sprintf("%s: %s", cacheK, bindValue))
	}

	bindJSON, err := json.Marshal(cacheBind)
	if err != nil {
		return "", CacheIdParts{}, err
	}

	// TODO: add xxh3 hashing (with fallback to md5 on PHP < 8.1)
	// @see https://php.watch/versions/8.1/xxHash
	// @see https://github.com/zeebo/xxh3
	hash := md5.Sum([]byte(sessionId + cacheId + string(bindJSON)))
	resultCacheId := strings.ToUpper(fmt.Sprintf("%x", hash))

	return resultCacheId, CacheIdParts{SessionId: sessionId, CacheId: cacheId, BindJson: string(bindJSON)}, nil
}

// TODO: tags (used tables) calculation may be better handled by php side
// func buildCacheEntry(queryData *QueryData, result []map[string]interface{}) ([]string, interface{}, error) {
func buildCacheEntry(queryData *QueryData, result []map[string]interface{}) (interface{}, error) {
	// TODO: tags (used tables) calculation may be better handled by php side
	// tags := []string{strings.ToUpper(sessionId)}
	// for _, table := range queryData.AllTables {
	// 	tags = append(tags, strings.ToUpper(table))
	// }

	cacheValue := interface{}(result)
	switch queryData.ResultType {
	case "fetchCol":
		values := []interface{}{}
		for _, row := range result {
			if len(row) > 0 {
				values = append(values, row[queryData.AllColumns[0]])
			}
		}
		cacheValue = values
	case "fetchPairs":
		values := map[interface{}]interface{}{}
		for _, row := range result {
			if len(row) >= 2 {
				values[row[queryData.AllColumns[0]]] = row[queryData.AllColumns[1]]
			}
		}
		cacheValue = values
	case "fetchAssoc":
	case "fetchRow":
		if len(result) > 0 {
			cacheValue = result[0]
		} else {
			cacheValue = CACHED_FALSE
		}
	case "fetchOne":
		if len(result) > 0 {
			cacheValue = result[0][queryData.AllColumns[0]]
		} else {
			cacheValue = CACHED_FALSE
		}
	}

	// TODO: tags (used tables) calculation may be better handled by php side
	// return tags, cacheValue, nil
	return cacheValue, nil
}

// func isIntegerString(value string) bool {
// 	var integerStringRegex = regexp.MustCompile(`^-?\d+$`)

// 	return integerStringRegex.MatchString(value)
// }

func normalizeCacheValue(v interface{}) interface{} {
	switch val := v.(type) {
	case map[interface{}]interface{}:
		m := map[string]interface{}{}
		for k, v2 := range val {
			m[fmt.Sprint(k)] = normalizeCacheValue(v2)
		}
		return m
	case map[string]interface{}:
		m := map[string]interface{}{}
		for k, v2 := range val {
			m[k] = normalizeCacheValue(v2)
		}
		return m
	case []interface{}:
		arr := make([]interface{}, len(val))
		for i, v2 := range val {
			arr[i] = normalizeCacheValue(v2)
		}
		return arr
	case []map[string]interface{}:
		arr := make([]interface{}, len(val))
		for i, v2 := range val {
			arr[i] = normalizeCacheValue(v2)
		}
		return arr
	default:
		return val
	}
}

// func boolOverrideValue(raw interface{}, key string) (bool, error) {
// 	switch v := raw.(type) {
// 	case bool:
// 		return v, nil
// 	case string:
// 		value, err := strconv.ParseBool(strings.TrimSpace(v))
// 		if err != nil {
// 			return false, fmt.Errorf("%s must be a boolean", key)
// 		}
// 		return value, nil
// 	default:
// 		return false, fmt.Errorf("%s must be a boolean", key)
// 	}
// }

// func intOverrideValue(raw interface{}, key string) (int, error) {
// 	switch v := raw.(type) {
// 	case float64:
// 		if v != float64(int(v)) {
// 			return 0, fmt.Errorf("%s must be an integer", key)
// 		}
// 		return int(v), nil
// 	case int:
// 		return v, nil
// 	case int64:
// 		return int(v), nil
// 	case string:
// 		value, err := strconv.Atoi(strings.TrimSpace(v))
// 		if err != nil {
// 			return 0, fmt.Errorf("%s must be an integer", key)
// 		}
// 		return value, nil
// 	default:
// 		return 0, fmt.Errorf("%s must be an integer", key)
// 	}
// }

func savePartCache(ctx context.Context, redisClient *redis.Client, blueprint PipelineBlueprint, partData map[string]interface{}, partNum int) error {
	if DEBUG_SKIP_SAVE_PART_CACHE {
		return nil
	}

	return saveRedisCacheValue(
		ctx,
		redisClient,
		buildRedisCacheKey(blueprint, PART_DATA_KEY_SUFFIX, strconv.Itoa(partNum)),
		REDIS_CACHE_LIFETIME_SEC,
		partData,
	)
}

func savePartCacheVersion(ctx context.Context, redisClient *redis.Client, blueprint PipelineBlueprint, version int) error {
	return saveRedisCacheValue(
		ctx,
		redisClient,
		buildRedisCacheKey(blueprint, PART_DATA_VERSION_KEY_SUFFIX),
		REDIS_CACHE_LIFETIME_SEC,
		version,
	)
}

func buildRedisCacheKey(blueprint PipelineBlueprint, suffixes ...string) string {
	sessionId := blueprint.GlobalInputs["session_id"].(string)

	return blueprint.RedisCachePrefix + strings.ToUpper(
		fmt.Sprintf(
			"%s_%s_%s",
			REDIS_CACHE_TAG,
			sessionId,
			strings.Join(suffixes, "_"),
		),
	)
}

func containsInt(haystack []int, needle int) bool {
	for _, v := range haystack {
		if v == needle {
			return true
		}
	}
	return false
}

func intersectInts(a, b []int) bool {
	for _, v := range a {
		if containsInt(b, v) {
			return true
		}
	}
	return false
}

func diffInts(a, b []int) []int {
	var result []int
	for _, v := range a {
		if !containsInt(b, v) {
			result = append(result, v)
		}
	}
	return result
}

func uniqueInts(in []int) []int {
	seen := map[int]bool{}
	var out []int
	for _, v := range in {
		if !seen[v] {
			seen[v] = true
			out = append(out, v)
		}
	}
	return out
}

func uniqueStrings(in []string) []string {
	seen := map[string]bool{}
	var out []string
	for _, v := range in {
		if !seen[v] {
			seen[v] = true
			out = append(out, v)
		}
	}
	return out
}

func fileHash(path string) (string, error) {
	data, err := os.ReadFile(path)
	if err != nil {
		return "", err
	}

	// TODO: add xxh3 hashing (with fallback to md5 on PHP < 8.1)
	// @see https://php.watch/versions/8.1/xxHash
	// @see https://github.com/zeebo/xxh3
	hash := md5.Sum(data)
	return fmt.Sprintf("%x", hash[:]), nil
}

func discoverSchedules(dir string) (map[string]string, error) {
	entries, err := os.ReadDir(dir)
	if err != nil {
		return nil, fmt.Errorf("failed to read schedules dir %s: %w", dir, err)
	}

	schedules := map[string]string{}
	for _, entry := range entries {
		if entry.IsDir() {
			continue
		}
		ext := strings.ToLower(filepath.Ext(entry.Name()))
		if ext != ".yaml" && ext != ".yml" {
			continue
		}
		name := strings.TrimSuffix(entry.Name(), ext)
		schedules[name] = filepath.Join(dir, entry.Name())
	}

	if len(schedules) == 0 {
		return nil, fmt.Errorf("no schedule files found in %s", dir)
	}

	return schedules, nil
}

func buildBlueprint(schedule Schedule, overrides Overrides, redisCachePrefix string) (PipelineBlueprint, error) {
	filteredOverrides := Overrides{}
	for k, v := range overrides {
		filteredOverrides[k] = v
	}

	globalInputs := map[string]interface{}{}
	for _, input := range schedule.Inputs {
		globalInputs[input.Name] = input.Value
	}
	for k, v := range filteredOverrides {
		globalInputs[k] = v
	}

	// TODO: see if we can optimize out some static parts of this build process

	globalQueries := []*QueryData{}
	globalDependants := []Dependant{}
	globalResults := map[int][]map[string]interface{}{}
	globalLastQueryIndex := -1

	scheduleQueriesDataByIndex := map[int]ScheduleQuery{}
	for _, q := range schedule.Queries {
		if q.Index == nil {
			continue
		}
		if len(FilterScheduleQueriesIndexes) > 0 && !containsInt(FilterScheduleQueriesIndexes, *q.Index) {
			continue
		}
		scheduleQueriesDataByIndex[*q.Index] = q
	}

	scheduleQueriesPeriodsQueriesIndexes := []int{}
	scheduleQueriesPeriodsDataByPeriodIndex := map[int]QueriesPeriodTemplate{}
	for idx, period := range schedule.QueriesPeriodsTemplates {
		if len(FilterScheduleQueriesIndexes) > 0 && !intersectInts(period.Indexes, FilterScheduleQueriesIndexes) {
			continue
		}
		scheduleQueriesPeriodsQueriesIndexes = append(scheduleQueriesPeriodsQueriesIndexes, period.Indexes...)
		scheduleQueriesPeriodsDataByPeriodIndex[idx] = period
	}

	queryIndexes := make([]int, 0, len(scheduleQueriesDataByIndex))
	for queryIndex := range scheduleQueriesDataByIndex {
		queryIndexes = append(queryIndexes, queryIndex)
	}
	sort.Ints(queryIndexes)

	for _, queryIndex := range queryIndexes {
		scheduleQueryData := scheduleQueriesDataByIndex[queryIndex]

		if containsInt(scheduleQueriesPeriodsQueriesIndexes, queryIndex) {
			continue
		}
		if queryIndex > globalLastQueryIndex {
			globalLastQueryIndex = queryIndex
		}

		parentQueriesIndexes := scheduleQueryData.ParentIndexes
		if len(parentQueriesIndexes) == 0 {
			builder, err := newSQLBuilder(
				scheduleQueryData.SQLTemplate,
				scheduleQueryData.BindTemplate,
				scheduleQueryData.Placeholders,
				globalInputs,
				globalResults,
			)
			if err != nil {
				return PipelineBlueprint{}, fmt.Errorf("sql builder error for query %d: %w", queryIndex, err)
			}
			sqlValue, err := builder.RenderSQL()
			if err != nil {
				return PipelineBlueprint{}, fmt.Errorf("sql render error for query %d: %w", queryIndex, err)
			}
			bindValue, err := builder.RenderBind()
			if err != nil {
				return PipelineBlueprint{}, fmt.Errorf("bind render error for query %d: %w", queryIndex, err)
			}
			globalQueries = append(globalQueries, &QueryData{
				Index:       queryIndex,
				SQLTemplate: scheduleQueryData.SQLTemplate,
				SQL:         sqlValue,
				Bind:        bindValue,
				AllTables:   scheduleQueryData.AllTables,
				AllColumns:  scheduleQueryData.AllColumns,
				ResultType:  scheduleQueryData.ResultType,
				HasChildren: scheduleQueryData.HasChildren,
			})
		} else {
			globalDependants = append(globalDependants, Dependant{
				IsPeriod:       false,
				Index:          queryIndex,
				MissingIndexes: append([]int{}, parentQueriesIndexes...),
				SQLBuilderArgs: SQLBuilderArgs{
					SQLTemplate:  scheduleQueryData.SQLTemplate,
					BindTemplate: scheduleQueryData.BindTemplate,
					Placeholders: scheduleQueryData.Placeholders,
				},
				AllTables:   scheduleQueryData.AllTables,
				AllColumns:  scheduleQueryData.AllColumns,
				ResultType:  scheduleQueryData.ResultType,
				HasChildren: scheduleQueryData.HasChildren,
			})
		}
	}

	for _, periodQueriesData := range scheduleQueriesPeriodsDataByPeriodIndex {
		periodQueriesIndexes := periodQueriesData.Indexes
		driverIndex := periodQueriesData.DriverIndex

		periodDeferredQueriesIndexes := []int{}
		for _, periodQueryIndex := range periodQueriesIndexes {
			scheduleQueryData := scheduleQueriesDataByIndex[periodQueryIndex]
			parentQueriesIndexes := scheduleQueryData.ParentIndexes

			haveOnlyExternalParents := true
			for _, parentQueryIndex := range parentQueriesIndexes {
				if parentQueryIndex == driverIndex || containsInt(periodQueriesIndexes, parentQueryIndex) {
					haveOnlyExternalParents = false
					break
				}
			}

			if haveOnlyExternalParents {
				if periodQueryIndex > globalLastQueryIndex {
					globalLastQueryIndex = periodQueryIndex
				}

				globalDependants = append(globalDependants, Dependant{
					IsPeriod:       false,
					Index:          periodQueryIndex,
					MissingIndexes: append([]int{}, parentQueriesIndexes...),
					SQLBuilderArgs: SQLBuilderArgs{
						SQLTemplate:  scheduleQueryData.SQLTemplate,
						BindTemplate: scheduleQueryData.BindTemplate,
						Placeholders: scheduleQueryData.Placeholders,
					},
					AllTables:   scheduleQueryData.AllTables,
					AllColumns:  scheduleQueryData.AllColumns,
					ResultType:  scheduleQueryData.ResultType,
					HasChildren: scheduleQueryData.HasChildren,
				})
			} else {
				periodDeferredQueriesIndexes = append(periodDeferredQueriesIndexes, periodQueryIndex)
			}
		}

		if len(periodDeferredQueriesIndexes) > 0 {
			periodParentQueriesIndexes := []int{}
			for _, periodQueryIndex := range periodQueriesIndexes {
				periodParentQueriesIndexes = append(periodParentQueriesIndexes, scheduleQueriesDataByIndex[periodQueryIndex].ParentIndexes...)
			}

			periodParentQueriesIndexes = uniqueInts(periodParentQueriesIndexes)
			periodExternalParentQueriesIndexes := []int{}
			for _, parentIndex := range periodParentQueriesIndexes {
				if !containsInt(periodQueriesIndexes, parentIndex) {
					periodExternalParentQueriesIndexes = append(periodExternalParentQueriesIndexes, parentIndex)
				}
			}

			templateQueriesData := []TemplateQueryData{}
			for _, periodDeferredQueryIndex := range periodDeferredQueriesIndexes {
				scheduleQueryData := scheduleQueriesDataByIndex[periodDeferredQueryIndex]
				templateQueriesData = append(templateQueriesData, TemplateQueryData{
					Index:          periodDeferredQueryIndex,
					MissingIndexes: append([]int{}, scheduleQueryData.ParentIndexes...),
					SQLBuilderArgs: SQLBuilderArgs{
						SQLTemplate:  scheduleQueryData.SQLTemplate,
						BindTemplate: scheduleQueryData.BindTemplate,
						Placeholders: scheduleQueryData.Placeholders,
					},
					AllTables:   scheduleQueryData.AllTables,
					AllColumns:  scheduleQueryData.AllColumns,
					ResultType:  scheduleQueryData.ResultType,
					HasChildren: scheduleQueryData.HasChildren,
				})
			}

			globalDependants = append(globalDependants, Dependant{
				Index:                -1, // mark as period dependant
				IsPeriod:             true,
				Period:               periodQueriesData.Period,
				DriverIndex:          driverIndex,
				MissingIndexes:       periodExternalParentQueriesIndexes,
				PeriodQueriesIndexes: periodQueriesIndexes,
				TemplateQueriesData:  templateQueriesData,
			})
		}
	}

	blueprint := PipelineBlueprint{
		Queries:            globalQueries,
		Dependants:         globalDependants,
		GlobalInputs:       globalInputs,
		RedisCachePrefix:   redisCachePrefix,
		BaseLastQueryIndex: globalLastQueryIndex,
	}

	return blueprint, nil
}

func loadSchedule(schedulePath string) (Schedule, error) {
	rawSchedule, err := os.ReadFile(schedulePath)
	if err != nil {
		return Schedule{}, fmt.Errorf("failed to read schedule: %w", err)
	}

	var schedule Schedule
	if err := yaml.Unmarshal(rawSchedule, &schedule); err != nil {
		return Schedule{}, fmt.Errorf("failed to parse schedule yaml: %w", err)
	}

	return schedule, nil
}

func watchScheduleFile(ctx context.Context, schedulePath string, reload func() error) {
	currentHash, err := fileHash(schedulePath)
	if err != nil {
		if LOG_PRINT {
			log.Printf("schedule watch disabled for %s: %v", schedulePath, err)
		}
		return
	}

	ticker := time.NewTicker(2 * time.Second)
	defer ticker.Stop()

	for {
		select {
		case <-ctx.Done():
			return
		case <-ticker.C:
			newHash, err := fileHash(schedulePath)
			if err != nil {
				if LOG_PRINT {
					log.Printf("schedule watch error: %v", err)
				}
				continue
			}
			if newHash == currentHash {
				continue
			}
			if LOG_PRINT {
				log.Printf("schedule change detected, re-reading %s", schedulePath)
			}
			if err := reload(); err != nil {
				if LOG_PRINT {
					log.Printf("failed to reload schedule: %v", err)
				}
				continue
			}
			currentHash = newHash
			if LOG_PRINT {
				log.Printf("reloaded schedule from %s", schedulePath)
			}
		}
	}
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

	value, err := payloadInt64Value(raw, label)
	if err != nil {
		return 0, err
	}

	return int(value), nil
}

func payloadInt64Value(raw interface{}, label string) (int64, error) {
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

func parsePayload(payload string) (ParsedPayload, error) {
	result := ParsedPayload{}
	payload = strings.TrimSpace(payload)
	if payload == "" {
		return result, fmt.Errorf("payload required")
	}

	var raw map[string]interface{}
	if err := json.Unmarshal([]byte(payload), &raw); err != nil {
		return result, fmt.Errorf("invalid override JSON: %w", err)
	}

	scheduleNameRaw, ok := raw["schedule"]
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

	delete(raw, "schedule")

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

	tablePrefixRaw, ok := raw["table_prefix"]
	if ok {
		tablePrefixValue, ok := tablePrefixRaw.(string)
		if !ok {
			return result, fmt.Errorf("table_prefix must be a string")
		}

		var err error
		result.TablePrefix, err = normalizeMagentoTablePrefix(tablePrefixValue)
		if err != nil {
			return result, err
		}
		delete(raw, "table_prefix")
	}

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

	cookieHeader, err := payloadCookieHeader(raw)
	if err != nil {
		return result, err
	}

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

	storeIDRaw, ok := raw["store_id"]
	if ok {
		parsedStoreID, err := payloadInt64Value(storeIDRaw, "store_id")
		if err != nil {
			return result, err
		}
		if parsedStoreID < 0 {
			return result, fmt.Errorf("store_id must be greater than or equal to 0")
		}
		result.StoreID = &parsedStoreID
		delete(raw, "store_id")
	}

	productIdRaw, ok := raw["product_id"]
	if ok {
		parsedProductID, err := payloadInt64Value(productIdRaw, "product_id")
		if err != nil {
			return result, err
		}
		if parsedProductID <= 0 {
			return result, fmt.Errorf("product_id must be greater than 0")
		}
		result.ProductID = &parsedProductID
		delete(raw, "product_id")
	}

	result.Overrides = Overrides(raw)
	return result, nil
}

func applyCurrentStoreOverrides(overrides Overrides, storeID *int64) error {
	if storeID == nil {
		return nil
	}
	if *storeID < 0 {
		return fmt.Errorf("store_id must be greater than or equal to 0")
	}

	overrides["any.current_store_id"] = *storeID
	return nil
}

func applyCurrentProductOverrides(ctx context.Context, db *sql.DB, overrides Overrides, productID *int64, tablePrefix string) error {
	if productID == nil {
		return nil
	}
	if *productID <= 0 {
		return fmt.Errorf("product_id must be greater than 0")
	}

	storeIDRaw, ok := overrides["any.current_store_id"]
	if !ok {
		return fmt.Errorf("any.current_store_id required for current product")
	}
	storeID, err := payloadInt64Value(storeIDRaw, "any.current_store_id")
	if err != nil {
		return err
	}

	provider := &CurrentProductProvider{
		DB:          db,
		TablePrefix: tablePrefix,
	}
	currentProductData, err := provider.Provide(ctx, storeID, *productID)
	if err != nil {
		return err
	}

	for key, value := range currentProductData.ToOverrides() {
		overrides[key] = value
	}

	return nil
}

func applyCurrentCustomerOverrides(ctx context.Context, db *sql.DB, overrides Overrides, sessionConfig *SessionConnectionConfig, tablePrefix string) error {
	overrides["any.current_customer_id"] = nil
	overrides["any.current_customer_group_id"] = nil
	overrides["any.current_customer_email"] = nil

	if sessionConfig == nil {
		return nil
	}

	provider := CurrentCustomerProvider{DB: db, TablePrefix: tablePrefix}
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

	return nil
}

func copyQueryData(queryData *QueryData) *QueryData {
	return &QueryData{
		Index:        queryData.Index,
		SQLTemplate:  queryData.SQLTemplate,
		SQL:          queryData.SQL,
		Bind:         queryData.Bind,
		AllTables:    queryData.AllTables,
		AllColumns:   queryData.AllColumns,
		ResultType:   queryData.ResultType,
		HasChildren:  queryData.HasChildren,
		CacheId:      queryData.CacheId,
		CacheIdParts: queryData.CacheIdParts,
	}
}

func copyResultData(resultData QueryResult) QueryResult {
	copiedQueryData := copyQueryData(resultData.QueryData)

	return QueryResult{
		QueryData:  copiedQueryData,
		Rows:       resultData.Rows,
		Columns:    resultData.Columns,
		RealSQL:    resultData.RealSQL,
		IsSyntetic: resultData.IsSyntetic,
		Err:        resultData.Err,
	}
}

func runPipeline(ctx context.Context, db *sql.DB, redisClient *redis.Client, blueprint PipelineBlueprint) error {
	runPipelineStartTime := time.Now()

	globalResults := map[int][]map[string]interface{}{}
	globalOutputQueries := []QueryOutput{}
	globalBlacklistedQueriesIndexes := []int{}
	globalBlacklistedQueriesData := []QueryData{}
	globalLastQueryIndex := blueprint.BaseLastQueryIndex
	totalQueriesCount := 0
	resultDataByCacheId := map[string]QueryResult{}

	sessionId := blueprint.GlobalInputs["session_id"].(string)

	partCachePartNum := 1
	partCachePartData := map[string]interface{}{}
	lastPartCacheSaveTime := time.Now()

	saveVersionedPartCache := func() error {
		if err := savePartCache(ctx, redisClient, blueprint, partCachePartData, partCachePartNum); err != nil {
			return err
		}

		if err := savePartCacheVersion(ctx, redisClient, blueprint, partCachePartNum); err != nil {
			return err
		}
		partCachePartNum++

		partCachePartData = map[string]interface{}{}
		return nil
	}

	clonedQueries := blueprint.Queries
	clonedDependants := blueprint.Dependants

	tasksChan := make(chan *QueryData, CONCURRENCY)
	resultsChan := make(chan QueryResult, CONCURRENCY)
	var wg sync.WaitGroup
	for i := 0; i < CONCURRENCY; i++ {
		wg.Add(1)
		go func() {
			defer wg.Done()
			for queryData := range tasksChan {
				if queryData == nil {
					continue
				}

				querySql := queryData.SQL
				if strings.Contains(querySql, "config_hash") {
					resultsChan <- QueryResult{
						QueryData:  queryData,
						Rows:       nil,
						RealSQL:    querySql,
						IsSyntetic: true,
						Err:        nil,
					}
					continue
				}

				querySql = regexp.MustCompile(`''`).ReplaceAllString(querySql, `'`)
				querySql = regexp.MustCompile(`\(\s*'\s*\)`).ReplaceAllString(querySql, "('')")

				// replace ('int, int ...') with (int, int ...)
				querySql = regexp.MustCompile(`\(\s*'([\d\s,]+)'\s*\)`).ReplaceAllString(querySql, "($1)")

				querySql = applyBindValues(querySql, queryData.Bind)

				result, columns, err := fetchRows(ctx, db, querySql, queryData.Index)
				resultsChan <- QueryResult{
					QueryData:  queryData,
					Rows:       result,
					Columns:    columns,
					RealSQL:    querySql,
					IsSyntetic: false,
					Err:        err,
				}
			}
		}()
	}

	inflight := 0
	stopDispatch := false
	var pipelineErr error

	dispatch := func() {
		for !stopDispatch && inflight < CONCURRENCY && len(clonedQueries) > 0 {
			queryData := clonedQueries[0]
			clonedQueries = clonedQueries[1:]
			if queryData == nil {
				continue
			}

			cacheId, cacheIdParts, err := buildCacheID(queryData, sessionId)
			if err != nil {
				pipelineErr = fmt.Errorf("failed to build cache ID: %w", err)
				continue
			}

			queryData.CacheId = cacheId
			queryData.CacheIdParts = cacheIdParts

			// skip queries with existing cache ID in resultDataByCacheId
			if _, ok := resultDataByCacheId[cacheId]; ok {
				if LOG_PRINT {
					log.Printf("Skipping query %d because cache ID %s exists in resultDataByCacheId", queryData.Index, cacheId)
				}

				existingResultData := resultDataByCacheId[cacheId]

				// reuse existingResultData
				newResultData := copyResultData(existingResultData)

				// set correct index in copied result data
				newResultData.QueryData.Index = queryData.Index
				newResultData.IsSyntetic = true

				// send new result data to resultsChan
				resultsChan <- newResultData
				inflight++

				continue
			}

			tasksChan <- queryData
			inflight++
		}
	}

	for len(clonedQueries) > 0 || inflight > 0 {
		if time.Since(runPipelineStartTime) > MAX_EXECUTION_TIME || pipelineErr != nil {
			stopDispatch = true
		}

		dispatch()

		if inflight == 0 {
			break
		}

		resultData := <-resultsChan
		inflight--

		if !resultData.IsSyntetic {
			totalQueriesCount++
		}

		queryData := resultData.QueryData
		if queryData == nil {
			if LOG_PRINT {
				log.Printf("while executing query queryData is nil, query was: %s", resultData.RealSQL)
			}
			continue
		}
		// TODO: make setting for this
		if strings.Contains(queryData.SQL, "config_hash") {
			continue
		}

		if pipelineErr != nil {
			if LOG_PRINT {
				log.Printf("pipeline error: %v", pipelineErr)
			}
			continue
		}
		if resultData.Err != nil {
			if LOG_PRINT {
				log.Printf("while executing query %d: %v query was: %s", queryData.Index, resultData.Err, resultData.RealSQL)
			}
			continue
		}

		result := resultData.Rows

		cacheId := queryData.CacheId

		var cacheValue interface{}

		// TODO: tags (used tables) calculation may be better handled by php side
		// var tags []string

		_, ok := resultDataByCacheId[cacheId]
		if !ok {
			var err error

			// TODO: tags (used tables) calculation may be better handled by php side
			// tags, cacheValue, err = buildCacheEntry(queryData, result)
			cacheValue, err = buildCacheEntry(queryData, result)

			if err != nil {
				pipelineErr = fmt.Errorf("failed to build cache entry: %w", err)
				continue
			}

			if DEBUG_OUTPUT_QUERIES_YAMLS {
				var resultColumnValues *ResultColumnValues
				if queryData.ResultType == "fetchAll" {
					values := buildResultColumnValues(resultData.Columns, result)
					resultColumnValues = &values
				}

				globalOutputQueries = append(globalOutputQueries, QueryOutput{
					Index:              queryData.Index,
					SQLTemplate:        queryData.SQLTemplate,
					SQL:                queryData.SQL,
					Bind:               queryData.Bind,
					ResultType:         queryData.ResultType,
					CacheId:            cacheId,
					CacheIdParts:       queryData.CacheIdParts,
					CacheValue:         cacheValue,
					ResultColumnValues: resultColumnValues,
				})
			}
		}

		// only overwrite data if cacheId does not exist
		if _, ok := resultDataByCacheId[cacheId]; !ok {
			partCachePartData[cacheId] = cacheValue
			resultDataByCacheId[cacheId] = resultData
		}

		if time.Since(lastPartCacheSaveTime) >= PART_CACHE_SAVE_INTERVAL {
			if err := saveVersionedPartCache(); err != nil {
				pipelineErr = fmt.Errorf("failed to save partial aggregated cache: %w", err)
				continue
			}
			lastPartCacheSaveTime = time.Now()
		}

		if len(result) > 0 {
			// check, if we are not overwriting globalResults
			if _, ok := globalResults[queryData.Index]; ok {
				pipelineErr = fmt.Errorf("duplicate query index in results: %d", queryData.Index)
				continue
			}
			globalResults[queryData.Index] = result
		} else {
			globalBlacklistedQueriesIndexes = append(globalBlacklistedQueriesIndexes, queryData.Index)
			if DEBUG_OUTPUT_QUERIES_YAMLS {
				globalBlacklistedQueriesData = append(globalBlacklistedQueriesData, *queryData)
			}
		}

		for depIdx := 0; depIdx < len(clonedDependants); {
			dependantData := clonedDependants[depIdx]
			if intersectInts(dependantData.MissingIndexes, globalBlacklistedQueriesIndexes) {
				if dependantData.Index != 0 {
					globalBlacklistedQueriesIndexes = append(globalBlacklistedQueriesIndexes, dependantData.Index)
				}
				clonedDependants = append(clonedDependants[:depIdx], clonedDependants[depIdx+1:]...)
				continue
			}
			depIdx++
		}

		if queryData.HasChildren {
			for depIdx := 0; depIdx < len(clonedDependants); {
				dependantData := clonedDependants[depIdx]
				dependantData.MissingIndexes = diffInts(dependantData.MissingIndexes, keys(globalResults))

				if len(dependantData.MissingIndexes) == 0 {
					if !dependantData.IsPeriod {
						sqlBuilder, err := newSQLBuilder(
							dependantData.SQLBuilderArgs.SQLTemplate,
							dependantData.SQLBuilderArgs.BindTemplate,
							dependantData.SQLBuilderArgs.Placeholders,
							blueprint.GlobalInputs,
							globalResults,
						)
						if err != nil {
							// log.Printf("sql builder error for dependant %d: %v", dependantData.Index, err)
							globalBlacklistedQueriesIndexes = append(globalBlacklistedQueriesIndexes, dependantData.Index)
							// clonedDependants = append(clonedDependants[:depIdx], clonedDependants[depIdx+1:]...)
							// continue
						} else {
							sqlValue, err := sqlBuilder.RenderSQL()
							if err != nil {
								// log.Printf("sql render error for dependant %d: %v", dependantData.Index, err)
								globalBlacklistedQueriesIndexes = append(globalBlacklistedQueriesIndexes, dependantData.Index)
								// clonedDependants = append(clonedDependants[:depIdx], clonedDependants[depIdx+1:]...)
								// continue
							} else {
								bindValue, err := sqlBuilder.RenderBind()
								if err != nil {
									// log.Printf("bind render error for dependant %d: %v", dependantData.Index, err)
									globalBlacklistedQueriesIndexes = append(globalBlacklistedQueriesIndexes, dependantData.Index)
									// clonedDependants = append(clonedDependants[:depIdx], clonedDependants[depIdx+1:]...)
									// continue
								} else {
									// changed to prepending
									// clonedQueries = append(clonedQueries, &QueryData{
									// 	Index:       dependantData.Index,
									// 	SQL:         sqlValue,
									// 	Bind:        bindValue,
									// 	AllTables:   dependantData.AllTables,
									// 	AllColumns:  dependantData.AllColumns,
									// 	ResultType:  dependantData.ResultType,
									// 	HasChildren: dependantData.HasChildren,
									// })

									// prepend
									clonedQueries = append(
										[]*QueryData{
											{
												Index:       dependantData.Index,
												SQLTemplate: dependantData.SQLBuilderArgs.SQLTemplate,
												SQL:         sqlValue,
												Bind:        bindValue,
												AllTables:   dependantData.AllTables,
												AllColumns:  dependantData.AllColumns,
												ResultType:  dependantData.ResultType,
												HasChildren: dependantData.HasChildren,
											},
										}, clonedQueries...)
								}
							}
						}
					} else {
						driverQueryIndex := dependantData.DriverIndex
						templateQueriesData := dependantData.TemplateQueriesData
						periodQueriesIndexes := dependantData.PeriodQueriesIndexes

						templateQueriesPositionByIndex := map[int]int{}
						for i, templateQueryData := range templateQueriesData {
							templateQueriesPositionByIndex[templateQueryData.Index] = i
						}

						for driverRowIdx := range globalResults[driverQueryIndex] {
							for _, templateQueryData := range templateQueriesData {
								globalLastQueryIndex++

								workingOnQueryIndex := templateQueryData.Index
								workingOnQueryPosition := templateQueriesPositionByIndex[workingOnQueryIndex]

								missingIndexes := templateQueryData.MissingIndexes
								newMissingIndexes := []int{}
								for _, missingIndex := range missingIndexes {
									if containsInt(periodQueriesIndexes, missingIndex) {
										missingIndexPosition := templateQueriesPositionByIndex[missingIndex]
										newMissingIndexes = append(
											newMissingIndexes,
											globalLastQueryIndex-(workingOnQueryPosition-missingIndexPosition),
										)
									} else {
										newMissingIndexes = append(newMissingIndexes, missingIndex)
									}
								}

								sqlBuilderArgBindTemplate := map[string]BindTemplateEntry{}
								for bindKey, bindData := range templateQueryData.SQLBuilderArgs.BindTemplate {
									newBind := bindData
									if bindData.Type == "driver" {
										newBind.Type = "row"
									}
									sqlBuilderArgBindTemplate[bindKey] = newBind
								}
								sqlBuilderArgPlaceholdersData := []PlaceholderData{}
								for _, placeholderData := range templateQueryData.SQLBuilderArgs.Placeholders {
									newPlaceholder := placeholderData
									if placeholderData.Type == "driver" {
										newPlaceholder.Type = "row"
										newPlaceholder.Row = driverRowIdx
									}
									if containsInt(periodQueriesIndexes, newPlaceholder.Index) {
										newPlaceholderIndexPosition :=
											templateQueriesPositionByIndex[newPlaceholder.Index]
										newPlaceholder.Index =
											globalLastQueryIndex -
												(workingOnQueryPosition - newPlaceholderIndexPosition)
									}
									sqlBuilderArgPlaceholdersData = append(
										sqlBuilderArgPlaceholdersData,
										newPlaceholder,
									)
								}

								clonedDependants = append(clonedDependants, Dependant{
									IsPeriod:       false,
									Index:          globalLastQueryIndex,
									MissingIndexes: newMissingIndexes,
									SQLBuilderArgs: SQLBuilderArgs{
										SQLTemplate:  templateQueryData.SQLBuilderArgs.SQLTemplate,
										BindTemplate: sqlBuilderArgBindTemplate,
										Placeholders: sqlBuilderArgPlaceholdersData,
									},
									AllTables:   templateQueryData.AllTables,
									AllColumns:  templateQueryData.AllColumns,
									ResultType:  templateQueryData.ResultType,
									HasChildren: templateQueryData.HasChildren,
								})
							}
						}
					}
					clonedDependants = append(clonedDependants[:depIdx], clonedDependants[depIdx+1:]...)
					continue
				}

				clonedDependants[depIdx].MissingIndexes = dependantData.MissingIndexes
				depIdx++
			}
		}

		if len(clonedDependants) == 0 && len(clonedQueries) == 0 && inflight == 0 {
			break
		}
	}

	close(tasksChan)
	wg.Wait()

	if pipelineErr == nil {
		partCachePartData[NO_MORE_DATA_KEY] = true
		if err := saveVersionedPartCache(); err != nil {
			pipelineErr = fmt.Errorf("failed to save aggregated cache: %w", err)
		}
	}

	if pipelineErr != nil {
		return pipelineErr
	}

	// if LOG_PRINT {
	log.Printf("%f seconds\n", time.Since(runPipelineStartTime).Seconds())
	log.Printf("totalQueriesCount: %d\n", totalQueriesCount)
	log.Printf("globalLastQueryIndex: %d\n", globalLastQueryIndex)
	log.Printf("globalBlacklistedQueriesIndexes count: %d\n", len(uniqueInts(globalBlacklistedQueriesIndexes)))
	// }

	if DEBUG_OUTPUT_QUERIES_YAMLS {
		queriesYaml, err := yaml.Marshal(map[string]interface{}{"queries": globalOutputQueries})
		if err != nil {
			return fmt.Errorf("failed to marshal queries yaml: %w", err)
		}
		if err := os.WriteFile("queries.yaml", queriesYaml, 0o644); err != nil {
			return fmt.Errorf("failed to write queries yaml: %w", err)
		}

		blacklistedYaml, err := yaml.Marshal(globalBlacklistedQueriesData)
		if err != nil {
			return fmt.Errorf("failed to marshal blacklisted yaml: %w", err)
		}
		if err := os.WriteFile("queries_blacklisted.yaml", blacklistedYaml, 0o644); err != nil {
			return fmt.Errorf("failed to write blacklisted yaml: %w", err)
		}
	}

	return nil
}

func main() {
	if DEBUG_TRACE {
		f, err := os.Create("trace.out")
		if err != nil {
			log.Fatalf("failed to create trace file: %v", err)
		}
		if err := trace.Start(f); err != nil {
			_ = f.Close()
			log.Fatalf("failed to start trace: %v", err)
		}
		defer func() {
			trace.Stop()
			if err := f.Close(); err != nil && LOG_PRINT {
				log.Printf("failed to close trace file: %v", err)
			}
		}()
	}

	ctx := context.Background()
	log.SetFlags(log.LstdFlags | log.Lmicroseconds)

	mysqlPools := newMySQLPoolRegistry(
		MYSQL_MAX_OPEN_CONNS,
		MYSQL_MAX_IDLE_CONNS,
		MYSQL_CONN_MAX_IDLE_TIME,
	)
	defer mysqlPools.CloseAll()

	// disable logging output
	// log.SetOutput(io.Discard)

	scheduleDir := filepath.Join(".", "schedules")
	initialSchedulePaths, err := discoverSchedules(scheduleDir)
	if err != nil {
		log.Fatalf("failed to discover schedules: %v", err)
	}

	var scheduleMu sync.RWMutex
	schedules := map[string]Schedule{}
	schedulePaths := map[string]string{}
	watchedSchedules := map[string]bool{}
	for name, path := range initialSchedulePaths {
		loaded, err := loadSchedule(path)
		if err != nil {
			log.Fatalf("failed to load schedule %s from %s: %v", name, path, err)
		}
		schedules[name] = loaded
		schedulePaths[name] = path
	}

	watchCtx, cancelWatch := context.WithCancel(ctx)
	defer cancelWatch()

	startScheduleWatch := func(scheduleName, schedulePath string) {
		go watchScheduleFile(watchCtx, schedulePath, func() error {
			updatedSchedule, err := loadSchedule(schedulePath)
			if err != nil {
				return err
			}
			scheduleMu.Lock()
			schedules[scheduleName] = updatedSchedule
			scheduleMu.Unlock()
			return nil
		})
	}

	for name, path := range schedulePaths {
		scheduleName := name
		schedulePath := path
		startScheduleWatch(scheduleName, schedulePath)
		watchedSchedules[name] = true
	}

	getAvailableSchedules := func() []string {
		scheduleMu.RLock()
		defer scheduleMu.RUnlock()
		names := make([]string, 0, len(schedulePaths))
		for name := range schedulePaths {
			names = append(names, name)
		}
		sort.Strings(names)
		return names
	}

	if LOG_PRINT {
		log.Printf("loaded schedules: %s", strings.Join(getAvailableSchedules(), ", "))
	}

	go func() {
		ticker := time.NewTicker(5 * time.Second)
		defer ticker.Stop()
		for {
			select {
			case <-watchCtx.Done():
				return
			case <-ticker.C:
				discovered, err := discoverSchedules(scheduleDir)
				if err != nil {
					if LOG_PRINT {
						log.Printf("schedule rediscovery error: %v", err)
					}
					continue
				}
				for name, path := range discovered {
					scheduleMu.RLock()
					_, known := schedulePaths[name]
					scheduleMu.RUnlock()
					if known {
						continue
					}

					loaded, err := loadSchedule(path)
					if err != nil {
						if LOG_PRINT {
							log.Printf("failed to load new schedule %s from %s: %v", name, path, err)
						}
						continue
					}

					scheduleMu.Lock()
					schedules[name] = loaded
					schedulePaths[name] = path
					alreadyWatched := watchedSchedules[name]
					if !alreadyWatched {
						watchedSchedules[name] = true
						startScheduleWatch(name, path)
					}
					scheduleMu.Unlock()
					if LOG_PRINT {
						log.Printf("discovered new schedule %s (available: %s)", name, strings.Join(getAvailableSchedules(), ", "))
					}
				}
			}
		}
	}()

	// TODO: add configurable listening address/port
	udpAddr := ":9444"
	conn, err := net.ListenPacket("udp", udpAddr)
	if err != nil {
		log.Fatalf("failed to listen on udp %s: %v", udpAddr, err)
	}
	defer conn.Close()

	if LOG_PRINT {
		log.Printf("listening for UDP triggers on %s", udpAddr)
	}
	buffer := make([]byte, UDP_BUFFER_SIZE)

	var debugChan chan string
	if DEBUG_EXIT_AFTER_PIPELINE || DEBUG_EXIT_AFTER_TIME > 0 {
		debugChan = make(chan string, 1)
	}
	if DEBUG_EXIT_AFTER_TIME > 0 {
		go func() {
			timer := time.NewTimer(DEBUG_EXIT_AFTER_TIME)
			defer timer.Stop()

			<-timer.C
			select {
			case debugChan <- fmt.Sprintf("time limit reached after %s", DEBUG_EXIT_AFTER_TIME):
			default:
			}
			conn.Close()
		}()
	}

	for {
		n, clientAddr, err := conn.ReadFrom(buffer)
		if err != nil {
			if debugChan != nil {
				select {
				case debugReason := <-debugChan:
					if LOG_PRINT {
						log.Printf("debug exit requested: %s", debugReason)
					}
					return
				default:
				}
			}
			if LOG_PRINT {
				log.Printf("failed to read udp packet: %v", err)
			}
			continue
		}

		message := strings.TrimSpace(string(buffer[:n]))
		if LOG_PRINT {
			log.Printf("received udp message from %s: %s", clientAddr.String(), message)
		}

		go func(addr net.Addr, payload string) {
			pipelineFinished := false
			defer func() {
				if !DEBUG_EXIT_AFTER_PIPELINE || !pipelineFinished {
					return
				}

				select {
				case debugChan <- fmt.Sprintf("pipeline finished for %s", addr.String()):
				default:
				}
				conn.Close()
			}()

			runCtx, cancel := context.WithTimeout(ctx, CONTEXT_DEADLINE)
			defer cancel()

			parsedPayload, err := parsePayload(payload)
			if err != nil {
				if LOG_PRINT {
					log.Printf("payload parse error for %s: %v", addr.String(), err)
				}
				return
			}

			scheduleMu.RLock()
			schedule, ok := schedules[parsedPayload.ScheduleName]
			scheduleMu.RUnlock()

			if !ok {
				if LOG_PRINT {
					log.Printf("unknown schedule %q requested by %s (available: %s)", parsedPayload.ScheduleName, addr.String(), strings.Join(getAvailableSchedules(), ", "))
				}
				return
			}

			if LOG_PRINT {
				log.Printf("getting shared MySQL connection pool")
			}
			runDB, err := mysqlPools.Get(parsedPayload.MySQLConnection)
			if err != nil {
				if LOG_PRINT {
					log.Printf("failed to get shared mysql pool for %s using payload connection: %v", addr.String(), err)
				}
				return
			}
			if LOG_PRINT {
				defer logMySQLPoolStats(addr.String(), runDB)
			}

			if err := applyCurrentStoreOverrides(parsedPayload.Overrides, parsedPayload.StoreID); err != nil {
				if LOG_PRINT {
					log.Printf("failed to apply current store override for %s: %v", addr.String(), err)
				}
				return
			}

			if err := applyCurrentProductOverrides(runCtx, runDB, parsedPayload.Overrides, parsedPayload.ProductID, parsedPayload.TablePrefix); err != nil {
				if LOG_PRINT {
					log.Printf("failed to resolve current product for %s: %v", addr.String(), err)
				}
				return
			}

			if err := applyCurrentCustomerOverrides(runCtx, runDB, parsedPayload.Overrides, parsedPayload.SessionConnection, parsedPayload.TablePrefix); err != nil {
				if LOG_PRINT {
					log.Printf("failed to resolve current customer for %s: %v", addr.String(), err)
				}
				return
			}

			buildBlueprintStartTime := time.Time{}
			if LOG_PRINT {
				buildBlueprintStartTime = time.Now()
			}
			runBlueprint, err := buildBlueprint(schedule, parsedPayload.Overrides, parsedPayload.RedisCachePrefix)
			if err != nil {
				if LOG_PRINT {
					log.Printf("failed to build blueprint with override for %s: %v", addr.String(), err)
				}
				return
			}
			if LOG_PRINT {
				log.Printf(
					"override blueprint built in %f seconds for %s, inputs overridden: %d, overrides: %v",
					time.Since(buildBlueprintStartTime).Seconds(),
					addr.String(),
					len(parsedPayload.Overrides),
					parsedPayload.Overrides,
				)
			}

			runRedisClient := redis.NewClient(&redis.Options{
				Addr:     parsedPayload.RedisConnection.Addr,
				Password: parsedPayload.RedisConnection.Password,
				DB:       parsedPayload.RedisConnection.Database,
			})
			defer runRedisClient.Close()

			if err := runPipeline(runCtx, runDB, runRedisClient, runBlueprint); err != nil {
				if LOG_PRINT {
					log.Printf("pipeline error for %s: %v", addr.String(), err)
				}
				return
			}
			// if LOG_PRINT {
			log.Printf("pipeline finished for %s", addr.String())
			log.Printf("")
			// }
			if DEBUG_EXIT_AFTER_PIPELINE {
				pipelineFinished = true
			}
		}(clientAddr, message)
	}
}

func keys(m map[int][]map[string]interface{}) []int {
	result := []int{}
	for k := range m {
		result = append(result, k)
	}
	return result
}
