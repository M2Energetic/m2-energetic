package prepipeline

import (
	"bytes"
	"context"
	"database/sql"
	"fmt"
	"sort"
	"text/template"

	"github.com/PCODE-pl/M2Energetic/scheduler/pipeline/model"
)

const ProductAttributesHtmlBlockQuery = "SELECT `main_table`.*, `tdv`.`value` AS `default_value`, `tsv`.`value` AS `store_default_value`, IF(tsv.value_id > 0, tsv.value, tdv.value) AS `value` FROM `{{ .table_prefix }}eav_attribute_option` AS `main_table`" +
	" INNER JOIN `{{ .table_prefix }}eav_attribute_option_value` AS `tdv` ON tdv.option_id = main_table.option_id" +
	" LEFT JOIN `{{ .table_prefix }}eav_attribute_option_value` AS `tsv` ON tsv.option_id = main_table.option_id AND tsv.store_id = '{{ .store_id }}' WHERE (`main_table`.`attribute_id` = '{{ .attribute_id }}') AND (`main_table`.`option_id` IN({{ range $i, $v := .option_ids }}{{ if $i }}, {{ end }}'{{ $v }}'{{ end }})) AND (tdv.store_id = 0) ORDER BY main_table.sort_order ASC, `value` ASC"
const ProductAttributesHtmlBlockCompositeQuery = "SELECT `main_table`.*, `tdv`.`value` AS `default_value`, `tsv`.`value` AS `store_default_value`, IF(tsv.value_id > 0, tsv.value, tdv.value) AS `value` FROM `{{ .table_prefix }}eav_attribute_option` AS `main_table`" +
	" INNER JOIN `{{ .table_prefix }}eav_attribute_option_value` AS `tdv` ON tdv.option_id = main_table.option_id" +
	" LEFT JOIN `{{ .table_prefix }}eav_attribute_option_value` AS `tsv` ON tsv.option_id = main_table.option_id AND tsv.store_id = '{{ .store_id }}' WHERE (`main_table`.`attribute_id` IN ({{ range $i, $v := .attribute_ids }}{{ if $i }}, {{ end }}'{{ $v }}'{{ end }})) AND (`main_table`.`option_id` IN({{ range $i, $v := .option_ids }}{{ if $i }}, {{ end }}'{{ $v }}'{{ end }})) AND (tdv.store_id = 0) ORDER BY main_table.sort_order ASC, `value` ASC"

type productAttributesHTMLBlockQueryData struct {
	AttributeID string
	OptionIDs   []string
	QueryData   *model.QueryData
}

func init() {
	Register(productAttributesHTMLBlock)
}

func productAttributesHTMLBlock(
	ctx context.Context,
	db *sql.DB,
	blueprint model.PipelineBlueprint,
	tasksChan chan<- *model.QueryData,
	prepareQuery PrepareQueryFunc,
) (int, error) {
	if !blueprint.HasProductAttributesHtmlBlock {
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

	attributeQueries, allOptionIDs, err := productAttributesHTMLBlockBuildQueries(
		blueprint,
		currentProductData.AttributeOptionIDs,
		prepareQuery,
	)
	if err != nil {
		return 0, err
	}
	if len(attributeQueries) == 0 || len(allOptionIDs) == 0 {
		return 0, nil
	}

	attributeIDs := make([]string, 0, len(attributeQueries))
	for _, attributeQuery := range attributeQueries {
		attributeIDs = append(attributeIDs, attributeQuery.AttributeID)
	}

	compositeSQL, err := productAttributesHTMLBlockRenderTemplate(
		"product_attributes_html_block_composite_query",
		ProductAttributesHtmlBlockCompositeQuery,
		map[string]interface{}{
			"table_prefix":  blueprint.ParsedPayload.TablePrefix,
			"store_id":      *blueprint.ParsedPayload.StoreID,
			"attribute_ids": attributeIDs,
			"option_ids":    allOptionIDs,
		},
	)
	if err != nil {
		return 0, err
	}

	queryData := &model.QueryData{
		Index:       -1,
		SQLTemplate: ProductAttributesHtmlBlockCompositeQuery,
		SQL:         compositeSQL,
		Bind:        map[string]interface{}{},
		AllColumns:  []string{"option_id"},
		AllTables: []string{
			blueprint.ParsedPayload.TablePrefix + "eav_attribute_option",
			blueprint.ParsedPayload.TablePrefix + "eav_attribute_option_value",
		},
		ResultType: "fetchAll",
		ProcessResult: func(
			queryData *model.QueryData,
			result []map[string]interface{},
			columns []string,
			realSQL string,
			queryTimeSec float64,
			err error,
		) []model.QueryResult {
			return productAttributesHTMLBlockProcessResult(
				attributeQueries,
				queryData,
				result,
				columns,
				realSQL,
				queryTimeSec,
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

func productAttributesHTMLBlockBuildQueries(
	blueprint model.PipelineBlueprint,
	attributeOptionIDs map[string][]string,
	prepareQuery PrepareQueryFunc,
) ([]productAttributesHTMLBlockQueryData, []string, error) {
	attributeIDs := make([]string, 0, len(attributeOptionIDs))
	for attributeID := range attributeOptionIDs {
		attributeIDs = append(attributeIDs, attributeID)
	}
	sort.Strings(attributeIDs)

	allOptionIDsByID := map[string]bool{}
	queries := make([]productAttributesHTMLBlockQueryData, 0, len(attributeIDs))
	for _, attributeID := range attributeIDs {
		optionIDs := productAttributesHTMLBlockQueryOptionIDs(attributeOptionIDs[attributeID])
		if len(optionIDs) == 0 {
			continue
		}
		for _, optionID := range optionIDs {
			if optionID != "" {
				allOptionIDsByID[optionID] = true
			}
		}

		sql, err := productAttributesHTMLBlockRenderTemplate(
			"product_attributes_html_block_query",
			ProductAttributesHtmlBlockQuery,
			map[string]interface{}{
				"table_prefix": blueprint.ParsedPayload.TablePrefix,
				"store_id":     *blueprint.ParsedPayload.StoreID,
				"attribute_id": attributeID,
				"option_ids":   optionIDs,
			},
		)
		if err != nil {
			return nil, nil, err
		}

		queryData := &model.QueryData{
			Index:       -1,
			SQLTemplate: ProductAttributesHtmlBlockQuery,
			SQL:         sql,
			Bind:        map[string]interface{}{},
			AllColumns:  []string{"option_id"},
			AllTables: []string{
				blueprint.ParsedPayload.TablePrefix + "eav_attribute_option",
				blueprint.ParsedPayload.TablePrefix + "eav_attribute_option_value",
			},
			ResultType:      "fetchAll",
			SkipDebugOutput: true,
		}
		if prepareQuery != nil {
			if err := prepareQuery(queryData); err != nil {
				return nil, nil, err
			}
		}

		queries = append(queries, productAttributesHTMLBlockQueryData{
			AttributeID: attributeID,
			OptionIDs:   optionIDs,
			QueryData:   queryData,
		})
	}

	allOptionIDs := make([]string, 0, len(allOptionIDsByID))
	for optionID := range allOptionIDsByID {
		allOptionIDs = append(allOptionIDs, optionID)
	}
	sort.Strings(allOptionIDs)

	return queries, allOptionIDs, nil
}

func productAttributesHTMLBlockRenderTemplate(name string, text string, data map[string]interface{}) (string, error) {
	parsedTemplate, err := template.New(name).Parse(text)
	if err != nil {
		return "", err
	}

	var result bytes.Buffer
	if err := parsedTemplate.Execute(&result, data); err != nil {
		return "", err
	}

	return result.String(), nil
}

func productAttributesHTMLBlockQueryOptionIDs(values []string) []string {
	seen := map[string]bool{}
	result := make([]string, 0, len(values))
	for _, value := range values {
		if value == "" || seen[value] {
			continue
		}
		seen[value] = true
		result = append(result, value)
	}
	sort.Strings(result)
	if len(result) == 0 && len(values) > 0 {
		return []string{""}
	}

	return result
}

func productAttributesHTMLBlockProcessResult(
	attributeQueries []productAttributesHTMLBlockQueryData,
	queryData *model.QueryData,
	result []map[string]interface{},
	columns []string,
	realSQL string,
	queryTimeSec float64,
	err error,
) []model.QueryResult {
	if err != nil {
		return []model.QueryResult{{
			QueryData:    queryData,
			Rows:         result,
			Columns:      columns,
			RealSQL:      realSQL,
			QueryTimeSec: queryTimeSec,
			IsSyntetic:   false,
			Err:          err,
		}}
	}

	rowsByAttributeID := map[string][]map[string]interface{}{}
	for _, row := range result {
		attributeID, ok := row["attribute_id"]
		if !ok {
			continue
		}
		rowsByAttributeID[fmt.Sprint(attributeID)] = append(rowsByAttributeID[fmt.Sprint(attributeID)], row)
	}

	results := make([]model.QueryResult, 0, len(attributeQueries)+1)
	results = append(results, model.QueryResult{
		QueryData:    queryData,
		Rows:         result,
		Columns:      columns,
		RealSQL:      realSQL,
		QueryTimeSec: queryTimeSec,
		IsSyntetic:   false,
		Err:          nil,
	})
	for _, attributeQuery := range attributeQueries {
		rows := rowsByAttributeID[attributeQuery.AttributeID]
		if rows == nil {
			rows = []map[string]interface{}{}
		}
		results = append(results, model.QueryResult{
			QueryData:    attributeQuery.QueryData,
			Rows:         rows,
			Columns:      columns,
			RealSQL:      attributeQuery.QueryData.SQL,
			QueryTimeSec: 0,
			IsSyntetic:   true,
			Err:          nil,
		})
	}

	return results
}
