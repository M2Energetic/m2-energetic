package overrides

import (
	"context"
	"database/sql"
	"fmt"

	schedulerdb "github.com/PCODE-pl/M2Energetic/scheduler/db"
	"github.com/PCODE-pl/M2Energetic/scheduler/magento"
)

const (
	systemEntityTypeIDCategory = 3
	SystemEntityTypeIDProduct  = 4

	SystemProductAttributeCodeManufacturer = "manufacturer"
	systemProductAttributeCodePrice        = "price"
	systemBackendTypeDecimal               = "decimal"
)

var (
	systemProductAttributeCodes = []string{
		"status",
		"visibility",
		SystemProductAttributeCodeManufacturer,
		"media_gallery",
	}
	systemCategoryAttributeCodes = []string{
		"is_active",
	}
)

type SystemEntitiesProvider struct {
	DB          *sql.DB
	TablePrefix string

	Cache *SystemEntitiesData
}

type SystemEntitiesData struct {
	Attributes     SystemEntitiesAttributes `json:"attributes"`
	RootCategoryID int64                    `json:"root_category_id"`
}

type SystemEntitiesAttributes struct {
	Product                                              map[string]int64    `json:"product"`
	Category                                             map[string]int64    `json:"category"`
	UsedInProductListingAttributesIDsPerBackend          map[string][]string `json:"used_in_product_listing_attributes_ids_per_backend"`
	UsedInProductListingDecimalAttributesWithoutPriceIDs []string            `json:"used_in_product_listing_decimal_attributes_without_price_ids"`
}

func (data SystemEntitiesData) ToOverrides() map[string]interface{} {
	overrides := map[string]interface{}{}
	overrides["any.category_id.default_root"] = data.RootCategoryID

	return overrides
}

func ApplySystemEntitiesOverrides(ctx context.Context, provider *SystemEntitiesProvider, overrides map[string]interface{}, parsedPayload *ParsedPayload) error {
	storeID := parsedPayload.StoreID
	if storeID == nil {
		return nil
	}
	if *storeID <= 0 {
		return fmt.Errorf("store_id must be greater than 0")
	}

	systemEntitiesData, err := provider.Provide(ctx, *storeID)
	if err != nil {
		return err
	}

	for key, value := range systemEntitiesData.ToOverrides() {
		overrides[key] = value
	}

	return nil
}

func (provider *SystemEntitiesProvider) Provide(ctx context.Context, storeID int64) (SystemEntitiesData, error) {
	if provider == nil || provider.DB == nil {
		return SystemEntitiesData{}, fmt.Errorf("db is required")
	}
	if provider.Cache != nil {
		return *provider.Cache, nil
	}

	eavAttributeTable, err := magento.MagentoTableName(provider.TablePrefix, "eav_attribute")
	if err != nil {
		return SystemEntitiesData{}, err
	}

	attributeCodes := append([]string{}, systemCategoryAttributeCodes...)
	attributeCodes = append(attributeCodes, systemProductAttributeCodes...)

	args := []interface{}{systemEntityTypeIDCategory, SystemEntityTypeIDProduct}
	for _, attributeCode := range attributeCodes {
		args = append(args, attributeCode)
	}

	rows, err := schedulerdb.QueryContext(
		ctx,
		provider.DB,
		fmt.Sprintf(
			`
				SELECT entity_type_id, attribute_code, attribute_id
				FROM %s
				WHERE entity_type_id IN (?, ?)
					AND attribute_code IN (%s)
				-- initiator: M2Energetic scheduler
			`,
			eavAttributeTable,
			magento.SqlPlaceholders(len(attributeCodes)),
		),
		args...,
	)
	if err != nil {
		return SystemEntitiesData{}, err
	}
	defer rows.Close()

	productData := map[string]int64{}
	categoryData := map[string]int64{}
	for rows.Next() {
		var entityTypeID int64
		var attributeCode string
		var attributeID int64
		if err := rows.Scan(&entityTypeID, &attributeCode, &attributeID); err != nil {
			return SystemEntitiesData{}, err
		}

		switch entityTypeID {
		case systemEntityTypeIDCategory:
			categoryData[attributeCode] = attributeID
		case SystemEntityTypeIDProduct:
			productData[attributeCode] = attributeID
		}
	}
	if err := rows.Err(); err != nil {
		return SystemEntitiesData{}, err
	}

	usedInProductListingAttributesIDsPerBackend, err := provider.getUsedInProductListingAttributesIDsPerBackend(ctx, "", "")
	if err != nil {
		return SystemEntitiesData{}, err
	}

	usedInProductListingDecimalAttributesWithoutPriceIDsPerBackend, err := provider.getUsedInProductListingAttributesIDsPerBackend(
		ctx,
		systemBackendTypeDecimal,
		systemProductAttributeCodePrice,
	)
	if err != nil {
		return SystemEntitiesData{}, err
	}

	rootCategoryID, err := provider.getStoreRootCategoryID(ctx, storeID)
	if err != nil {
		return SystemEntitiesData{}, err
	}

	data := SystemEntitiesData{
		Attributes: SystemEntitiesAttributes{
			Product:  productData,
			Category: categoryData,
			UsedInProductListingAttributesIDsPerBackend:          usedInProductListingAttributesIDsPerBackend,
			UsedInProductListingDecimalAttributesWithoutPriceIDs: usedInProductListingDecimalAttributesWithoutPriceIDsPerBackend[systemBackendTypeDecimal],
		},
		RootCategoryID: rootCategoryID,
	}
	if data.Attributes.UsedInProductListingDecimalAttributesWithoutPriceIDs == nil {
		data.Attributes.UsedInProductListingDecimalAttributesWithoutPriceIDs = []string{}
	}

	provider.Cache = &data
	return data, nil
}

func (provider *SystemEntitiesProvider) getStoreRootCategoryID(ctx context.Context, storeID int64) (int64, error) {
	storeTable, err := magento.MagentoTableName(provider.TablePrefix, "store")
	if err != nil {
		return 0, err
	}
	storeGroupTable, err := magento.MagentoTableName(provider.TablePrefix, "store_group")
	if err != nil {
		return 0, err
	}

	var rootCategoryID sql.NullInt64
	err = schedulerdb.QueryRowContext(
		ctx,
		provider.DB,
		fmt.Sprintf(
			`
				SELECT sg.root_category_id
				FROM %s AS s
				JOIN %s AS sg ON sg.group_id = s.group_id
				WHERE s.store_id = ?
				-- initiator: M2Energetic scheduler
			`,
			storeTable,
			storeGroupTable,
		),
		storeID,
	).Scan(&rootCategoryID)
	if err == sql.ErrNoRows {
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

func (provider *SystemEntitiesProvider) getUsedInProductListingAttributesIDsPerBackend(
	ctx context.Context,
	backendType string,
	excludeAttributeCode string,
) (map[string][]string, error) {
	eavAttributeTable, err := magento.MagentoTableName(provider.TablePrefix, "eav_attribute")
	if err != nil {
		return nil, err
	}
	catalogEavAttributeTable, err := magento.MagentoTableName(provider.TablePrefix, "catalog_eav_attribute")
	if err != nil {
		return nil, err
	}

	whereParts := []string{
		"ea.entity_type_id = ?",
		"cea.used_in_product_listing = 1",
		"ea.backend_type <> 'static'",
	}
	args := []interface{}{SystemEntityTypeIDProduct}
	if excludeAttributeCode != "" {
		whereParts = append(whereParts, "ea.attribute_code <> ?")
		args = append(args, excludeAttributeCode)
	}

	rows, err := schedulerdb.QueryContext(
		ctx,
		provider.DB,
		fmt.Sprintf(
			`
				SELECT
					ea.backend_type,
					GROUP_CONCAT(ea.attribute_id ORDER BY ea.attribute_id SEPARATOR ',') AS attribute_ids
				FROM %s AS ea
				JOIN %s AS cea ON cea.attribute_id = ea.attribute_id
				WHERE %s
				GROUP BY ea.backend_type
				-- initiator: M2Energetic scheduler
			`,
			eavAttributeTable,
			catalogEavAttributeTable,
			magento.SqlAndConditions(whereParts),
		),
		args...,
	)
	if err != nil {
		return nil, err
	}
	defer rows.Close()

	result := map[string][]string{}
	for rows.Next() {
		var rowBackendType string
		var attributeIDs sql.NullString
		if err := rows.Scan(&rowBackendType, &attributeIDs); err != nil {
			return nil, err
		}
		if backendType != "" && rowBackendType != backendType {
			continue
		}
		result[rowBackendType] = magento.SplitCommaSeparatedValues(attributeIDs.String)
	}
	if err := rows.Err(); err != nil {
		return nil, err
	}

	if backendType != "" {
		if _, ok := result[backendType]; !ok {
			result[backendType] = []string{}
		}
	}

	return result, nil
}
