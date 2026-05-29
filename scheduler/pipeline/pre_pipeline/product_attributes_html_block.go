package prepipeline

import (
	"context"
	"database/sql"
	"fmt"

	"github.com/PCODE-pl/M2Energetic/scheduler/overrides"
	"github.com/PCODE-pl/M2Energetic/scheduler/pipeline/model"
)

func provideCurrentProductData(
	ctx context.Context,
	db *sql.DB,
	systemEntitiesProvider *overrides.SystemEntitiesProvider,
	parsedPayload *overrides.ParsedPayload,
) (overrides.CurrentProductData, error) {
	if parsedPayload == nil {
		return overrides.CurrentProductData{}, fmt.Errorf("parsed payload is required")
	}
	if parsedPayload.StoreID == nil {
		return overrides.CurrentProductData{}, fmt.Errorf("store_id is required")
	}
	if parsedPayload.CurrentProductID == nil {
		return overrides.CurrentProductData{}, fmt.Errorf("current_product_id is required")
	}

	provider := &overrides.CurrentProductProvider{
		DB:                     db,
		TablePrefix:            parsedPayload.TablePrefix,
		SystemEntitiesProvider: systemEntitiesProvider,
	}

	return provider.Provide(ctx, *parsedPayload.StoreID, *parsedPayload.CurrentProductID)
}

func TestFunction(
	ctx context.Context,
	db *sql.DB,
	blueprint model.PipelineBlueprint,
	tasksChan chan<- *model.QueryData,
	prepareQuery func(*model.QueryData) error,
) (int, error) {
	currentProductData, err := provideCurrentProductData(
		ctx,
		db,
		blueprint.SystemEntitiesProvider,
		blueprint.ParsedPayload,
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
		AllColumns: []string{"current_product_id"},
		ResultType: "fetchOne",
		ProcessResult: func(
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
		},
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
