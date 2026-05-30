package pipeline

import (
	"context"
	"database/sql"
	"encoding/json"
	"fmt"
	"log"
	"os"
	"regexp"
	"strconv"
	"strings"
	"sync"
	"time"

	"github.com/redis/go-redis/v9"
	"gopkg.in/yaml.v3"

	"github.com/PCODE-pl/M2Energetic/scheduler/consts"
	"github.com/PCODE-pl/M2Energetic/scheduler/helper"
	"github.com/PCODE-pl/M2Energetic/scheduler/pipeline/model"
	prepipeline "github.com/PCODE-pl/M2Energetic/scheduler/pipeline/pre_pipeline"
)

type SQLBuilderArgs = model.SQLBuilderArgs
type PlaceholderData = model.PlaceholderData
type BindTemplateEntry = model.BindTemplateEntry
type CacheIdParts = model.CacheIdParts
type ResultProcessor = model.ResultProcessor
type QueryData = model.QueryData
type QueryResult = model.QueryResult
type TemplateQueryData = model.TemplateQueryData
type Dependant = model.Dependant
type PipelineBlueprint = model.PipelineBlueprint

type QueryOutput struct {
	Index              int                    `yaml:"index"`
	SQLTemplate        string                 `yaml:"sql_template"`
	SQL                string                 `yaml:"sql"`
	Bind               map[string]interface{} `yaml:"bind"`
	ResultType         string                 `yaml:"result_type"`
	QueryTimeSec       float64                `yaml:"query_time"`
	CacheId            string                 `yaml:"cache_id"`
	CacheIdParts       CacheIdParts           `yaml:"cache_id_parts"`
	CacheValue         interface{}            `yaml:"cache_value"`
	ResultColumnValues *ResultColumnValues    `yaml:"result_column_values"`
}

type ResultColumnValues map[string]FlowList

type FlowList []interface{}

func (l FlowList) MarshalYAML() (interface{}, error) {
	node := &yaml.Node{}
	if err := node.Encode([]interface{}(l)); err != nil {
		return nil, err
	}
	node.Style = yaml.FlowStyle
	return node, nil
}

func fetchRows(
	ctx context.Context,
	db *sql.DB,
	query string,
) ([]map[string]interface{}, []string, error) {
	rows, err := db.QueryContext(ctx, query)
	if err != nil {
		return nil, nil, err
	}
	defer rows.Close()

	columns, err := rows.Columns()
	if err != nil {
		return nil, nil, err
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

func buildResultColumnValues(
	columns []string,
	result []map[string]interface{},
) ResultColumnValues {
	columnValues := ResultColumnValues{}
	for _, column := range helper.UniqueStrings(columns) {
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

func applyBindValues(
	sql string,
	bind map[string]interface{},
) string {
	result := sql
	for key, value := range bind {
		placeholder := ":" + key
		result = strings.ReplaceAll(result, placeholder, quoteValue(value))
	}
	return result
}

func buildCacheEntry(
	queryData *QueryData,
	result []map[string]interface{},
) (interface{}, error) {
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
			cacheValue = consts.CachedFalse
		}
	case "fetchOne":
		if len(result) > 0 {
			cacheValue = result[0][queryData.AllColumns[0]]
		} else {
			cacheValue = consts.CachedFalse
		}
	}

	return cacheValue, nil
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
		QueryData:    copiedQueryData,
		Rows:         resultData.Rows,
		Columns:      resultData.Columns,
		RealSQL:      resultData.RealSQL,
		QueryTimeSec: resultData.QueryTimeSec,
		IsSyntetic:   resultData.IsSyntetic,
		Err:          resultData.Err,
	}
}

func keys(m map[int][]map[string]interface{}) []int {
	result := []int{}
	for k := range m {
		result = append(result, k)
	}
	return result
}

func buildPartCacheValue(
	isTablesBlacklistEnabled bool,
	queryData *QueryData,
	cacheValue interface{},
) interface{} {
	if !isTablesBlacklistEnabled {
		return cacheValue
	}

	return map[string]interface{}{
		"cache_value": cacheValue,
		"all_tables":  append([]string{}, queryData.AllTables...),
	}
}

func runPrePipeline(
	ctx context.Context,
	db *sql.DB,
	blueprint PipelineBlueprint,
	tasksChan chan<- *QueryData,
	prepareQuery prepipeline.PrepareQueryFunc,
	inflight *int,
) error {
	enqueued, err := prepipeline.Run(
		ctx,
		db,
		blueprint,
		tasksChan,
		prepareQuery,
	)
	if err != nil {
		return err
	}

	*inflight += enqueued
	return nil
}

func RunPipeline(
	ctx context.Context,
	db *sql.DB,
	redisClient *redis.Client,
	blueprint PipelineBlueprint,
) error {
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
		if err := SavePartCache(ctx, redisClient, blueprint, partCachePartData, partCachePartNum); err != nil {
			return err
		}

		if err := SavePartCacheVersion(ctx, redisClient, blueprint, partCachePartNum); err != nil {
			return err
		}
		partCachePartNum++

		partCachePartData = map[string]interface{}{}
		return nil
	}

	clonedQueries := blueprint.Queries
	clonedDependants := blueprint.Dependants

	tasksChan := make(chan *QueryData, consts.Concurrency)
	resultsChan := make(chan []QueryResult, consts.Concurrency)

	var wg sync.WaitGroup
	for i := 0; i < consts.Concurrency; i++ {
		wg.Add(1)
		go func() {
			defer wg.Done()
			for queryData := range tasksChan {
				if queryData == nil {
					continue
				}

				querySql := queryData.SQL

				querySql = regexp.MustCompile(`''`).ReplaceAllString(querySql, `'`)
				querySql = regexp.MustCompile(`\(\s*'\s*\)`).ReplaceAllString(querySql, "('')")

				// replace ('int, int ...') with (int, int ...)
				querySql = regexp.MustCompile(`\(\s*'([\d\s,]+)'\s*\)`).ReplaceAllString(querySql, "($1)")

				querySql = applyBindValues(querySql, queryData.Bind)

				if consts.LogPrint {
					log.Printf("Running query: %d SQL: %s\n", queryData.Index, querySql)
					log.Printf("Running query: %d\n", queryData.Index)
				}
				queryStartTime := time.Now()
				result, columns, err := fetchRows(ctx, db, querySql)
				queryTimeSec := time.Since(queryStartTime).Seconds()
				if consts.LogPrint {
					log.Printf("Done query: %d\n", queryData.Index)
				}

				var results []QueryResult
				if queryData.ProcessResult != nil {
					results = queryData.ProcessResult(
						queryData,
						result,
						columns,
						querySql,
						queryTimeSec,
						err,
					)
				} else {
					results = []QueryResult{
						{
							QueryData:    queryData,
							Rows:         result,
							Columns:      columns,
							RealSQL:      querySql,
							QueryTimeSec: queryTimeSec,
							IsSyntetic:   false,
							Err:          err,
						},
					}
				}

				resultsChan <- results
			}
		}()
	}

	inflight := 0
	stopDispatch := false
	var pipelineErr error

	preparePrePipelineQuery := func(queryData *model.QueryData) error {
		if queryData == nil {
			return fmt.Errorf("prepipeline query data is nil")
		}
		if queryData.Index < 0 {
			globalLastQueryIndex++
			queryData.Index = globalLastQueryIndex
		}

		cacheId, cacheIdParts, err := buildCacheID(
			queryData,
			sessionId,
			false,
			blueprint.CacheHashAlgorithm,
		)
		if err != nil {
			return fmt.Errorf("failed to build prepipeline cache ID: %w", err)
		}

		queryData.CacheId = cacheId
		queryData.CacheIdParts = cacheIdParts

		return nil
	}

	if err := runPrePipeline(
		ctx,
		db,
		blueprint,
		tasksChan,
		preparePrePipelineQuery,
		&inflight,
	); err != nil {
		pipelineErr = err
	}

	dispatch := func() {
		for !stopDispatch && inflight < consts.Concurrency && len(clonedQueries) > 0 {
			// pop first query from clonedQueries
			queryData := clonedQueries[0]
			clonedQueries = clonedQueries[1:]
			if queryData == nil {
				continue
			}

			cacheId, cacheIdParts, err := buildCacheID(
				queryData,
				sessionId,
				false,
				blueprint.CacheHashAlgorithm,
			)
			if err != nil {
				pipelineErr = fmt.Errorf("failed to build cache ID: %w", err)
				continue
			}

			queryData.CacheId = cacheId
			queryData.CacheIdParts = cacheIdParts

			// skip queries with existing cache ID in resultDataByCacheId
			if _, ok := resultDataByCacheId[cacheId]; ok {
				if consts.LogPrint {
					log.Printf(
						"Skipping query %d because cache ID %s exists in resultDataByCacheId",
						queryData.Index,
						cacheId,
					)
				}

				existingResultData := resultDataByCacheId[cacheId]

				// reuse existingResultData
				newResultData := copyResultData(existingResultData)

				// set correct index in copied result data
				newResultData.QueryData.Index = queryData.Index
				newResultData.IsSyntetic = true

				// send new result data to resultsChan
				resultsChan <- []QueryResult{newResultData}
				inflight++

				continue
			}

			tasksChan <- queryData
			inflight++
		}
	}

MAIN_LOOP:
	for len(clonedQueries) > 0 || inflight > 0 {
		if time.Since(runPipelineStartTime) > consts.MaxExecutionTime || pipelineErr != nil {
			stopDispatch = true
		}

		dispatch()

		if inflight == 0 {
			break MAIN_LOOP
		}

		resultDatas := <-resultsChan
		inflight--

		for _, resultData := range resultDatas {
			if !resultData.IsSyntetic {
				totalQueriesCount++
			}

			queryData := resultData.QueryData
			if queryData == nil {
				if consts.LogPrint {
					log.Printf("while executing query queryData is nil, query was: %s", resultData.RealSQL)
				}
				continue MAIN_LOOP
			}

			if pipelineErr != nil {
				if consts.LogPrint {
					log.Printf("pipeline error: %v", pipelineErr)
				}
				continue MAIN_LOOP
			}
			if resultData.Err != nil {
				if consts.LogPrint {
					log.Printf(
						"while executing query %d: %v query was: %s",
						queryData.Index,
						resultData.Err,
						resultData.RealSQL,
					)
				}
				continue MAIN_LOOP
			}

			result := resultData.Rows
			cacheId := queryData.CacheId

			var cacheValue interface{}

			_, ok := resultDataByCacheId[cacheId]
			if !ok {
				var err error

				cacheValue, err = buildCacheEntry(queryData, result)

				if err != nil {
					pipelineErr = fmt.Errorf("failed to build cache entry: %w", err)
					continue MAIN_LOOP
				}

				if consts.DebugOutputQueriesYamls && !queryData.SkipDebugOutput {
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
						QueryTimeSec:       resultData.QueryTimeSec,
						CacheId:            cacheId,
						CacheIdParts:       queryData.CacheIdParts,
						CacheValue:         cacheValue,
						ResultColumnValues: resultColumnValues,
					})
				}
			}

			// only overwrite data if cacheId does not exist
			if _, ok := resultDataByCacheId[cacheId]; !ok {
				if !queryData.SkipPartCache {
					partCachePartData[cacheId] = buildPartCacheValue(
						blueprint.IsTablesBlacklistEnabled,
						queryData,
						cacheValue,
					)
				}
				resultDataByCacheId[cacheId] = resultData
			}

			if time.Since(lastPartCacheSaveTime) >= consts.PartCacheSaveInterval {
				if err := saveVersionedPartCache(); err != nil {
					pipelineErr = fmt.Errorf("failed to save partial aggregated cache: %w", err)
					continue MAIN_LOOP
				}
				lastPartCacheSaveTime = time.Now()
			}

			if len(result) > 0 {
				// check, if we are not overwriting globalResults
				if _, ok := globalResults[queryData.Index]; ok {
					pipelineErr = fmt.Errorf("duplicate query index in results: %d", queryData.Index)
					continue MAIN_LOOP
				}
				globalResults[queryData.Index] = result
			} else {
				globalBlacklistedQueriesIndexes = append(globalBlacklistedQueriesIndexes, queryData.Index)
				if consts.DebugOutputQueriesYamls && !queryData.SkipDebugOutput {
					globalBlacklistedQueriesData = append(globalBlacklistedQueriesData, *queryData)
				}
			}

		PRUNE_BLACKLISTED_DEPENDANTS:
			for depIdx := 0; depIdx < len(clonedDependants); {
				dependantData := clonedDependants[depIdx]
				if helper.IntersectInts(dependantData.MissingIndexes, globalBlacklistedQueriesIndexes) {
					if dependantData.Index != 0 {
						globalBlacklistedQueriesIndexes = append(
							globalBlacklistedQueriesIndexes,
							dependantData.Index,
						)
					}
					clonedDependants = append(
						clonedDependants[:depIdx],
						clonedDependants[depIdx+1:]...,
					)
					continue PRUNE_BLACKLISTED_DEPENDANTS
				}
				depIdx++
			}

			if queryData.HasChildren {
			MATERIALIZE_DEPENDANTS:
				for depIdx := 0; depIdx < len(clonedDependants); {
					dependantData := clonedDependants[depIdx]
					dependantData.MissingIndexes = helper.DiffInts(
						dependantData.MissingIndexes,
						keys(globalResults),
					)

					if len(dependantData.MissingIndexes) == 0 {
						if !dependantData.IsPeriod {
							sqlBuilder, err := NewSQLBuilder(
								dependantData.SQLBuilderArgs.SQLTemplate,
								dependantData.SQLBuilderArgs.BindTemplate,
								dependantData.SQLBuilderArgs.Placeholders,
								blueprint.GlobalInputs,
								globalResults,
							)
							if err != nil {
								// log.Printf("sql builder error for dependant %d: %v", dependantData.Index, err)
								globalBlacklistedQueriesIndexes = append(
									globalBlacklistedQueriesIndexes,
									dependantData.Index,
								)
								// clonedDependants = append(clonedDependants[:depIdx], clonedDependants[depIdx+1:]...)
								// continue
							} else {
								sqlValue, err := sqlBuilder.RenderSQL()
								if err != nil {
									// log.Printf("sql render error for dependant %d: %v", dependantData.Index, err)
									globalBlacklistedQueriesIndexes = append(
										globalBlacklistedQueriesIndexes,
										dependantData.Index,
									)
									// clonedDependants = append(clonedDependants[:depIdx], clonedDependants[depIdx+1:]...)
									// continue
								} else {
									bindValue, err := sqlBuilder.RenderBind()
									if err != nil {
										// log.Printf("bind render error for dependant %d: %v", dependantData.Index, err)
										globalBlacklistedQueriesIndexes = append(
											globalBlacklistedQueriesIndexes,
											dependantData.Index,
										)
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
										if helper.ContainsInt(periodQueriesIndexes, missingIndex) {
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
										if helper.ContainsInt(periodQueriesIndexes, newPlaceholder.Index) {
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
						continue MATERIALIZE_DEPENDANTS
					}

					clonedDependants[depIdx].MissingIndexes = dependantData.MissingIndexes
					depIdx++
				}
			}

			if len(clonedDependants) == 0 && len(clonedQueries) == 0 && inflight == 0 {
				break MAIN_LOOP
			}
		}
	}

	close(tasksChan)
	wg.Wait()

	if pipelineErr == nil {
		partCachePartData[consts.NoMoreDataKey] = true
		if err := saveVersionedPartCache(); err != nil {
			pipelineErr = fmt.Errorf("failed to save aggregated cache: %w", err)
		}
	}

	if pipelineErr != nil {
		return pipelineErr
	}

	// if LogPrint {
	log.Printf("%f seconds\n", time.Since(runPipelineStartTime).Seconds())
	log.Printf("totalQueriesCount: %d\n", totalQueriesCount)
	log.Printf("globalLastQueryIndex: %d\n", globalLastQueryIndex)
	log.Printf(
		"globalBlacklistedQueriesIndexes count: %d\n",
		len(helper.UniqueInts(globalBlacklistedQueriesIndexes)),
	)
	// }

	if consts.DebugOutputQueriesYamls {
		if err := os.Truncate("queries.yaml", 0); err != nil && !os.IsNotExist(err) {
			return fmt.Errorf("failed to truncate queries yaml: %w", err)
		}
		if err := os.Truncate("queries_blacklisted.yaml", 0); err != nil && !os.IsNotExist(err) {
			return fmt.Errorf("failed to truncate blacklisted yaml: %w", err)
		}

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
