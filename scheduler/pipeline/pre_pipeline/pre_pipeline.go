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
	blueprint model.PipelineBlueprint,
) (overrides.CurrentProductData, error) {
	parsedPayload := blueprint.ParsedPayload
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
		SystemEntitiesProvider: blueprint.SystemEntitiesProvider,
	}

	return provider.Provide(ctx, *parsedPayload.StoreID, *parsedPayload.CurrentProductID)
}
