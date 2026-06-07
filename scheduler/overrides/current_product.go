package overrides

import (
	"context"
	"database/sql"
	"errors"
	"fmt"
	"strconv"
	"strings"

	schedulerdb "github.com/PCODE-pl/M2Energetic/scheduler/db"
	"github.com/PCODE-pl/M2Energetic/scheduler/magento"
)

type CurrentProductProvider struct {
	DB                     *sql.DB
	TablePrefix            string
	SchemaType             string
	SystemEntitiesProvider *SystemEntitiesProvider

	cache *CurrentProductData
}

type CurrentProductData struct {
	EntityID                      int64               `json:"entity_id"`
	ProductType                   string              `json:"product_type"`
	SKU                           string              `json:"sku"`
	AttributesIDsPerBackend       map[string][]string `json:"attributes_ids_per_backend"`
	AttributeOptionIDs            map[string][]string `json:"attribute_option_ids"`
	ConfigurableSwatchOptionIDs   []string            `json:"configurable_swatch_option_ids"`
	ManufacturerAttributeOptionID int64               `json:"manufacturer_attribute_option_id"`
	CategoriesIDs                 []int64             `json:"categories_ids"`
	CategoriesPaths               map[int64][]string  `json:"categories_paths"`
}

type currentProductBaseData struct {
	AttributeSetID int64
	ProductType    string
	SKU            string
}

type currentProductEntityFields struct {
	ProductIdentifierField string
	ProductLinkField       string
}

func (provider *CurrentProductProvider) Provide(ctx context.Context, storeID int64, productID int64) (CurrentProductData, error) {
	if provider == nil || provider.DB == nil {
		return CurrentProductData{}, fmt.Errorf("db is required")
	}
	if provider.SystemEntitiesProvider == nil {
		provider.SystemEntitiesProvider = &SystemEntitiesProvider{
			DB:          provider.DB,
			TablePrefix: provider.TablePrefix,
		}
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
	attributeOptionIDs, err := provider.getFrontendAttributeOptionIDs(ctx, storeID, productID, baseData.AttributeSetID)
	if err != nil {
		return CurrentProductData{}, err
	}
	configurableSwatchOptionIDs, err := provider.getConfigurableSwatchOptionIDs(ctx, storeID, productID)
	if err != nil {
		return CurrentProductData{}, err
	}
	manufacturerAttributeOptionID, err := provider.getProductAttributeOptionID(
		ctx,
		0,
		SystemProductAttributeCodeManufacturer,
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
		AttributeOptionIDs:            attributeOptionIDs,
		ConfigurableSwatchOptionIDs:   configurableSwatchOptionIDs,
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

	// we don't have this override "any.option_ids.current_product_attribute_XXX_option_ids"
	/* for attributeID, optionIDs := range data.AttributeOptionIDs {
	 	overrides["any.option_ids.current_product_attribute_"+attributeID+"_option_ids"] = optionIDs
	} */

	if len(data.ConfigurableSwatchOptionIDs) > 0 {
		overrides["any.option_ids.current_product_configurable_swatch_option_ids"] = data.ConfigurableSwatchOptionIDs
	}

	overrides["any.option_id.current_product_manufacturer_attribute_option_id"] = data.ManufacturerAttributeOptionID
	overrides["any.categories_ids.current_product_categories_ids"] = data.CategoriesIDs
	for i, categoryID := range data.CategoriesIDs {
		overrides[fmt.Sprintf("any.categories_ids.current_product_category_%d_paths", i)] = data.CategoriesPaths[categoryID]
	}

	return overrides
}

func updateTriggerPayloadWithCurrentProduct(payload map[string]interface{}, data CurrentProductData) map[string]interface{} {
	if payload == nil {
		payload = map[string]interface{}{}
	}
	for key, value := range data.ToOverrides() {
		payload[key] = value
	}

	return payload
}

func ApplyCurrentProductOverrides(ctx context.Context, db *sql.DB, systemEntitiesProvider *SystemEntitiesProvider, overrides map[string]interface{}, parsedPayload *ParsedPayload) error {
	productID := parsedPayload.CurrentProductID
	if productID == nil {
		return nil
	}
	if *productID <= 0 {
		return fmt.Errorf("product_id must be greater than 0")
	}

	storeID := parsedPayload.StoreID
	if storeID == nil {
		return nil
	}
	if *storeID <= 0 {
		return fmt.Errorf("store_id must be greater than 0")
	}

	provider := &CurrentProductProvider{
		DB:                     db,
		TablePrefix:            parsedPayload.TablePrefix,
		SchemaType:             parsedPayload.SchemaType,
		SystemEntitiesProvider: systemEntitiesProvider,
	}
	currentProductData, err := provider.Provide(ctx, *storeID, *productID)
	if err != nil {
		return err
	}

	parsedPayload.ProductType = currentProductData.ProductType

	for key, value := range currentProductData.ToOverrides() {
		overrides[key] = value
	}

	return nil
}

func (provider *CurrentProductProvider) getBaseData(ctx context.Context, productID int64) (currentProductBaseData, error) {
	catalogProductEntityTable, err := magento.MagentoTableName(provider.TablePrefix, "catalog_product_entity")
	if err != nil {
		return currentProductBaseData{}, err
	}
	entityFields := currentProductEntityFieldsForSchemaType(provider.SchemaType)

	var attributeSetID sql.NullInt64
	var productType sql.NullString
	var sku sql.NullString
	err = schedulerdb.QueryRowContext(
		ctx,
		provider.DB,
		fmt.Sprintf(
			`
				SELECT attribute_set_id, type_id, sku
				FROM %s
				WHERE %s = ?
				-- initiator: M2Energetic scheduler
			`,
			catalogProductEntityTable,
			entityFields.ProductIdentifierField,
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
	eavEntityAttributeTable, err := magento.MagentoTableName(provider.TablePrefix, "eav_entity_attribute")
	if err != nil {
		return nil, err
	}
	eavAttributeTable, err := magento.MagentoTableName(provider.TablePrefix, "eav_attribute")
	if err != nil {
		return nil, err
	}

	rows, err := schedulerdb.QueryContext(
		ctx,
		provider.DB,
		fmt.Sprintf(
			`
				SELECT
					ea.backend_type,
					GROUP_CONCAT(ea.attribute_id ORDER BY ea.attribute_id SEPARATOR ',') AS attribute_ids
				FROM %s AS eea
				JOIN %s AS ea ON ea.attribute_id = eea.attribute_id
				WHERE eea.attribute_set_id = ?
					AND ea.entity_type_id = ?
					AND ea.backend_type <> 'static'
				GROUP BY ea.backend_type
				-- initiator: M2Energetic scheduler
			`,
			eavEntityAttributeTable,
			eavAttributeTable,
		),
		attributeSetID,
		SystemEntityTypeIDProduct,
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
		result[backendType] = magento.SplitCommaSeparatedValues(attributeIDs.String)
	}
	if err := rows.Err(); err != nil {
		return nil, err
	}

	return result, nil
}

func (provider *CurrentProductProvider) getFrontendAttributeOptionIDs(ctx context.Context, storeID int64, productID int64, attributeSetID int64) (map[string][]string, error) {
	catalogProductEntityTable, err := magento.MagentoTableName(provider.TablePrefix, "catalog_product_entity")
	if err != nil {
		return nil, err
	}
	eavEntityAttributeTable, err := magento.MagentoTableName(provider.TablePrefix, "eav_entity_attribute")
	if err != nil {
		return nil, err
	}
	eavAttributeTable, err := magento.MagentoTableName(provider.TablePrefix, "eav_attribute")
	if err != nil {
		return nil, err
	}
	catalogEAVAttributeTable, err := magento.MagentoTableName(provider.TablePrefix, "catalog_eav_attribute")
	if err != nil {
		return nil, err
	}
	catalogProductEntityIntTable, err := magento.MagentoTableName(provider.TablePrefix, "catalog_product_entity_int")
	if err != nil {
		return nil, err
	}
	catalogProductEntityTextTable, err := magento.MagentoTableName(provider.TablePrefix, "catalog_product_entity_text")
	if err != nil {
		return nil, err
	}
	catalogProductEntityVarcharTable, err := magento.MagentoTableName(provider.TablePrefix, "catalog_product_entity_varchar")
	if err != nil {
		return nil, err
	}
	entityFields := currentProductEntityFieldsForSchemaType(provider.SchemaType)

	rows, err := schedulerdb.QueryContext(
		ctx,
		provider.DB,
		fmt.Sprintf(
			`
				SELECT
					ea.attribute_id,
					values_by_attribute.value
				FROM %s AS eea
				JOIN %s AS ea ON ea.attribute_id = eea.attribute_id
				JOIN %s AS cea ON cea.attribute_id = ea.attribute_id
				LEFT JOIN (
					%s
					UNION ALL
					%s
					UNION ALL
					%s
				) AS values_by_attribute ON values_by_attribute.attribute_id = ea.attribute_id
				WHERE eea.attribute_set_id = ?
					AND ea.entity_type_id = ?
					AND cea.is_visible_on_front = 1
					AND ea.frontend_input IN ('select', 'multiselect')
				ORDER BY ea.attribute_id
				-- initiator: M2Energetic scheduler
			`,
			eavEntityAttributeTable,
			eavAttributeTable,
			catalogEAVAttributeTable,
			currentProductFrontendAttributeValueSelectSQL(catalogProductEntityIntTable, catalogProductEntityTable, entityFields),
			currentProductFrontendAttributeValueSelectSQL(catalogProductEntityTextTable, catalogProductEntityTable, entityFields),
			currentProductFrontendAttributeValueSelectSQL(catalogProductEntityVarcharTable, catalogProductEntityTable, entityFields),
		),
		storeID,
		productID,
		storeID,
		storeID,
		productID,
		storeID,
		storeID,
		productID,
		storeID,
		attributeSetID,
		SystemEntityTypeIDProduct,
	)
	if err != nil {
		return nil, err
	}
	defer rows.Close()

	result := map[string][]string{}
	for rows.Next() {
		var attributeID int64
		var value sql.NullString
		if err := rows.Scan(&attributeID, &value); err != nil {
			return nil, err
		}
		optionIDs := []string{""}
		if value.Valid && value.String != "" {
			optionIDs = magento.SplitCommaSeparatedValues(value.String)
		}
		if len(optionIDs) == 0 {
			optionIDs = []string{""}
		}
		result[strconv.FormatInt(attributeID, 10)] = optionIDs
	}
	if err := rows.Err(); err != nil {
		return nil, err
	}

	return result, nil
}

func (provider *CurrentProductProvider) getConfigurableSwatchOptionIDs(ctx context.Context, storeID int64, productID int64) ([]string, error) {
	catalogProductEntityTable, err := magento.MagentoTableName(provider.TablePrefix, "catalog_product_entity")
	if err != nil {
		return nil, err
	}
	catalogProductSuperAttributeTable, err := magento.MagentoTableName(provider.TablePrefix, "catalog_product_super_attribute")
	if err != nil {
		return nil, err
	}
	catalogProductSuperLinkTable, err := magento.MagentoTableName(provider.TablePrefix, "catalog_product_super_link")
	if err != nil {
		return nil, err
	}
	catalogProductEntityIntTable, err := magento.MagentoTableName(provider.TablePrefix, "catalog_product_entity_int")
	if err != nil {
		return nil, err
	}
	entityFields := currentProductEntityFieldsForSchemaType(provider.SchemaType)

	rows, err := schedulerdb.QueryContext(
		ctx,
		provider.DB,
		fmt.Sprintf(
			`
				SELECT COALESCE(store_value.value, default_value.value) AS option_id
				FROM %s AS super_attribute
				INNER JOIN %s AS parent_product
					ON parent_product.%s = super_attribute.product_id
				INNER JOIN %s AS product_link
					ON product_link.parent_id = parent_product.%s
				INNER JOIN %s AS child_product
					ON child_product.%s = product_link.product_id
				LEFT JOIN %s AS default_value
					ON default_value.%s = child_product.%s
					AND default_value.attribute_id = super_attribute.attribute_id
					AND default_value.store_id = 0
				LEFT JOIN %s AS store_value
					ON store_value.%s = child_product.%s
					AND store_value.attribute_id = super_attribute.attribute_id
					AND store_value.store_id = ?
				WHERE parent_product.%s = ?
					AND COALESCE(store_value.value, default_value.value) IS NOT NULL
				ORDER BY
					product_link.product_id ASC,
					super_attribute.position ASC,
					super_attribute.product_super_attribute_id ASC
				-- initiator: M2Energetic scheduler
			`,
			catalogProductSuperAttributeTable,
			catalogProductEntityTable,
			entityFields.ProductLinkField,
			catalogProductSuperLinkTable,
			entityFields.ProductLinkField,
			catalogProductEntityTable,
			entityFields.ProductIdentifierField,
			catalogProductEntityIntTable,
			entityFields.ProductLinkField,
			entityFields.ProductLinkField,
			catalogProductEntityIntTable,
			entityFields.ProductLinkField,
			entityFields.ProductLinkField,
			entityFields.ProductIdentifierField,
		),
		storeID,
		productID,
	)
	if err != nil {
		return nil, err
	}
	defer rows.Close()

	result := []string{}
	seen := map[string]bool{}
	for rows.Next() {
		var optionID sql.NullString
		if err := rows.Scan(&optionID); err != nil {
			return nil, err
		}
		if !optionID.Valid || optionID.String == "" {
			continue
		}
		if seen[optionID.String] {
			continue
		}
		seen[optionID.String] = true
		result = append(result, optionID.String)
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
		systemEntitiesProvider = &SystemEntitiesProvider{
			DB:          provider.DB,
			TablePrefix: provider.TablePrefix,
		}
	}

	systemEntities, err := systemEntitiesProvider.Provide(ctx, storeID)
	if err != nil {
		return 0, err
	}
	attributeID, ok := systemEntities.Attributes.Product[attributeCode]
	if !ok {
		return 0, fmt.Errorf("product attribute %q not found in system entities", attributeCode)
	}

	catalogProductEntityIntTable, err := magento.MagentoTableName(provider.TablePrefix, "catalog_product_entity_int")
	if err != nil {
		return 0, err
	}
	catalogProductEntityTable, err := magento.MagentoTableName(provider.TablePrefix, "catalog_product_entity")
	if err != nil {
		return 0, err
	}
	entityFields := currentProductEntityFieldsForSchemaType(provider.SchemaType)

	var value sql.NullInt64
	err = schedulerdb.QueryRowContext(
		ctx,
		provider.DB,
		fmt.Sprintf(
			`
				SELECT product_value.value
				FROM %s AS product_value
				JOIN %s AS product_entity
					ON product_entity.%s = product_value.%s
				WHERE product_value.store_id = ?
					AND product_value.attribute_id = ?
					AND product_entity.%s = ?
				-- initiator: M2Energetic scheduler
			`,
			catalogProductEntityIntTable,
			catalogProductEntityTable,
			entityFields.ProductLinkField,
			entityFields.ProductLinkField,
			entityFields.ProductIdentifierField,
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
	catalogCategoryProductTable, err := magento.MagentoTableName(provider.TablePrefix, "catalog_category_product")
	if err != nil {
		return nil, nil, err
	}

	var categoryIDsRaw sql.NullString
	err = schedulerdb.QueryRowContext(
		ctx,
		provider.DB,
		fmt.Sprintf(
			`
				SELECT GROUP_CONCAT(category_id SEPARATOR ',') AS category_ids
				FROM %s
				WHERE product_id = ?
				-- initiator: M2Energetic scheduler
			`,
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

	categoryIDs := magento.SplitCommaSeparatedValues(categoryIDsRaw.String)
	categoryRows := []currentProductCategoryRow{}
	if len(categoryIDs) > 0 {
		catalogCategoryEntityTable, err := magento.MagentoTableName(provider.TablePrefix, "catalog_category_entity")
		if err != nil {
			return nil, nil, err
		}

		args := make([]interface{}, 0, len(categoryIDs))
		for _, categoryID := range categoryIDs {
			args = append(args, categoryID)
		}

		rows, err := schedulerdb.QueryContext(
			ctx,
			provider.DB,
			fmt.Sprintf(
				`
					SELECT entity_id, path
					FROM %s
					WHERE entity_id IN (%s)
					-- initiator: M2Energetic scheduler
				`,
				catalogCategoryEntityTable,
				magento.SqlPlaceholders(len(categoryIDs)),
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

	systemEntitiesProvider := provider.SystemEntitiesProvider
	if systemEntitiesProvider == nil {
		systemEntitiesProvider = &SystemEntitiesProvider{
			DB:          provider.DB,
			TablePrefix: provider.TablePrefix,
		}
	}
	systemEntities, err := systemEntitiesProvider.Provide(ctx, storeID)
	if err != nil {
		return nil, nil, err
	}
	rootCategoryID := systemEntities.RootCategoryID

	resultIDs := make([]int64, 0, len(categoryRows))
	resultPaths := map[int64][]string{}
	for _, row := range categoryRows {
		resultIDs = append(resultIDs, row.EntityID)
		resultPaths[row.EntityID] = categoryPathAfterRoot(row.Path, rootCategoryID)
	}

	return resultIDs, resultPaths, nil
}

func currentProductEntityFieldsForSchemaType(schemaType string) currentProductEntityFields {
	productLinkField := "entity_id"
	switch strings.ToLower(strings.TrimSpace(schemaType)) {
	case SchemaTypeEE, SchemaTypeB2B:
		productLinkField = "row_id"
	}

	return currentProductEntityFields{
		ProductIdentifierField: "entity_id",
		ProductLinkField:       productLinkField,
	}
}

func currentProductFrontendAttributeValueSelectSQL(valueTable, productEntityTable string, entityFields currentProductEntityFields) string {
	return schedulerdb.OneLineSQL(fmt.Sprintf(
		`
			SELECT
				product_value.attribute_id,
				COALESCE(
					MAX(CASE WHEN product_value.store_id = ? THEN product_value.value END),
					MAX(CASE WHEN product_value.store_id = 0 THEN product_value.value END)
				) AS value
			FROM %s AS product_value
			JOIN %s AS product_entity
				ON product_entity.%s = product_value.%s
			WHERE product_entity.%s = ?
				AND product_value.store_id IN (0, ?)
			GROUP BY product_value.attribute_id
		`,
		valueTable,
		productEntityTable,
		entityFields.ProductLinkField,
		entityFields.ProductLinkField,
		entityFields.ProductIdentifierField,
	))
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
