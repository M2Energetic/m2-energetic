package schedule

import (
	"fmt"
	"sort"

	"github.com/PCODE-pl/M2Energetic/scheduler/helper"
	"github.com/PCODE-pl/M2Energetic/scheduler/overrides"
	"github.com/PCODE-pl/M2Energetic/scheduler/pipeline"
)

var FilterScheduleQueriesIndexes = []int{}

func BuildBlueprint(
	scheduleData Schedule,
	contextOverrides overrides.ContextOverrides,
	redisCachePrefix string,
	cacheHashAlgorithm string,
	isTablesBlacklistEnabled bool,
) (pipeline.PipelineBlueprint, error) {
	filteredOverrides := overrides.ContextOverrides{}
	for k, v := range contextOverrides {
		filteredOverrides[k] = v
	}

	globalInputs := map[string]interface{}{}
	for _, input := range scheduleData.Inputs {
		globalInputs[input.Name] = input.Value
	}
	for k, v := range filteredOverrides {
		globalInputs[k] = v
	}

	// TODO: see if we can optimize out some static parts of this build process

	globalQueries := []*pipeline.QueryData{}
	globalDependants := []pipeline.Dependant{}
	globalResults := map[int][]map[string]interface{}{}
	globalLastQueryIndex := -1

	scheduleQueriesDataByIndex := map[int]ScheduleQuery{}
	for _, q := range scheduleData.Queries {
		if q.Index == nil {
			continue
		}
		if len(FilterScheduleQueriesIndexes) > 0 && !helper.ContainsInt(FilterScheduleQueriesIndexes, *q.Index) {
			continue
		}
		scheduleQueriesDataByIndex[*q.Index] = q
	}

	scheduleQueriesPeriodsQueriesIndexes := []int{}
	scheduleQueriesPeriodsDataByPeriodIndex := map[int]QueriesPeriodTemplate{}
	for idx, period := range scheduleData.QueriesPeriodsTemplates {
		if len(FilterScheduleQueriesIndexes) > 0 && !helper.IntersectInts(period.Indexes, FilterScheduleQueriesIndexes) {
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

		if helper.ContainsInt(scheduleQueriesPeriodsQueriesIndexes, queryIndex) {
			continue
		}
		if queryIndex > globalLastQueryIndex {
			globalLastQueryIndex = queryIndex
		}

		parentQueriesIndexes := scheduleQueryData.ParentIndexes
		if len(parentQueriesIndexes) == 0 {
			builder, err := pipeline.NewSQLBuilder(
				scheduleQueryData.SQLTemplate,
				scheduleQueryData.BindTemplate,
				scheduleQueryData.Placeholders,
				globalInputs,
				globalResults,
			)
			if err != nil {
				return pipeline.PipelineBlueprint{}, fmt.Errorf("sql builder error for query %d: %w", queryIndex, err)
			}
			sqlValue, err := builder.RenderSQL()
			if err != nil {
				return pipeline.PipelineBlueprint{}, fmt.Errorf("sql render error for query %d: %w", queryIndex, err)
			}
			bindValue, err := builder.RenderBind()
			if err != nil {
				return pipeline.PipelineBlueprint{}, fmt.Errorf("bind render error for query %d: %w", queryIndex, err)
			}
			globalQueries = append(globalQueries, &pipeline.QueryData{
				Index:       queryIndex,
				SQLTemplate: scheduleQueryData.SQLTemplate,
				SQL:         sqlValue,
				Bind:        bindValue,
				AllTables:   scheduleQueryData.AllTables,
				AllColumns:  scheduleQueryData.AllColumns,
				ResultType:  scheduleQueryData.ResultType,
				HtmlBlock:   scheduleQueryData.HtmlBlock,
				HasChildren: scheduleQueryData.HasChildren,
			})
		} else {
			globalDependants = append(globalDependants, pipeline.Dependant{
				IsPeriod:       false,
				Index:          queryIndex,
				MissingIndexes: append([]int{}, parentQueriesIndexes...),
				SQLBuilderArgs: pipeline.SQLBuilderArgs{
					SQLTemplate:  scheduleQueryData.SQLTemplate,
					BindTemplate: scheduleQueryData.BindTemplate,
					Placeholders: scheduleQueryData.Placeholders,
				},
				AllTables:   scheduleQueryData.AllTables,
				AllColumns:  scheduleQueryData.AllColumns,
				ResultType:  scheduleQueryData.ResultType,
				HtmlBlock:   scheduleQueryData.HtmlBlock,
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
				if parentQueryIndex == driverIndex || helper.ContainsInt(periodQueriesIndexes, parentQueryIndex) {
					haveOnlyExternalParents = false
					break
				}
			}

			if haveOnlyExternalParents {
				if periodQueryIndex > globalLastQueryIndex {
					globalLastQueryIndex = periodQueryIndex
				}

				globalDependants = append(globalDependants, pipeline.Dependant{
					IsPeriod:       false,
					Index:          periodQueryIndex,
					MissingIndexes: append([]int{}, parentQueriesIndexes...),
					SQLBuilderArgs: pipeline.SQLBuilderArgs{
						SQLTemplate:  scheduleQueryData.SQLTemplate,
						BindTemplate: scheduleQueryData.BindTemplate,
						Placeholders: scheduleQueryData.Placeholders,
					},
					AllTables:   scheduleQueryData.AllTables,
					AllColumns:  scheduleQueryData.AllColumns,
					ResultType:  scheduleQueryData.ResultType,
					HtmlBlock:   scheduleQueryData.HtmlBlock,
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

			periodParentQueriesIndexes = helper.UniqueInts(periodParentQueriesIndexes)
			periodExternalParentQueriesIndexes := []int{}
			for _, parentIndex := range periodParentQueriesIndexes {
				if !helper.ContainsInt(periodQueriesIndexes, parentIndex) {
					periodExternalParentQueriesIndexes = append(periodExternalParentQueriesIndexes, parentIndex)
				}
			}

			templateQueriesData := []pipeline.TemplateQueryData{}
			for _, periodDeferredQueryIndex := range periodDeferredQueriesIndexes {
				scheduleQueryData := scheduleQueriesDataByIndex[periodDeferredQueryIndex]
				templateQueriesData = append(templateQueriesData, pipeline.TemplateQueryData{
					Index:          periodDeferredQueryIndex,
					MissingIndexes: append([]int{}, scheduleQueryData.ParentIndexes...),
					SQLBuilderArgs: pipeline.SQLBuilderArgs{
						SQLTemplate:  scheduleQueryData.SQLTemplate,
						BindTemplate: scheduleQueryData.BindTemplate,
						Placeholders: scheduleQueryData.Placeholders,
					},
					AllTables:   scheduleQueryData.AllTables,
					AllColumns:  scheduleQueryData.AllColumns,
					ResultType:  scheduleQueryData.ResultType,
					HtmlBlock:   scheduleQueryData.HtmlBlock,
					HasChildren: scheduleQueryData.HasChildren,
				})
			}

			globalDependants = append(globalDependants, pipeline.Dependant{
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

	blueprint := pipeline.PipelineBlueprint{
		Queries:                                    globalQueries,
		Dependants:                                 globalDependants,
		GlobalInputs:                               globalInputs,
		RedisCachePrefix:                           redisCachePrefix,
		CacheHashAlgorithm:                         cacheHashAlgorithm,
		IsTablesBlacklistEnabled:                   isTablesBlacklistEnabled,
		BaseLastQueryIndex:                         globalLastQueryIndex,
		HasProductAttributesHtmlBlock:              scheduleData.QueriesAttributes.HasProductAttributesHtmlBlock,
		ProductAttributesHtmlBlockSqlTemplateId:    scheduleData.QueriesAttributes.ProductAttributesHtmlBlockSqlTemplateId,
		HasCategoriesBreadcrumbHtmlBlock:           scheduleData.QueriesAttributes.HasCategoriesBreadcrumbHtmlBlock,
		CategoriesBreadcrumbHtmlBlockSqlTemplateId: scheduleData.QueriesAttributes.CategoriesBreadcrumbHtmlBlockSqlTemplateId,
	}

	return blueprint, nil
}
