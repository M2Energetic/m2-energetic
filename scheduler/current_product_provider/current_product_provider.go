package current_product_provider

import (
	"context"
	"database/sql"
	"errors"
	"fmt"
	"strconv"
	"strings"

	"github.com/PCODE-pl/M2Energetic/scheduler/magento_utils"
	"github.com/PCODE-pl/M2Energetic/scheduler/system_entities_provider"
	"github.com/PCODE-pl/M2Energetic/scheduler/trigger_payload"
)

type CurrentProductProvider struct {
	DB                     *sql.DB
	TablePrefix            string
	SystemEntitiesProvider *system_entities_provider.SystemEntitiesProvider

	cache *CurrentProductData
}

type CurrentProductData struct {
	EntityID                      int64               `json:"entity_id"`
	ProductType                   string              `json:"product_type"`
	SKU                           string              `json:"sku"`
	AttributesIDsPerBackend       map[string][]string `json:"attributes_ids_per_backend"`
	ManufacturerAttributeOptionID int64               `json:"manufacturer_attribute_option_id"`
	CategoriesIDs                 []int64             `json:"categories_ids"`
	CategoriesPaths               map[int64][]string  `json:"categories_paths"`
}

type currentProductBaseData struct {
	AttributeSetID int64
	ProductType    string
	SKU            string
}

func (provider *CurrentProductProvider) Provide(ctx context.Context, storeID int64, productID int64) (CurrentProductData, error) {
	if provider == nil || provider.DB == nil {
		return CurrentProductData{}, fmt.Errorf("db is required")
	}
	if provider.cache != nil {
		return *provider.cache, nil
	}

	baseData, err := provider.getBaseData(ctx, productID)
	if err != nil {
		return CurrentProductData{}, err
	}
	categoriesIDs, categoriesPaths, err := provider.getCategoriesPaths(ctx, storeID, productID)
	if err != nil {
		return CurrentProductData{}, err
	}
	attributesIDsPerBackend, err := provider.getAttributesIDsPerBackend(ctx, baseData.AttributeSetID)
	if err != nil {
		return CurrentProductData{}, err
	}
	manufacturerAttributeOptionID, err := provider.getProductAttributeOptionID(
		ctx,
		0,
		system_entities_provider.SystemProductAttributeCodeManufacturer,
		productID,
	)
	if err != nil {
		return CurrentProductData{}, err
	}

	data := CurrentProductData{
		EntityID:                      productID,
		ProductType:                   baseData.ProductType,
		SKU:                           baseData.SKU,
		AttributesIDsPerBackend:       attributesIDsPerBackend,
		ManufacturerAttributeOptionID: manufacturerAttributeOptionID,
		CategoriesIDs:                 categoriesIDs,
		CategoriesPaths:               categoriesPaths,
	}
	provider.cache = &data

	return data, nil
}

func (data CurrentProductData) ToOverrides() map[string]interface{} {
	overrides := map[string]interface{}{}
	overrides["any.entity_id.current_product"] = data.EntityID

	for backendType, attributesIDs := range data.AttributesIDsPerBackend {
		overrides["any.attributes_ids.current_product_"+backendType+"_attributes_ids"] = attributesIDs
	}

	overrides["any.option_id.current_product_manufacturer_attribute_option_id"] = data.ManufacturerAttributeOptionID
	overrides["any.categories_ids.current_product_categories_ids"] = data.CategoriesIDs
	for i, categoryID := range data.CategoriesIDs {
		overrides[fmt.Sprintf("any.categories_ids.current_product_category_%d_paths", i)] = data.CategoriesPaths[categoryID]
	}

	return overrides
}

func UpdateTriggerPayloadWithCurrentProduct(payload map[string]interface{}, data CurrentProductData) map[string]interface{} {
	if payload == nil {
		payload = map[string]interface{}{}
	}
	for key, value := range data.ToOverrides() {
		payload[key] = value
	}

	return payload
}

func ApplyCurrentProductOverrides(ctx context.Context, db *sql.DB, overrides map[string]interface{}, productID *int64, tablePrefix string) error {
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
	storeID, err := trigger_payload.PayloadInt64Value(storeIDRaw, "any.current_store_id")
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

func (provider *CurrentProductProvider) getBaseData(ctx context.Context, productID int64) (currentProductBaseData, error) {
	catalogProductEntityTable, err := magento_utils.MagentoTableName(provider.TablePrefix, "catalog_product_entity")
	if err != nil {
		return currentProductBaseData{}, err
	}

	var attributeSetID sql.NullInt64
	var productType sql.NullString
	var sku sql.NullString
	err = provider.DB.QueryRowContext(
		ctx,
		fmt.Sprintf(
			"SELECT attribute_set_id, type_id, sku FROM %s WHERE entity_id = ? -- initiator: M2Energetic scheduler",
			catalogProductEntityTable,
		),
		productID,
	).Scan(&attributeSetID, &productType, &sku)
	if errors.Is(err, sql.ErrNoRows) {
		return currentProductBaseData{}, nil
	}
	if err != nil {
		return currentProductBaseData{}, err
	}

	result := currentProductBaseData{}
	if attributeSetID.Valid {
		result.AttributeSetID = attributeSetID.Int64
	}
	if productType.Valid {
		result.ProductType = productType.String
	}
	if sku.Valid {
		result.SKU = sku.String
	}

	return result, nil
}

func (provider *CurrentProductProvider) getAttributesIDsPerBackend(ctx context.Context, attributeSetID int64) (map[string][]string, error) {
	eavEntityAttributeTable, err := magento_utils.MagentoTableName(provider.TablePrefix, "eav_entity_attribute")
	if err != nil {
		return nil, err
	}
	eavAttributeTable, err := magento_utils.MagentoTableName(provider.TablePrefix, "eav_attribute")
	if err != nil {
		return nil, err
	}

	rows, err := provider.DB.QueryContext(
		ctx,
		fmt.Sprintf(
			"SELECT ea.backend_type, GROUP_CONCAT(ea.attribute_id ORDER BY ea.attribute_id SEPARATOR ',') AS attribute_ids FROM %s AS eea JOIN %s AS ea ON ea.attribute_id = eea.attribute_id WHERE eea.attribute_set_id = ? AND ea.entity_type_id = ? AND ea.backend_type <> 'static' GROUP BY ea.backend_type -- initiator: M2Energetic scheduler",
			eavEntityAttributeTable,
			eavAttributeTable,
		),
		attributeSetID,
		system_entities_provider.SystemEntityTypeIDProduct,
	)
	if err != nil {
		return nil, err
	}
	defer rows.Close()

	result := map[string][]string{}
	for rows.Next() {
		var backendType string
		var attributeIDs sql.NullString
		if err := rows.Scan(&backendType, &attributeIDs); err != nil {
			return nil, err
		}
		result[backendType] = magento_utils.SplitCommaSeparatedValues(attributeIDs.String)
	}
	if err := rows.Err(); err != nil {
		return nil, err
	}

	return result, nil
}

func (provider *CurrentProductProvider) getProductAttributeOptionID(
	ctx context.Context,
	storeID int64,
	attributeCode string,
	productID int64,
) (int64, error) {
	systemEntitiesProvider := provider.SystemEntitiesProvider
	if systemEntitiesProvider == nil {
		systemEntitiesProvider = &system_entities_provider.SystemEntitiesProvider{
			DB:          provider.DB,
			TablePrefix: provider.TablePrefix,
		}
	}

	systemEntities, err := systemEntitiesProvider.Provide(ctx)
	if err != nil {
		return 0, err
	}
	attributeID, ok := systemEntities.Attributes.Product[attributeCode]
	if !ok {
		return 0, fmt.Errorf("product attribute %q not found in system entities", attributeCode)
	}

	catalogProductEntityIntTable, err := magento_utils.MagentoTableName(provider.TablePrefix, "catalog_product_entity_int")
	if err != nil {
		return 0, err
	}

	var value sql.NullInt64
	err = provider.DB.QueryRowContext(
		ctx,
		fmt.Sprintf(
			"SELECT value FROM %s WHERE store_id = ? AND attribute_id = ? AND entity_id = ? -- initiator: M2Energetic scheduler",
			catalogProductEntityIntTable,
		),
		storeID,
		attributeID,
		productID,
	).Scan(&value)
	if errors.Is(err, sql.ErrNoRows) {
		return 0, nil
	}
	if err != nil {
		return 0, err
	}
	if !value.Valid {
		return 0, nil
	}

	return value.Int64, nil
}

func (provider *CurrentProductProvider) getCategoriesPaths(ctx context.Context, storeID int64, productID int64) ([]int64, map[int64][]string, error) {
	catalogCategoryProductTable, err := magento_utils.MagentoTableName(provider.TablePrefix, "catalog_category_product")
	if err != nil {
		return nil, nil, err
	}

	var categoryIDsRaw sql.NullString
	err = provider.DB.QueryRowContext(
		ctx,
		fmt.Sprintf(
			"SELECT GROUP_CONCAT(category_id SEPARATOR ',') AS category_ids FROM %s WHERE product_id = ? -- initiator: M2Energetic scheduler",
			catalogCategoryProductTable,
		),
		productID,
	).Scan(&categoryIDsRaw)
	if errors.Is(err, sql.ErrNoRows) {
		categoryIDsRaw.Valid = true
		categoryIDsRaw.String = ""
	} else if err != nil {
		return nil, nil, err
	}

	categoryIDs := magento_utils.SplitCommaSeparatedValues(categoryIDsRaw.String)
	categoryRows := []currentProductCategoryRow{}
	if len(categoryIDs) > 0 {
		catalogCategoryEntityTable, err := magento_utils.MagentoTableName(provider.TablePrefix, "catalog_category_entity")
		if err != nil {
			return nil, nil, err
		}

		args := make([]interface{}, 0, len(categoryIDs))
		for _, categoryID := range categoryIDs {
			args = append(args, categoryID)
		}

		rows, err := provider.DB.QueryContext(
			ctx,
			fmt.Sprintf(
				"SELECT entity_id, path FROM %s WHERE entity_id IN (%s) -- initiator: M2Energetic scheduler",
				catalogCategoryEntityTable,
				magento_utils.SqlPlaceholders(len(categoryIDs)),
			),
			args...,
		)
		if err != nil {
			return nil, nil, err
		}
		defer rows.Close()

		for rows.Next() {
			var row currentProductCategoryRow
			if err := rows.Scan(&row.EntityID, &row.Path); err != nil {
				return nil, nil, err
			}
			categoryRows = append(categoryRows, row)
		}
		if err := rows.Err(); err != nil {
			return nil, nil, err
		}
	}

	rootCategoryID, err := provider.getStoreRootCategoryID(ctx, storeID)
	if err != nil {
		return nil, nil, err
	}

	resultIDs := make([]int64, 0, len(categoryRows))
	resultPaths := map[int64][]string{}
	for _, row := range categoryRows {
		resultIDs = append(resultIDs, row.EntityID)
		resultPaths[row.EntityID] = categoryPathAfterRoot(row.Path, rootCategoryID)
	}

	return resultIDs, resultPaths, nil
}

func (provider *CurrentProductProvider) getStoreRootCategoryID(ctx context.Context, storeID int64) (int64, error) {
	storeTable, err := magento_utils.MagentoTableName(provider.TablePrefix, "store")
	if err != nil {
		return 0, err
	}
	storeGroupTable, err := magento_utils.MagentoTableName(provider.TablePrefix, "store_group")
	if err != nil {
		return 0, err
	}

	var rootCategoryID sql.NullInt64
	err = provider.DB.QueryRowContext(
		ctx,
		fmt.Sprintf(
			"SELECT sg.root_category_id FROM %s AS s JOIN %s AS sg ON sg.group_id = s.group_id WHERE s.store_id = ? -- initiator: M2Energetic scheduler",
			storeTable,
			storeGroupTable,
		),
		storeID,
	).Scan(&rootCategoryID)
	if errors.Is(err, sql.ErrNoRows) {
		return 0, nil
	}
	if err != nil {
		return 0, err
	}
	if !rootCategoryID.Valid {
		return 0, nil
	}

	return rootCategoryID.Int64, nil
}

type currentProductCategoryRow struct {
	EntityID int64
	Path     string
}

func categoryPathAfterRoot(path string, rootCategoryID int64) []string {
	parts := strings.Split(path, "/")
	rootCategoryIDString := strconv.FormatInt(rootCategoryID, 10)
	for len(parts) > 0 {
		if parts[0] == rootCategoryIDString {
			parts = parts[1:]
			break
		}
		parts = parts[1:]
	}

	return parts
}
