package prepipeline

import (
	"context"
	"database/sql"

	"github.com/PCODE-pl/M2Energetic/scheduler/pipeline/model"
)

const ProductAttributesHtmlBlockQuery = "SELECT `main_table`.*, `tdv`.`value` AS `default_value`, `tsv`.`value` AS `store_default_value`, IF(tsv.value_id > 0, tsv.value, tdv.value) AS `value` FROM `{table_prefix}eav_attribute_option` AS `main_table`" +
	" INNER JOIN `{table_prefix}eav_attribute_option_value` AS `tdv` ON tdv.option_id = main_table.option_id" +
	" LEFT JOIN `{table_prefix}eav_attribute_option_value` AS `tsv` ON tsv.option_id = main_table.option_id AND tsv.store_id = '2' WHERE (`main_table`.`attribute_id` = '135') AND (`main_table`.`option_id` IN('9', '16', '5', '11')) AND (tdv.store_id = 0) ORDER BY main_table.sort_order ASC, `value` ASC"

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

	queryData := &model.QueryData{
		Index:       -1,
		SQLTemplate: "SELECT :entity_id AS current_product_id -- initiator: M2Energetic scheduler prepipeline POC",
		SQL:         "SELECT :entity_id AS current_product_id -- initiator: M2Energetic scheduler prepipeline POC",
		Bind: map[string]interface{}{
			"entity_id": currentProductData.EntityID,
		},
		AllColumns:    []string{"current_product_id"},
		ResultType:    "fetchOne",
		ProcessResult: productAttributesHTMLBlockProcessResult,
		// SkipPartCache: true,
	}

	if prepareQuery != nil {
		if err := prepareQuery(queryData); err != nil {
			return 0, err
		}
	}

	tasksChan <- queryData

	return 1, nil
}

func productAttributesHTMLBlockProcessResult(
	queryData *model.QueryData,
	result []map[string]interface{},
	columns []string,
	realSQL string,
	err error,
) []model.QueryResult {
	return []model.QueryResult{
		{
			QueryData:  queryData,
			Rows:       result,
			Columns:    columns,
			RealSQL:    realSQL,
			IsSyntetic: false,
			Err:        err,
		},
	}
}
