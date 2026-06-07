package prepipeline

import (
	"context"
	"database/sql"
	"fmt"
	"sort"

	"github.com/hoisie/mustache"

	"github.com/PCODE-pl/M2Energetic/scheduler/pipeline/model"
)

// do not reformat this, it's a template
const categoriesBreadcrumbHtmlBlockCompositeSqlTemplate = "SELECT `{{{table_prefix}}}url_rewrite`.* FROM `{{{table_prefix}}}url_rewrite` WHERE (`entity_id` IN ({{{category_ids}}})) AND (`entity_type` IN ('category')) AND (`store_id` IN ({{{store_id}}}))"

var categoryBreadcrumbsHtmlBlockSqlTemplateVariations = map[int]string{
	// do not reformat this, it's a template
	1: "SELECT `{{{table_prefix}}}url_rewrite`.* FROM `{{{table_prefix}}}url_rewrite` WHERE (`entity_id` IN ('{{{category_id}}}')) AND (`entity_type` IN ('category')) AND (`store_id` IN ({{{store_id}}}))",

	// do not reformat this, it's a template
	2: "SELECT `{{{table_prefix}}}url_rewrite`.* FROM `{{{table_prefix}}}url_rewrite` WHERE (`entity_id` IN ('{{{category_id}}}')) AND (`entity_type` IN ('category')) AND (`store_id` IN ({{{store_id}}})) AND (`redirect_type` IN (0))",
}

type categoriesBreadcrumbHTMLBlockQueryData struct {
	CategoryID string
	QueryData  *model.QueryData
}

func init() {
	Register(categoriesBreadcrumbHTMLBlock)
}

func categoriesBreadcrumbHTMLBlock(
	ctx context.Context,
	db *sql.DB,
	blueprint model.PipelineBlueprint,
	tasksChan chan<- *model.QueryData,
	prepareQuery PrepareQueryFunc,
) (int, error) {
	if !blueprint.HasCategoriesBreadcrumbHtmlBlock {
		return 0, nil
	}

	currentProductData, err := provideCurrentProductData(
		ctx,
		db,
		blueprint,
	)
	if err != nil {
		return 0, err
	}

	urlRewriteQueries, err := categoriesBreadcrumbHTMLBlockBuildQueries(
		blueprint,
		currentProductData.CategoriesPaths,
		prepareQuery,
	)
	if err != nil {
		return 0, err
	}
	if len(urlRewriteQueries) == 0 {
		return 0, nil
	}

	categoryIDs := make([]string, 0, len(urlRewriteQueries))
	for _, urlRewriteQuery := range urlRewriteQueries {
		categoryIDs = append(categoryIDs, urlRewriteQuery.CategoryID)
	}

	compositeSQL, err := categoriesBreadcrumbHTMLBlockRenderTemplate(
		categoriesBreadcrumbHtmlBlockCompositeSqlTemplate,
		map[string]interface{}{
			"table_prefix": blueprint.ParsedPayload.TablePrefix,
			"store_id":     *blueprint.ParsedPayload.StoreID,
			"category_ids": stringList(categoryIDs),
		},
	)
	if err != nil {
		return 0, err
	}

	queryData := &model.QueryData{
		Index:       -1,
		SQLTemplate: categoriesBreadcrumbHtmlBlockCompositeSqlTemplate,
		SQL:         compositeSQL,
		Bind:        map[string]interface{}{},
		AllColumns:  []string{"entity_id"},
		AllTables: []string{
			blueprint.ParsedPayload.TablePrefix + "url_rewrite",
		},
		ResultType: "fetchAll",
		ProcessResult: func(
			result []map[string]interface{},
			columns []string,
			err error,
		) []model.QueryResult {
			return categoriesBreadcrumbHTMLBlockProcessResult(
				urlRewriteQueries,
				result,
				columns,
				err,
			)
		},
		SkipPartCache: true,
	}

	if prepareQuery != nil {
		if err := prepareQuery(queryData); err != nil {
			return 0, err
		}
	}

	tasksChan <- queryData

	return 1, nil
}

func categoriesBreadcrumbHTMLBlockBuildQueries(
	blueprint model.PipelineBlueprint,
	categoriesPaths map[int64][]string,
	prepareQuery PrepareQueryFunc,
) ([]categoriesBreadcrumbHTMLBlockQueryData, error) {
	categoryIDsByID := map[string]bool{}
	for _, categoryPath := range categoriesPaths {
		for _, categoryID := range categoryPath {
			if categoryID == "" {
				continue
			}
			categoryIDsByID[categoryID] = true
		}
	}

	categoryIDs := make([]string, 0, len(categoryIDsByID))
	for categoryID := range categoryIDsByID {
		categoryIDs = append(categoryIDs, categoryID)
	}
	sort.Strings(categoryIDs)

	queries := make([]categoriesBreadcrumbHTMLBlockQueryData, 0, len(categoryIDs))

	sqlTemplateId := blueprint.CategoriesBreadcrumbHtmlBlockSqlTemplateId
	sqlTemplate, ok := categoryBreadcrumbsHtmlBlockSqlTemplateVariations[sqlTemplateId]
	if !ok {
		return nil, fmt.Errorf("invalid categories breadcrumb html block sql template id: %d", sqlTemplateId)
	}

	for _, categoryID := range categoryIDs {
		sql, err := categoriesBreadcrumbHTMLBlockRenderTemplate(
			sqlTemplate,
			map[string]interface{}{
				"table_prefix": blueprint.ParsedPayload.TablePrefix,
				"store_id":     *blueprint.ParsedPayload.StoreID,
				"category_id":  categoryID,
			},
		)
		if err != nil {
			return nil, err
		}

		queryData := &model.QueryData{
			Index:       -1,
			SQLTemplate: sqlTemplate,
			SQL:         sql,
			Bind:        map[string]interface{}{},
			AllColumns:  []string{"entity_id"},
			AllTables: []string{
				blueprint.ParsedPayload.TablePrefix + "url_rewrite",
			},
			ResultType:  "fetchAll",
			WasExecuted: false,
		}
		if prepareQuery != nil {
			if err := prepareQuery(queryData); err != nil {
				return nil, err
			}
		}

		queries = append(queries, categoriesBreadcrumbHTMLBlockQueryData{
			CategoryID: categoryID,
			QueryData:  queryData,
		})
	}

	return queries, nil
}

func categoriesBreadcrumbHTMLBlockRenderTemplate(text string, data map[string]interface{}) (string, error) {
	return mustache.Render(text, data), nil
}

func categoriesBreadcrumbHTMLBlockProcessResult(
	urlRewriteQueries []categoriesBreadcrumbHTMLBlockQueryData,
	result []map[string]interface{},
	columns []string,
	err error,
) []model.QueryResult {
	if err != nil {
		return nil
	}

	rowsByCategoryID := map[string][]map[string]interface{}{}
	for _, row := range result {
		entityID, ok := row["entity_id"]
		if !ok {
			continue
		}
		rowsByCategoryID[fmt.Sprint(entityID)] = append(rowsByCategoryID[fmt.Sprint(entityID)], row)
	}

	results := make([]model.QueryResult, 0, len(urlRewriteQueries)+1)

	for _, urlRewriteQuery := range urlRewriteQueries {
		rows := rowsByCategoryID[urlRewriteQuery.CategoryID]
		if rows == nil {
			rows = []map[string]interface{}{}
		}
		results = append(results, model.QueryResult{
			QueryData:    urlRewriteQuery.QueryData,
			Rows:         rows,
			Columns:      columns,
			RealSQL:      urlRewriteQuery.QueryData.SQL,
			QueryTimeSec: 0, // TODO: set real query time
			IsSyntetic:   true,
			Err:          nil,
		})
	}

	return results
}
